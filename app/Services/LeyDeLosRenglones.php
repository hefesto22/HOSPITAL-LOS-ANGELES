<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\RangoEdad;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\DescuentoAplicable;
use App\Domain\ValueObjects\LeyPorRenglon;
use App\Models\Item;
use App\Models\Presupuesto;
use App\Models\PresupuestoLinea;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Qué porcentaje del Art. 30 lleva cada renglón de un presupuesto
 * (Mauricio, 21-dic-2026).
 *
 * Es la única puerta: la usan la cotización —para adelantar el
 * descuento—, el renglón del paquete en la cuenta —para cobrarlo— y la
 * factura desglosada —para repartirlo—. Tres copias de esta regla darían
 * tres números distintos el día que se toque una.
 *
 * ─────────────────────────────────────────────────────────────────────
 * DE DÓNDE SALE LA CATEGORÍA DE CADA RENGLÓN
 * ─────────────────────────────────────────────────────────────────────
 *
 *   · Con ítem del catálogo: la del ítem, como si se cobrara suelto
 *     —incluido el descuento que le hayan marcado a ese ítem—.
 *   · Sin ítem —la holgura, el honorario escrito a mano—: la del ítem
 *     con que se cobra el paquete. Es lo que esos renglones recibían
 *     antes, y no hay otra cosa que diga qué son.
 *
 * ⚠️ Un renglón que ya trae su descuento adentro
 * (`descuento_legal_fraccion` mayor que cero, de las cotizaciones de
 * antes de que el presupuesto cotizara en bruto) no recibe otro: sería
 * cobrar la ley dos veces al revés, regalándola dos veces.
 */
final readonly class LeyDeLosRenglones
{
    public function __construct(
        private ResolutorDeDescuentoLegal $ley,
    ) {}

    /**
     * Con la edad con que se cotizó y el ítem con que se cobraría.
     */
    public function deLaCotizacion(Presupuesto $presupuesto, CarbonInterface $fecha): LeyPorRenglon
    {
        return $this->de(
            $presupuesto,
            $presupuesto->rangoDeEdad($fecha),
            $this->categoriaDelPaquete($presupuesto),
            $fecha,
        );
    }

    public function de(
        Presupuesto $presupuesto,
        ?RangoEdad $rango,
        CategoriaLegalDeDescuento $delPaquete,
        CarbonInterface $fecha,
    ): LeyPorRenglon {
        $lineas = $presupuesto->detalle()
            ->with('item:id,categoria_legal_descuento')
            ->get(['id', 'presupuesto_id', 'item_id', 'orden', 'total', 'descuento_legal_fraccion']);

        $conDerecho = $rango instanceof RangoEdad && $rango->tieneDescuentoLegal() ? $rango : null;

        /*
         * Los ítems con un descuento marcado a mano se resuelven uno por
         * uno; todos los demás, por categoría, una consulta por cada una.
         * Casi siempre no hay ninguno marcado: una consulta lo dice.
         */
        $marcados = $conDerecho instanceof RangoEdad ? $this->conDescuentoMarcado($lineas->pluck('item_id')->filter()->all()) : [];

        /** @var array<string, DescuentoAplicable> $porCategoria */
        $porCategoria = [];
        $renglones = [];

        foreach ($lineas as $linea) {
            $base = Decimal::de($linea->total);
            $descuento = DescuentoAplicable::ninguno();

            if ($conDerecho instanceof RangoEdad && $base->mayorQue('0') && ! self::yaTraeLaLey($linea)) {
                $item = $linea->item;

                if ($item instanceof Item && in_array($item->id, $marcados, true)) {
                    $descuento = $this->ley->para($item, $conDerecho, $fecha);
                } else {
                    $categoria = $item instanceof Item ? $item->categoria_legal_descuento : $delPaquete;
                    $descuento = $porCategoria[$categoria->value] ??= $this->ley->paraCategoria($categoria, $conDerecho, $fecha);
                }
            }

            $renglones[$linea->id] = ['base' => $base, 'descuento' => $descuento];
        }

        return new LeyPorRenglon($renglones);
    }

    /**
     * La categoría del ítem con que el paquete entra a la cuenta: el que
     * eligió el presupuesto, o el ítem técnico de siempre
     * (`AgregadorDePresupuestoALaCuenta::itemDeCobro()`). Antes de la
     * primera vez que se agrega uno, ese ítem todavía no existe: nace
     * como intervención quirúrgica.
     */
    public function categoriaDelPaquete(Presupuesto $presupuesto): CategoriaLegalDeDescuento
    {
        $propio = $presupuesto->item_cobro_id === null ? null : $presupuesto->itemDeCobro;

        if ($propio instanceof Item) {
            return $propio->categoria_legal_descuento;
        }

        $tecnico = Item::query()
            ->where('codigo', AgregadorDePresupuestoALaCuenta::CODIGO_DEL_PAQUETE)
            ->first(['id', 'categoria_legal_descuento']);

        return $tecnico instanceof Item
            ? $tecnico->categoria_legal_descuento
            : CategoriaLegalDeDescuento::IntervencionQuirurgica;
    }

    private static function yaTraeLaLey(PresupuestoLinea $linea): bool
    {
        return Decimal::de($linea->descuento_legal_fraccion)->mayorQue('0');
    }

    /**
     * @param array<array-key, mixed> $itemIds
     *
     * @return list<int>
     */
    private function conDescuentoMarcado(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return array_values(DB::table('descuento_item')
            ->whereIn('item_id', array_values(array_unique($itemIds)))
            ->distinct()
            ->pluck('item_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }
}
