<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Exceptions\PrecioNoFijableException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\PreciosPorForma;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\PrecioMinimo;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Los precios de cada forma de venta, desde lo MÍNIMO que se escribió
 * para cada una —lo que paga la cuarta edad—.
 *
 * ─────────────────────────────────────────────────────────────────────
 * POR QUÉ UN MÍNIMO POR FORMA, Y NO UNO SOLO CON SUS RECARGOS
 * ─────────────────────────────────────────────────────────────────────
 *
 * Así piensa el hospital: su hoja de precios trae el precio de la unidad
 * suelta y el de la caja, cada uno en su columna (lista de insumos,
 * 2-dic-2026). La ficha, en cambio, guarda UN mínimo —el de la forma
 * principal— y dos recargos: el de la suelta y el de los envases chicos
 * (`FijadorDePreciosPorForma`, ADR del 13-oct-2026). Este servicio
 * traduce lo uno a lo otro, y es el único que lo hace: lo usan el alta
 * del producto (`RegistradorDeProducto`, con su vista previa) y la carga
 * de la lista (`catalogo:insumos`), para que la pantalla y el comando
 * calculen igual.
 *
 *   · La principal es obligatoria: de ahí sale todo.
 *   · La suelta y los envases MÁS CHICOS que la principal son opcionales.
 *     Escritos, su recargo sale de ahí; vacíos, queda el de «Márgenes y
 *     recargos».
 *   · Los envases MÁS GRANDES que la principal no llevan mínimo propio:
 *     salen de la principal sin recargo (`CalculadoraDePreciosPorForma`).
 *   · Un recargo que da negativo —la suelta a L 3.34 cuando el paquete
 *     sale a L 3.344 la unidad— se deja en cero: la base no admite rebajas
 *     por suelto, y el redondeo de la lista lo absorbe.
 *
 * Las cuentas van con la escala de `Decimal`, que TRUNCA: el mínimo que
 * se reconstruye queda una fracción por debajo del escrito, nunca por
 * encima, y la lista —que se redondea hacia arriba— da la misma que
 * daría el número de la hoja.
 */
final class PreciosDesdeLosMinimos
{
    /**
     * Cuánto pueden diferir los recargos de dos envases chicos para
     * tratarlos como uno solo.
     */
    private const TOLERANCIA = '0.0001';

    public function __construct(
        private readonly CalculadoraDePreciosPorForma $calculadora,
    ) {}

    /**
     * El mínimo de la principal y los recargos que dan, desde él, los
     * mínimos escritos.
     *
     * @param list<array{trae: Decimal, minimo: Decimal|null}> $envases de menor a mayor
     * @param int|null $principal la posición del envase principal en `$envases`; `null` si es la suelta
     * @param string $rotuloDeLaPrincipal para decir cuál falta
     *
     * @return array{minimo: Decimal, envase: Decimal|null, suelta: Decimal|null}
     *
     * @throws PrecioNoFijableException
     */
    public function recargos(?Decimal $suelta, array $envases, ?int $principal, string $rotuloDeLaPrincipal): array
    {
        if ($principal === null) {
            if (! $suelta instanceof Decimal || ! $suelta->mayorQue('0')) {
                throw PrecioNoFijableException::faltaElMinimoDe($rotuloDeLaPrincipal);
            }

            return ['minimo' => $suelta, 'envase' => null, 'suelta' => null];
        }

        $laPrincipal = $envases[$principal] ?? null;

        if ($laPrincipal === null || ! $laPrincipal['minimo'] instanceof Decimal || ! $laPrincipal['minimo']->mayorQue('0')) {
            throw PrecioNoFijableException::faltaElMinimoDe($rotuloDeLaPrincipal);
        }

        $porUnidad = $laPrincipal['minimo']->entre($laPrincipal['trae']);

        $deLaSuelta = $suelta instanceof Decimal && $suelta->mayorQue('0')
            ? self::noNegativo($suelta->entre($porUnidad)->restar('1'))
            : null;

        $deLosChicos = [];

        foreach ($envases as $envase) {
            if ($envase['trae']->menorQue($laPrincipal['trae'])
                && $envase['minimo'] instanceof Decimal
                && $envase['minimo']->mayorQue('0')) {
                $deLosChicos[] = $envase['minimo']->entre($envase['trae'])->entre($porUnidad)->restar('1');
            }
        }

        $deLosEnvases = null;

        if ($deLosChicos !== []) {
            foreach ($deLosChicos as $otro) {
                $diferencia = $otro->restar($deLosChicos[0]);

                if ($diferencia->esNegativo()) {
                    $diferencia = $deLosChicos[0]->restar($otro);
                }

                if ($diferencia->mayorQue(self::TOLERANCIA)) {
                    throw PrecioNoFijableException::envasesSinProporcion();
                }
            }

            $deLosEnvases = self::noNegativo($deLosChicos[0]);
        }

        return ['minimo' => $laPrincipal['minimo'], 'envase' => $deLosEnvases, 'suelta' => $deLaSuelta];
    }

