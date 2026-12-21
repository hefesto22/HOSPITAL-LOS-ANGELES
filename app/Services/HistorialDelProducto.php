<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoConteo;
use App\Domain\Enums\TipoMovimiento;
use App\Domain\ValueObjects\Decimal;
use App\Models\Ajuste;
use App\Models\AjusteLinea;
use App\Models\Item;
use App\Models\ItemPresentacion;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ─────────────────────────────────────────────────────────────────────
 * EL HISTORIAL DE UN PRODUCTO, EN SU FILA DE EXISTENCIAS (21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «que tenga registro, ya que puede bajar 2 y quizás solo era
 * uno». Lo último que pasó con el producto en los estantes que la persona
 * opera, del más nuevo al más viejo: qué fue, quién, cuándo, de qué lote,
 * cuánto y cuánto quedó. Las bajas que todavía se pueden deshacer lo dicen
 * (`DeshacedorDeBaja`), y lo contado que espera el cierre del conteo
 * también aparece, aunque todavía no mueva nada.
 */
final class HistorialDelProducto
{
    public const CUANTOS = 40;

    /**
     * @param list<int> $almacenes
     *
     * @return list<array{cuando: string, quien: string, que: string, detalle: string, lote: string|null, almacen: string, cantidad: string, entra: bool, saldo: string, linea: int|null, deshacer: bool, deshecha: bool}>
     */
    public function movimientos(Item $producto, array $almacenes): array
    {
        if ($almacenes === []) {
            return [];
        }

        $filas = DB::table('movimientos_kardex as m')
            ->leftJoin('ajuste_lineas as al', 'al.movimiento_id', '=', 'm.id')
            ->leftJoin('users as u', 'u.id', '=', 'm.created_by')
            ->leftJoin('lotes as l', 'l.id', '=', 'm.lote_id')
            ->leftJoin('almacenes as a', 'a.id', '=', 'm.almacen_id')
            ->where('m.item_id', $producto->id)
            ->whereIn('m.almacen_id', $almacenes)
            ->orderByDesc('m.ocurrido_en')
            ->orderByDesc('m.id')
            ->limit(self::CUANTOS)
            ->get([
                'm.tipo', 'm.cantidad', 'm.saldo_despues', 'm.motivo', 'm.ocurrido_en',
                'u.name as quien', 'l.numero as lote', 'a.nombre as almacen', 'al.id as linea',
            ]);

        $idsDeLineas = $filas->pluck('linea')->filter(fn (mixed $id): bool => is_numeric($id))
            ->map(fn (mixed $id): int => (int) $id)->values()->all();

        $lineas = $idsDeLineas === []
            ? collect()
            : AjusteLinea::query()->with('ajuste')->whereKey($idsDeLineas)->get()->keyBy('id');

        $deshechas = $idsDeLineas === []
            ? []
            : Ajuste::query()
                ->whereIn('referencia', array_map(static fn (int $id): string => DeshacedorDeBaja::REFERENCIA.$id, $idsDeLineas))
                ->pluck('referencia')
                ->all();

        $unidad = $producto->unidadDispensacion->codigo ?? 'UND';
        $resultado = [];

        foreach ($filas as $fila) {
            $tipo = TipoMovimiento::tryFrom(is_string($fila->tipo) ? $fila->tipo : '');
            $cantidad = Decimal::de(is_numeric($fila->cantidad) ? (string) $fila->cantidad : '0');
            $lineaId = is_numeric($fila->linea) ? (int) $fila->linea : null;
            $linea = $lineaId === null ? null : $lineas->get($lineaId);

            $deshacer = false;

            if ($linea instanceof AjusteLinea) {
                $deshacer = DeshacedorDeBaja::sePuedeDeshacer($linea->ajuste, $linea);
            }

            $resultado[] = [
                'cuando'   => is_string($fila->ocurrido_en) ? CarbonImmutable::parse($fila->ocurrido_en)->format('d/m/Y H:i') : '—',
                'quien'    => is_string($fila->quien) ? $fila->quien : 'Sistema',
                'que'      => $tipo instanceof TipoMovimiento ? $tipo->etiqueta() : 'Movimiento',
                'detalle'  => is_string($fila->motivo) ? $fila->motivo : '',
                'lote'     => is_string($fila->lote) ? $fila->lote : null,
                'almacen'  => is_string($fila->almacen) ? $fila->almacen : '',
                'cantidad' => ($cantidad->esNegativo() ? '−' : '+')
                    .ItemPresentacion::sinCerosDeMas(($cantidad->esNegativo() ? $cantidad->por('-1') : $cantidad)->redondeado(2))
                    .' '.$unidad,
                'entra'    => ! $cantidad->esNegativo(),
                'saldo'    => ItemPresentacion::sinCerosDeMas(Decimal::de(is_numeric($fila->saldo_despues) ? (string) $fila->saldo_despues : '0')->redondeado(2)).' '.$unidad,
                'linea'    => $lineaId,
                'deshacer' => $deshacer,
                'deshecha' => $lineaId !== null && in_array(DeshacedorDeBaja::REFERENCIA.$lineaId, $deshechas, true),
            ];
        }

        return $resultado;
    }

    /**
     * Lo contado que espera el cierre de un conteo: todavía no movió nada.
     *
     * @param list<int> $almacenes
     *
     * @return list<array{cuando: string, quien: string, contado: string, sistema: string, lote: string|null, conteo: int, notas: string|null}>
     */
    public function contadoSinCerrar(Item $producto, array $almacenes): array
    {
        if ($almacenes === []) {
            return [];
        }

        $filas = DB::table('conteo_lineas as cl')
            ->join('conteos as c', 'c.id', '=', 'cl.conteo_id')
            ->leftJoin('users as u', 'u.id', '=', 'cl.contado_por')
            ->leftJoin('lotes as l', 'l.id', '=', 'cl.lote_id')
            ->where('cl.item_id', $producto->id)
            ->whereIn('c.almacen_id', $almacenes)
            ->where('c.estado', EstadoConteo::Abierto->value)
            ->whereNotNull('cl.cantidad_contada')
            ->orderByDesc('cl.contado_en')
            ->get(['cl.cantidad_contada', 'cl.cantidad_sistema', 'cl.contado_en', 'cl.notas', 'u.name as quien', 'l.numero as lote', 'c.id as conteo']);

        $unidad = $producto->unidadDispensacion->codigo ?? 'UND';
        $resultado = [];

        foreach ($filas as $fila) {
            $resultado[] = [
                'cuando'  => is_string($fila->contado_en) ? CarbonImmutable::parse($fila->contado_en)->format('d/m/Y H:i') : '—',
                'quien'   => is_string($fila->quien) ? $fila->quien : '—',
                'contado' => ItemPresentacion::sinCerosDeMas(Decimal::de(is_numeric($fila->cantidad_contada) ? (string) $fila->cantidad_contada : '0')->redondeado(2)).' '.$unidad,
                'sistema' => ItemPresentacion::sinCerosDeMas(Decimal::de(is_numeric($fila->cantidad_sistema) ? (string) $fila->cantidad_sistema : '0')->redondeado(2)).' '.$unidad,
                'lote'    => is_string($fila->lote) ? $fila->lote : null,
                'conteo'  => (int) $fila->conteo,
                'notas'   => is_string($fila->notas) ? $fila->notas : null,
            ];
        }

        return $resultado;
    }
}
