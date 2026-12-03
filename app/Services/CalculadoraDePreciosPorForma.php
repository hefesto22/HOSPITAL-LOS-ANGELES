<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\RangoEdad;
use App\Domain\Exceptions\PrecioNoFijableException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\DescuentoAplicable;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\PrecioDeForma;
use App\Domain\ValueObjects\PreciosPorForma;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Unidad;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * De UN número —el mínimo del envase principal— a todos los precios del
 * producto.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 LA REGLA, EN LAS PALABRAS DE MAURICIO (11-oct-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «La caja a 120 es lo mínimo que puede pagar la cuarta edad; menos de
 * ahí se considera pérdida.» Y la caja es el precio de promoción: el
 * blíster y la tableta suelta salen más caros por unidad.
 *
 *   1. Por unidad: mínimo ÷ lo que trae la principal.   120 ÷ 100 = 1.20
 *   2. Cada forma: por unidad × lo que trae × (1 + recargo).
 *        · la principal y los envases MÁS GRANDES, sin recargo;
 *        · los envases más chicos, el recargo de envase (+10 %);
 *        · la unidad suelta, el recargo de suelta (+25 %).
 *   3. La lista: mínimo ÷ (1 − lo que el precio cubre del descuento de
 *      ley), redondeada HACIA ARRIBA (`RedondeoDePrecio`). Si cubre todo
 *      el de ley —40 % la cuarta edad—, L 120 → L 200 y la cuarta edad
 *      paga exactamente el mínimo. Con 0 % no se redondea: la lista es el
 *      mínimo, al centavo (3-dic-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 CUÁNTO DEL DESCUENTO VA EN EL PRECIO ES CONFIGURACIÓN (2-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * La doctora pidió descuento real para la tercera y la cuarta edad, y
 * Mauricio que se configure en «Márgenes y recargos»
 * (`MargenObjetivo::cubreDescuento()`):
 *
 *   · vacío → todo el de ley, y sigue a la ley si cambia (lo de antes);
 *   · 0 %   → el precio escrito es el de todos: L 120 → L 120, y la
 *             cuarta edad paga L 72 —el 40 % es descuento de verdad—;
 *   · 20 %  → L 120 ÷ 0.80 = L 150, la cuarta edad paga L 90.
 *
 *   CAJA X 100     L 120.00 → L 200.00   tercera L 150.00 · cuarta L 120.00
 *   BLISTER X 10    L 13.20 →  L 22.00   tercera  L 16.50 · cuarta  L 13.20
 *   TABLETA          L 1.50 →   L 2.50   tercera   L 1.88 · cuarta   L 1.50
 *
 * ─────────────────────────────────────────────────────────────────────
 * UNA LISTA PARA TODOS, NO UNA POR EDAD
 * ─────────────────────────────────────────────────────────────────────
 *
 * Es la política cerrada del 17-ago-2026, la misma de
 * `CalculadoraDePrecioDeLista`: el adulto mayor ve el mismo precio que
 * cualquiera y su descuento de ley cae encima. Un precio de lista más alto
 * solo para él anularía el descuento, y eso se descartó y no se vuelve a
 * proponer.
 *
 * ─────────────────────────────────────────────────────────────────────
 * ESTO CALCULA, NO GUARDA
 * ─────────────────────────────────────────────────────────────────────
 *
 * La pantalla muestra estos números antes de confirmar, y el que guarda
 * es `FijadorDePreciosPorForma` con este mismo resultado: las dos ven lo
 * mismo porque es el mismo objeto.
 */
final class CalculadoraDePreciosPorForma
{
    public function __construct(
        private readonly ResolutorDeMargenObjetivo $politicas,
        private readonly ResolutorDeDescuentoLegal $descuentos,
        private readonly RedondeoDePrecio $redondeo,
    ) {}

    /**
     * @param Collection<int, ItemPresentacion> $presentaciones las del ítem; la principal es la habitual
     * @param Decimal|null $recargoEnvase nulo = el de la política vigente del tipo
     * @param Decimal|null $recargoSuelta nulo = el de la política vigente del tipo
     *
     * @throws PrecioNoFijableException
     */
    public function desdeElMinimo(
        Item $item,
        Collection $presentaciones,
        Decimal $minimoDeLaPrincipal,
        CarbonInterface $fecha,
        ?Decimal $recargoEnvase = null,
        ?Decimal $recargoSuelta = null,
    ): PreciosPorForma {
        if (! $minimoDeLaPrincipal->mayorQue('0')) {
            throw PrecioNoFijableException::sinMinimo();
        }

        $recargoEnvase ??= $this->recargoEnvaseDe($item, $fecha);
        $recargoSuelta ??= $this->recargoSueltaDe($item, $fecha);

        $descuentoMaximo = $this->descuentos->maximoParaItem($item, $fecha)->fraccion;
        $cubre = $this->cubreDelDescuento($item, $fecha);
        $divisor = Decimal::de('1')->restar($cubre ?? $descuentoMaximo);

        $envases = $this->envasesDe($presentaciones);
        $principal = $this->principalEntre($envases);
        $contenidoPrincipal = $principal instanceof ItemPresentacion ? self::contenidoDe($principal) : Decimal::de('1');
        $porUnidad = $minimoDeLaPrincipal->entre($contenidoPrincipal);
        $descuentosPorEdad = $this->descuentosPorEdad($item, $fecha);

        $formas = [$this->forma(
            clave: FormasDeCobro::SUELTA,
            presentacion: null,
            rotulo: $this->rotuloDeLaSuelta($item),
            contenido: Decimal::de('1'),
            recargo: $principal instanceof ItemPresentacion ? $recargoSuelta : Decimal::cero(),
            esLaPrincipal: ! $principal instanceof ItemPresentacion,
            porUnidad: $porUnidad,
            divisor: $divisor,
            descuentosPorEdad: $descuentosPorEdad,
        )];

        foreach ($envases as $envase) {
            $contenido = self::contenidoDe($envase);
            $esLaPrincipal = $principal instanceof ItemPresentacion && $envase->id === $principal->id;

            $formas[] = $this->forma(
                clave: FormasDeCobro::ENVASE.$envase->id,
                presentacion: $envase,
                rotulo: $envase->envase(),
                contenido: $contenido,
                recargo: ! $esLaPrincipal && $contenido->menorQue($contenidoPrincipal) ? $recargoEnvase : Decimal::cero(),
                esLaPrincipal: $esLaPrincipal,
                porUnidad: $porUnidad,
                divisor: $divisor,
                descuentosPorEdad: $descuentosPorEdad,
            );
        }

        return new PreciosPorForma(
            formas: $formas,
            recargoEnvase: $recargoEnvase,
            recargoSuelta: $recargoSuelta,
            descuentoMaximo: $descuentoMaximo,
            cubre: $cubre,
        );
    }

    /**
     * Cuánto del descuento de ley va dentro del precio de este ítem ese
     * día. Nulo es «todo el de ley»: el precio se divide por el descuento
     * más alto que rija, y la cuarta edad paga lo escrito.
     */
    public function cubreDelDescuento(Item $item, CarbonInterface $fecha): ?Decimal
    {
        return $this->politicas->cubrePara($item->tipo, $fecha);
    }

    /**
     * Los recargos que propone la pantalla antes de que nadie los toque.
     *
     * @return array{envase: Decimal, suelta: Decimal}
     */
    public function recargosPara(Item $item, CarbonInterface $fecha): array
    {
        return [
            'envase' => $this->recargoEnvaseDe($item, $fecha),
            'suelta' => $this->recargoSueltaDe($item, $fecha),
        ];
    }

    /**
     * Lo que paga cada edad con descuento de ley por un precio de lista
     * que ya está fijado, con la ley que rige ESE día.
     *
     * Para la ficha del producto: la cuarta edad se calcula con el
     * descuento de hoy y no con el que regía cuando se fijó el precio. Si
     * la ley sube del 40 al 45 %, ahí se ve que la cuarta edad pasa a
     * pagar menos que el mínimo (Mauricio, 13-oct-2026).
     *
     * @return list<array{rango: RangoEdad, paga: Monto}>
     */
    public function porEdadDe(Item $item, Monto $lista, CarbonInterface $fecha): array
    {
        return self::loQuePagaCadaEdad($this->descuentosPorEdad($item, $fecha), $lista);
    }

    /**
     * «TABLETA», «ML», «AMPOLLA»: cómo se llama lo que se vende suelto.
     */
    public function rotuloDeLaSuelta(Item $item): string
    {
        $unidad = $item->unidadDispensacion;

        return $unidad instanceof Unidad ? $unidad->nombre : 'UNIDAD';
    }

    /**
     * La principal, entre los envases que se venden sin abrir: la que tiene
     * la estrella de la ficha. Sin ninguna, la principal es la unidad
     * suelta —la bolsa de suero, la ampolla—.
     *
     * @param list<ItemPresentacion> $envases
     */
    public function principalEntre(array $envases): ?ItemPresentacion
    {
        foreach ($envases as $envase) {
            if ($envase->es_predeterminada) {
                return $envase;
            }
        }

        return null;
    }

    /**
     * Los envases que se venden sin abrir —los que traen más de una
     * unidad—, de chico a grande. «AMPOLLA X 1» es la unidad suelta otra
     * vez: no es una forma aparte (`FormasDeCobro`).
     *
     * @param Collection<int, ItemPresentacion> $presentaciones
     *
     * @return list<ItemPresentacion>
     */
    public function envasesDe(Collection $presentaciones): array
    {
        /*
         * `array_values()` y no `->values()->all()`: `all()` devuelve
         * `array<int, X>`, que para el analizador no es una `list`.
         */
        return array_values($presentaciones
            ->filter(fn (ItemPresentacion $presentacion): bool => self::contenidoDe($presentacion)->mayorQue('1'))
            ->sort(fn (ItemPresentacion $una, ItemPresentacion $otra): int => self::contenidoDe($una)
                ->comparar(self::contenidoDe($otra)))
            ->all());
    }

    /**
     * @param list<array{rango: RangoEdad, descuento: DescuentoAplicable}> $descuentosPorEdad
     */
    private function forma(
        string $clave,
        ?ItemPresentacion $presentacion,
        string $rotulo,
        Decimal $contenido,
        Decimal $recargo,
        bool $esLaPrincipal,
        Decimal $porUnidad,
        Decimal $divisor,
        array $descuentosPorEdad,
    ): PrecioDeForma {
        /*
         * 🔴 Al centavo ANTES de dividir y redondear hacia arriba
         * (2-dic-2026). El recargo se guarda con cuatro decimales: la
         * suelta de L 4.00 sobre la caja de L 121 da 1.21 × 3.3058 =
         * 4.000018, y hacia arriba eso es L 4.05 —la AGUJA 18G salía cinco
         * centavos más cara que lo que escribió el hospital—. Dividido por
         * 0.60 no se notaba; con el descuento real (0 %) sí. Lo escrito
         * nunca tiene más de dos decimales, así que el centavo lo devuelve
         * exacto.
         */
        $minimo = Decimal::de($porUnidad->por($contenido)->por(Decimal::de('1')->sumar($recargo))->redondeado(2));
        $lista = Monto::de($this->redondeo->listaDesde($minimo, $divisor));

        $porEdad = self::loQuePagaCadaEdad($descuentosPorEdad, $lista);

        return new PrecioDeForma(
            clave: $clave,
            presentacion: $presentacion,
            rotulo: $rotulo,
            contenido: $contenido,
            recargo: $recargo,
            esLaPrincipal: $esLaPrincipal,
            minimo: Monto::de($minimo),
            lista: $lista,
            porEdad: $porEdad,
        );
    }

    /**
     * El descuento de ley de cada rango que lo tiene: tercera y cuarta.
     * Se resuelven una vez, no una por forma.
     *
     * @return list<array{rango: RangoEdad, descuento: DescuentoAplicable}>
     */
    private function descuentosPorEdad(Item $item, CarbonInterface $fecha): array
    {
        $porEdad = [];

        foreach (RangoEdad::cases() as $rango) {
            if ($rango->tieneDescuentoLegal()) {
                $porEdad[] = ['rango' => $rango, 'descuento' => $this->descuentos->para($item, $rango, $fecha)];
            }
        }

        return $porEdad;
    }

    /**
     * @param list<array{rango: RangoEdad, descuento: DescuentoAplicable}> $descuentosPorEdad
     *
     * @return list<array{rango: RangoEdad, paga: Monto}>
     */
    private static function loQuePagaCadaEdad(array $descuentosPorEdad, Monto $lista): array
    {
        $porEdad = [];

        foreach ($descuentosPorEdad as ['rango' => $rango, 'descuento' => $descuento]) {
            $porEdad[] = ['rango' => $rango, 'paga' => $descuento->netoDe($lista)];
        }

        return $porEdad;
    }

    private function recargoEnvaseDe(Item $item, CarbonInterface $fecha): Decimal
    {
        return $this->politicas->para($item->tipo, $fecha)?->recargoEnvase()
            ?? FijadorDeMargenObjetivo::porDefecto('envase');
    }

    private function recargoSueltaDe(Item $item, CarbonInterface $fecha): Decimal
    {
        return $this->politicas->para($item->tipo, $fecha)?->recargoSuelta()
            ?? FijadorDeMargenObjetivo::porDefecto('suelta');
    }

    private static function contenidoDe(ItemPresentacion $presentacion): Decimal
    {
        $contenido = $presentacion->unidades_por_presentacion;

        return is_numeric($contenido) ? Decimal::de($contenido) : Decimal::cero();
    }
}
