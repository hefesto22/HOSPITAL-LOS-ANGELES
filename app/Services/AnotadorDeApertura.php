<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Exceptions\AperturaException;
use App\Models\Almacen;
use App\Models\Existencia;
use App\Models\Lote;
use App\Support\AlmacenesDelUsuario;
use App\Support\ProductosDelRol;
use Carbon\CarbonInterface;

/**
 * Anota —o corrige— cuándo se abrió un lote (21-dic-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * POR QUÉ HACE FALTA
 * ─────────────────────────────────────────────────────────────────────
 *
 * Los kits del laboratorio pasan a stock real. Un kit abierto dura menos
 * que uno sellado, y mientras hay uno abierto las pruebas salen de ese
 * (`ConsultorDeExistencias::enOrdenFefo()`). La apertura se anota sola
 * con el primer examen (`GastosDelServicio`); esto es para cuando el
 * laboratorio la quiere anotar antes —abrió el kit para calibrar— o
 * corregir la que puso el sistema.
 *
 * No mueve el kardex: la cantidad es la misma, abierto o cerrado. Por eso
 * no pide el permiso de ajustar, sino operar el estante donde está el
 * lote. `null` es «sin abrir»: deshace una apertura anotada por error.
 */
final class AnotadorDeApertura
{
    /**
     * @throws AperturaException
     */
    public function anotar(Lote $lote, ?CarbonInterface $fecha): Lote
    {
        if ($fecha instanceof CarbonInterface && $fecha->copy()->startOfDay()->isAfter(now()->startOfDay())) {
            throw AperturaException::enElFuturo($lote->numero);
        }

        if (! $this->estaEnUnEstanteSuyo($lote) || ! ProductosDelRol::puedeManejar($lote->item)) {
            throw AperturaException::noEsDeSuEstante($lote->numero);
        }

        $lote->fecha_apertura = $fecha?->copy()->startOfDay();
        $lote->save();

        return $lote->refresh();
    }

    /**
     * El lote no tiene almacén: lo tiene cada existencia. Alcanza con que
     * una esté en un estante que esta persona opera.
     */
    private function estaEnUnEstanteSuyo(Lote $lote): bool
    {
        $almacenes = Almacen::query()
            ->whereIn('id', Existencia::query()->select('almacen_id')->where('lote_id', $lote->id))
            ->get();

        foreach ($almacenes as $almacen) {
            if (AlmacenesDelUsuario::puedeOperarEn($almacen)) {
                return true;
            }
        }

        return false;
    }
}
