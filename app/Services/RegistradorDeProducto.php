<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\PreciosPorForma;
use App\Models\CategoriaItem;
use App\Models\ItemPresentacion;
use App\Models\Producto;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * El alta de un producto de farmacia, entero: la ficha, sus formas de
 * venta, dónde hay y su precio. Todo o nada.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 EL PRODUCTO NACE CON PRECIO (Mauricio, 2-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Antes eran dos pantallas: crear, y después en la ficha «Cambiar el
 * precio». Un producto guardado sin precio aparece en el buscador de la
 * cuenta y se descubre sin precio con el paciente enfrente. Ahora el
 * mínimo de cada forma se escribe en el alta y se guarda en la misma
 * transacción, por la misma puerta que «Cambiar el precio»
 * (`FijadorDePreciosPorForma`): el historial, el mínimo guardado y los
 * ajustes automáticos quedan igual que si se hubiera hecho en dos pasos.
 *
 * Una sola puerta para las dos entradas: la pantalla de alta
 * (`CreateProducto`) y la carga de la lista del hospital
 * (`catalogo:insumos`).
 */
final class RegistradorDeProducto
{
    public function __construct(
        private readonly AsignadorDeCodigoDeItem $codigos,
        private readonly SincronizadorDeFormasDeVenta $formas,
        private readonly UbicadorDeProducto $ubicador,
        private readonly SincronizadorDePrincipiosActivos $principios,
        private readonly PreciosDesdeLosMinimos $precios,
        private readonly FijadorDePreciosPorForma $fijador,
    ) {}

    /**
     * @param array<string, mixed> $atributos los de la ficha; sin código, se le asigna el siguiente de su categoría
     * @param list<array{unidad_id: int|null, unidades_por_presentacion: string|null, principal: bool, minimo: Decimal|null}> $formas los envases, con su mínimo si se escribió
     * @param bool $sueltaPrincipal la principal es la unidad suelta, no un envase
     * @param list<int>|null $lugares dónde hay, si es de stock infinito; vacío o `null`, los de siempre
     *
     * @return array{producto: Producto, precios: PreciosPorForma}
     *
     * @throws SihlaException si las formas o el precio no se pueden guardar
     */
    public function registrar(
        array $atributos,
        array $formas,
        bool $sueltaPrincipal,
        ?Decimal $minimoSuelto,
        ?array $lugares,
        string $motivo,
    ): array {
        /** @var array{producto: Producto, precios: PreciosPorForma} $registrado */
        $registrado = DB::transaction(function () use ($atributos, $formas, $sueltaPrincipal, $minimoSuelto, $lugares, $motivo): array {
            $atributos['vigencia_desde'] ??= now()->toDateString();

            if (! is_string($atributos['codigo'] ?? null) || trim($atributos['codigo']) === '') {
                $categoria = is_numeric($atributos['categoria_id'] ?? null)
                    ? CategoriaItem::query()->find((int) $atributos['categoria_id'])
                    : null;

                if ($categoria instanceof CategoriaItem) {
                    $atributos['codigo'] = $this->codigos->siguiente($categoria);
                }
            }

            $producto = new Producto($atributos);
            $producto->save();

            $this->formas->sincronizar(
                $producto,
                array_map(static fn (array $forma): array => [
                    'presentacion_id'           => null,
                    'unidad_id'                 => $forma['unidad_id'],
                    'unidades_por_presentacion' => $forma['unidades_por_presentacion'],
                    'principal'                 => $forma['principal'],
                ], $formas),
                $sueltaPrincipal,
            );

            if ($producto->tieneStockInfinito()) {
                $this->ubicador->dejarEn($producto, $lugares !== null && $lugares !== [] ? $lugares : $this->ubicador->porDefecto());
            }

            $this->principios->actualizarElTextoDe($producto);

            $porEnvase = [];

            foreach ($formas as $forma) {
                if ($forma['unidad_id'] !== null
                    && is_numeric($forma['unidades_por_presentacion'])
                    && $forma['minimo'] instanceof Decimal) {
                    $clave = PreciosDesdeLosMinimos::clave($forma['unidad_id'], Decimal::de($forma['unidades_por_presentacion']));
                    $porEnvase[$clave] = $forma['minimo'];
                }
            }

            $desde = $producto->vigencia_desde instanceof CarbonInterface
                ? $producto->vigencia_desde->copy()->startOfDay()
                : now()->startOfDay();

            $presentaciones = ItemPresentacion::query()
                ->with('unidad')
                ->where('item_id', $producto->id)
                ->get();

            $precios = $this->precios->calcular($producto, $presentaciones, $minimoSuelto, $porEnvase, $desde);

            $this->fijador->fijar($producto, $precios, null, $motivo, $desde);

            return ['producto' => $producto, 'precios' => $precios];
        });

        return $registrado;
    }
}