    /**
     * Los precios de cada forma de un producto —guardado o todavía en el
     * formulario— desde los mínimos escritos.
     *
     * Los envases se buscan por lo que son, no por su id: el formulario
     * todavía no tiene ids, y el producto guardado sí.
     *
     * @param Collection<int, ItemPresentacion> $presentaciones
     * @param array<string, Decimal|null> $porEnvase `clave()` del envase => su mínimo
     *
     * @throws PrecioNoFijableException
     */
    public function calcular(
        Item $item,
        Collection $presentaciones,
        ?Decimal $suelta,
        array $porEnvase,
        CarbonInterface $fecha,
    ): PreciosPorForma {
        $envases = $this->calculadora->envasesDe($presentaciones);
        $principal = $this->calculadora->principalEntre($envases);

        $lista = [];
        $indice = null;

        foreach ($envases as $i => $envase) {
            $trae = Decimal::de($envase->unidades_por_presentacion);

            $lista[] = [
                'trae'   => $trae,
                'minimo' => $porEnvase[self::clave($envase->unidad_id, $trae)] ?? null,
            ];

            if ($principal instanceof ItemPresentacion && $envase->id === $principal->id) {
                $indice = $i;
            }
        }

        $rotulo = $principal instanceof ItemPresentacion
            ? $principal->envase()
            : $this->calculadora->rotuloDeLaSuelta($item);

        $recargos = $this->recargos($suelta, $lista, $indice, $rotulo);

        return $this->calculadora->desdeElMinimo(
            item: $item,
            presentaciones: $presentaciones,
            minimoDeLaPrincipal: $recargos['minimo'],
            fecha: $fecha,
            recargoEnvase: $recargos['envase'],
            recargoSuelta: $recargos['suelta'],
        );
    }

    /**
     * Lo mínimo de cada forma de un producto que ya tiene precio, para
     * proponérselo a uno parecido: el mínimo guardado y sus recargos,
     * pasados a cada forma.
     *
     * Vacío si el producto no tiene un mínimo vigente —su precio se
     * escribió como lista, antes del 13-oct-2026—: ahí no hay de dónde
     * sacarlo sin inventar.
     *
     * Con `$sedeId`, el de esa sede le gana al de todas, igual que en el
     * mostrador: es lo que la ficha muestra para cambiarlo (2-dic-2026).
     *
     * @return array{suelta: Decimal|null, envases: array<string, Decimal>}
     */
    public function minimosDe(Item $item, CarbonInterface $fecha, ?int $sedeId = null): array
    {
        $vacio = ['suelta' => null, 'envases' => []];

        $guardado = PrecioMinimo::query()
            ->where('item_id', $item->id)
            ->where(function (Builder $consulta) use ($sedeId): void {
                $consulta->whereNull('sede_id');

                if ($sedeId !== null) {
                    $consulta->orWhere('sede_id', $sedeId);
                }
            })
            ->vigentesEn($fecha)
            ->orderByRaw('sede_id is null')
            ->first();

        if (! $guardado instanceof PrecioMinimo) {
            return $vacio;
        }

        $presentaciones = ItemPresentacion::query()
            ->with('unidad')
            ->where('item_id', $item->id)
            ->get();

        /*
         * El mínimo guardado es el de la forma que era la principal al
         * escribirlo (`contenido`). Si después la principal cambió —la
         * bolita a L 1 y ahora manda el ROLLO X 400—, se lleva por unidad
         * a la de hoy, como en `ReajustadorDePrecios`. Sin esto la ficha
         * mostraba el rollo a L 1 y la bolita a L 0.00 (2-dic-2026).
         */
        $principal = $this->calculadora->principalEntre($this->calculadora->envasesDe($presentaciones));
        $contenido = $principal instanceof ItemPresentacion ? Decimal::de($principal->unidades_por_presentacion) : Decimal::de('1');

        try {
            $precios = $this->calculadora->desdeElMinimo(
                item: $item,
                presentaciones: $presentaciones,
                minimoDeLaPrincipal: $guardado->minimoPara($contenido),
                fecha: $fecha,
                recargoEnvase: Decimal::de($guardado->recargo_envase),
                recargoSuelta: Decimal::de($guardado->recargo_suelta),
            );
        } catch (PrecioNoFijableException) {
            return $vacio;
        }

        $minimos = $vacio;

        foreach ($precios->formas as $forma) {
            $minimo = Decimal::de($forma->minimo->valor());

            if ($forma->presentacion instanceof ItemPresentacion) {
                $minimos['envases'][self::clave($forma->presentacion->unidad_id, $forma->contenido)] = $minimo;
            } else {
                $minimos['suelta'] = $minimo;
            }
        }

        return $minimos;
    }

    /**
     * «7:100.0000»: el envase y lo que trae.
     */
    public static function clave(int $unidad, Decimal $trae): string
    {
        return $unidad.':'.$trae->paraBase();
    }

    private static function noNegativo(Decimal $recargo): Decimal
    {
        return $recargo->esNegativo() ? Decimal::cero() : $recargo;
    }
}
