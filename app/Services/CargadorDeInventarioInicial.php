<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\MotivoDeAjuste;
use App\Domain\Enums\TipoDeAjuste;
use App\Domain\Exceptions\AjusteException;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\LineaAjustada;
use App\Domain\ValueObjects\LoteContado;
use App\Models\Ajuste;
use App\Models\AjusteLinea;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\MovimientoKardex;
use App\Models\User;
use App\Support\AlmacenesDelUsuario;
use App\Support\ProductosDelRol;
use Illuminate\Support\Facades\DB;

/**
 * ─────────────────────────────────────────────────────────────────────
 * EL STOCK INICIAL (21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «debe haber dónde registremos el stock inicial, ya que no se
 * ingresará desde mercadería: es el stock real inicial que se meterá».
 *
 * Lo que hay en el estante el día que un producto empieza a llevar
 * existencia entra como un ajuste de tipo «Inventario inicial», lote por
 * lote, y no como una recepción: no se le compró a nadie, y el reporte de
 * compras no lo tiene que ver.
 *
 *   · Si el producto está en stock infinito, primero pasa a real —solo si
 *     quien carga responde por TODAS las áreas que lo manejan; si no, lo
 *     decide dirección desde Productos—.
 *   · Una sola vez por producto y almacén: si ya le entró algo a ese
 *     almacén, lo que llega va por Recibir mercadería y lo que no cuadra
 *     se corrige con un conteo físico. Así no es una puerta para sumar
 *     existencia sin papel (§9.G4).
 *   · Los controlados no: su existencia no se ajusta (§9.F11).
 *
 * Se valoriza al promedio vigente, como todo ajuste, y queda con quién lo
 * cargó y cuándo.
 */
final class CargadorDeInventarioInicial
{
    public function __construct(
        private readonly CambiadorDeStockInfinito $infinito,
        private readonly ResolutorDeLote $lotes,
        private readonly RegistradorDeAjuste $ajustes,
    ) {}

    /**
     * @param list<LoteContado> $contados
     * @param User|null $autorizador Quien aprueba si el valor pasa el tope de los
     *                               ajustes (la carga del seeder de producción).
     *
     * @throws SihlaException
     */
    public function cargar(
        Item $item,
        Almacen $almacen,
        array $contados,
        ?string $nota = null,
        ?string $claveIdempotencia = null,
        ?User $autorizador = null,
    ): Ajuste {
        AlmacenesDelUsuario::exigirAcceso($almacen);
        ProductosDelRol::exigirQuePuedaManejar($item);

        /*
         * El mismo formulario enviado dos veces trae la misma clave: se
         * devuelve lo que ya se cargó, antes de las reglas, que en el
         * segundo envío dirían «ya se cargó».
         */
        if ($claveIdempotencia !== null && trim($claveIdempotencia) !== '') {
            $yaCargado = Ajuste::query()->where('clave_idempotencia', $claveIdempotencia)->first();

            if ($yaCargado instanceof Ajuste) {
                return $yaCargado;
            }
        }

        if ($item->es_controlado) {
            throw AjusteException::esUnControlado($item->etiqueta());
        }

        if ($contados === []) {
            throw AjusteException::sinLotesContados($item->etiqueta());
        }

        foreach ($contados as $contado) {
            if ($contado->item->id !== $item->id) {
                throw AjusteException::elLoteNoEsDelItem($item->etiqueta(), $contado->numero ?? 'sin número');
            }
        }

        /** @var Ajuste $ajuste */
        $ajuste = DB::transaction(function () use ($item, $almacen, $contados, $nota, $claveIdempotencia, $autorizador): Ajuste {
            /*
             * Candado sobre el producto: dos personas cargando el mismo
             * producto a la vez se hacen una detrás de otra, y la segunda
             * ve lo que cargó la primera.
             */
            $producto = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($producto->tieneStockInfinito()) {
                self::exigirQuePuedaQuitarleElInfinito($producto);

                $this->infinito->cambiar([$producto], false);
                $producto->refresh();
            } elseif (self::tuvoEntradas($producto, $almacen)) {
                throw self::yaTuvoEntradas($producto, $almacen);
            }

            $lineas = [];

            foreach ($contados as $contado) {
                $lote = $contado->numero === null ? null : $this->lotes->resolver(
                    item: $producto,
                    numero: $contado->numero,
                    vencimiento: $contado->vencimiento,
                    apertura: $contado->apertura,
                );

                $lineas[] = new LineaAjustada(
                    item: $producto,
                    lote: $lote,
                    motivo: MotivoDeAjuste::InventarioInicial,
                    cantidad: $contado->cantidad,
                    esEntrada: true,
                    texto: $nota,
                );
            }

            return $this->ajustes->registrar(
                almacen: $almacen,
                tipo: TipoDeAjuste::InventarioInicial,
                lineas: $lineas,
                motivo: 'INVENTARIO INICIAL DEL '.now()->format('d/m/Y H:i'),
                notas: $nota,
                autorizador: $autorizador,
                claveIdempotencia: $claveIdempotencia,
            );
        });

        return $ajuste;
    }

    /**
     * ¿Puede esta persona hacer la carga inicial de este producto en
     * algún estante? Para mostrar u ocultar el botón; el servicio lo
     * vuelve a preguntar al guardar.
     */
    public static function puedeQuitarleElInfinito(Item $producto): bool
    {
        $suyas = ProductosDelRol::areasDe();

        return $suyas === null || array_diff($producto->areasQueManejan(), $suyas) === [];
    }

    /**
     * ¿Le entró algo alguna vez a ese almacén? Una recepción, un
     * traslado, un sobrante o una carga inicial anterior.
     */
    public static function tuvoEntradas(Item $producto, Almacen $almacen): bool
    {
        return MovimientoKardex::query()
            ->where('item_id', $producto->id)
            ->where('almacen_id', $almacen->id)
            ->where('cantidad', '>', 0)
            ->exists();
    }

    /**
     * @throws AjusteException
     */
    private static function exigirQuePuedaQuitarleElInfinito(Item $producto): void
    {
        if (self::puedeQuitarleElInfinito($producto)) {
            return;
        }

        throw AjusteException::noPuedeQuitarleElInfinito(
            $producto->etiqueta(),
            ProductosDelRol::quienesLoManejan($producto),
        );
    }

    private static function yaTuvoEntradas(Item $producto, Almacen $almacen): AjusteException
    {
        $yaSeCargo = AjusteLinea::query()
            ->join('ajustes', 'ajustes.id', '=', 'ajuste_lineas.ajuste_id')
            ->where('ajustes.tipo', TipoDeAjuste::InventarioInicial->value)
            ->where('ajustes.almacen_id', $almacen->id)
            ->where('ajuste_lineas.item_id', $producto->id)
            ->exists();

        return $yaSeCargo
            ? AjusteException::yaSeCargoElInicial($producto->etiqueta(), $almacen->nombre)
            : AjusteException::yaTuvoEntradas($producto->etiqueta(), $almacen->nombre);
    }
}
