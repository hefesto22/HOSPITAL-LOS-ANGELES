<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\TipoMovimiento;
use App\Domain\ValueObjects\Decimal;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Unidad;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ─────────────────────────────────────────────────────────────────────
 * LO QUE HAY EN EL LABORATORIO, AHORA (21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «un módulo de laboratorio en tiempo real, que lo verán la
 * doctora Angela y el doctor Cardona»: existencias en vivo.
 *
 * Un renglón por producto que maneja laboratorio —kits, tubos, láminas—
 * con lo que queda en su estante, cuándo vence lo primero, desde cuándo
 * está abierto el kit, cuánto se gastó en los últimos días y para cuántos
 * días alcanza a ese ritmo. «Se acaba» sale de ese ritmo y no de un
 * mínimo escrito a mano: no hay que mantener ningún número.
 *
 * Tres consultas para toda la pantalla, sin importar cuántos productos
 * haya (§13.2): los productos, las existencias agrupadas y el kardex
 * agrupado. La página se refresca cada 30 segundos y no puede costar más.
 */
final class ExistenciasDelLaboratorio
{
    /** Cuántos días de gasto se miran para el ritmo. */
    public const DIAS_DE_GASTO = 14;

    /** Desde cuántos días antes de vencer se avisa. */
    public const DIAS_POR_VENCER = 30;

    /** Si alcanza para menos de esto, «se acaba». */
    public const DIAS_QUE_ALCANZA_POCO = 7;

    /**
     * Lo que cuenta como gasto: lo que se usó en un examen o se cobró en
     * una cuenta, y lo que el laboratorio descargó de su turno. No una
     * merma ni un ajuste: eso no dice a qué ritmo se usa.
     */
    private const SALIDAS_DE_GASTO = [
        TipoMovimiento::SalidaPorConsumoDeServicio,
        TipoMovimiento::SalidaPorDispensacion,
    ];

    /**
     * Qué tan urgente es cada estado, para ordenar: lo que hay que mirar
     * primero, arriba.
     */
    private const ORDEN = [
        'vencido'    => 0,
        'cero'       => 1,
        'se_acaba'   => 2,
        'por_vencer' => 3,
        'bien'       => 4,
        'sin_contar' => 5,
    ];

    /**
     * @return list<array{id: int, codigo: string, nombre: string, unidad: string, estado: string, cantidad: string|null, lotes: int, vence: string|null, dias_para_vencer: int|null, abierto: string|null, dias_abierto: int|null, gasto: string, alcanza: int|null, ultimo: string|null}>
     */
    public function filas(): array
    {
        $productos = Item::query()
            ->whereJsonContains('manejan_inventario', 'laboratorio')
            ->where('se_almacena', true)
            ->with('unidadDispensacion:id,codigo')
            ->orderBy('nombre')
            ->get(['id', 'codigo', 'nombre', 'stock_infinito', 'se_almacena', 'es_controlado', 'unidad_dispensacion_id']);

        if ($productos->isEmpty()) {
            return [];
        }

        $ids = array_values($productos->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        $almacenes = array_values(Almacen::query()->delLaboratorio()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

        $existencias = $this->existencias($ids, $almacenes);
        $kardex = $this->kardex($ids, $almacenes);
        $hoy = CarbonImmutable::today();

        $filas = [];

        foreach ($productos as $producto) {
            $filas[] = $this->fila($producto, $existencias[(int) $producto->id] ?? null, $kardex[(int) $producto->id] ?? null, $hoy);
        }

        usort($filas, static fn (array $uno, array $otro): int => [self::ORDEN[$uno['estado']] ?? 9, $uno['nombre']]
            <=> [self::ORDEN[$otro['estado']] ?? 9, $otro['nombre']]);

        return $filas;
    }

    /**
     * Cuántos hay en cada estado, para los recuadros de arriba.
     *
     * @param list<array{estado: string}> $filas
     *
     * @return array<string, int>
     */
    public static function cuantosPorEstado(array $filas): array
    {
        $cuantos = array_fill_keys(array_keys(self::ORDEN), 0);

        foreach ($filas as $fila) {
            $cuantos[$fila['estado']] = ($cuantos[$fila['estado']] ?? 0) + 1;
        }

        return $cuantos;
    }

    /**
     * @param array{cantidad: string, lotes: int, vence: string|null, abierto: string|null}|null $existencia
     * @param array{gasto: string, ultimo: string|null}|null $kardex
     *
     * @return array{id: int, codigo: string, nombre: string, unidad: string, estado: string, cantidad: string|null, lotes: int, vence: string|null, dias_para_vencer: int|null, abierto: string|null, dias_abierto: int|null, gasto: string, alcanza: int|null, ultimo: string|null}
     */
    private function fila(Item $producto, ?array $existencia, ?array $kardex, CarbonImmutable $hoy): array
    {
        $unidad = $producto->unidadDispensacion;
        $infinito = $producto->tieneStockInfinito();
        $cantidad = Decimal::de($existencia['cantidad'] ?? '0');
        $gasto = Decimal::de($kardex['gasto'] ?? '0');

        $vence = $existencia['vence'] ?? null;
        $diasParaVencer = $vence === null ? null : (int) $hoy->diffInDays(CarbonImmutable::parse($vence), false);

        $abierto = $existencia['abierto'] ?? null;
        $diasAbierto = $abierto === null ? null : (int) CarbonImmutable::parse($abierto)->diffInDays($hoy);

        $alcanza = null;

        if (! $infinito && $gasto->mayorQue('0')) {
            $dias = $cantidad->por(self::DIAS_DE_GASTO)->entre($gasto)->redondeado(4);
            $alcanza = (int) explode('.', $dias)[0];
        }

        $estado = match (true) {
            $infinito                                                            => 'sin_contar',
            $diasParaVencer !== null && $diasParaVencer < 0                      => 'vencido',
            ! $cantidad->mayorQue('0')                                           => 'cero',
            $alcanza !== null && $alcanza < self::DIAS_QUE_ALCANZA_POCO          => 'se_acaba',
            $diasParaVencer !== null && $diasParaVencer <= self::DIAS_POR_VENCER => 'por_vencer',
            default                                                              => 'bien',
        };

        return [
            'id'               => (int) $producto->id,
            'codigo'           => $producto->codigo,
            'nombre'           => $producto->nombre,
            'unidad'           => $unidad instanceof Unidad ? $unidad->codigo : 'UND',
            'estado'           => $estado,
            'cantidad'         => $infinito ? null : ItemPresentacion::sinCerosDeMas($cantidad->redondeado(2)),
            'lotes'            => $existencia['lotes'] ?? 0,
            'vence'            => $vence,
            'dias_para_vencer' => $diasParaVencer,
            'abierto'          => $abierto,
            'dias_abierto'     => $diasAbierto,
            'gasto'            => ItemPresentacion::sinCerosDeMas($gasto->redondeado(2)),
            'alcanza'          => $alcanza,
            'ultimo'           => $kardex['ultimo'] ?? null,
        ];
    }

    /**
     * Lo que hay en el estante del laboratorio, por producto: total,
     * cuántos lotes, lo primero que vence y el kit abierto más viejo.
     *
     * @param list<int> $ids
     * @param list<int> $almacenes
     *
     * @return array<int, array{cantidad: string, lotes: int, vence: string|null, abierto: string|null}>
     */
    private function existencias(array $ids, array $almacenes): array
    {
        if ($almacenes === []) {
            return [];
        }

        $filas = DB::table('existencias')
            ->leftJoin('lotes', 'lotes.id', '=', 'existencias.lote_id')
            ->whereIn('existencias.item_id', $ids)
            ->whereIn('existencias.almacen_id', $almacenes)
            ->where('existencias.cantidad', '>', 0)
            ->groupBy('existencias.item_id')
            ->selectRaw(
                'existencias.item_id, sum(existencias.cantidad) as cantidad, count(*) as lotes, '
                .'min(lotes.fecha_vencimiento) as vence, min(lotes.fecha_apertura) as abierto'
            )
            ->get();

        $porItem = [];

        foreach ($filas as $fila) {
            $porItem[(int) $fila->item_id] = [
                'cantidad' => is_numeric($fila->cantidad) ? (string) $fila->cantidad : '0',
                'lotes'    => (int) $fila->lotes,
                'vence'    => is_string($fila->vence) ? mb_substr($fila->vence, 0, 10) : null,
                'abierto'  => is_string($fila->abierto) ? mb_substr($fila->abierto, 0, 10) : null,
            ];
        }

        return $porItem;
    }

    /**
     * Del kardex del laboratorio, por producto: cuánto se gastó en los
     * últimos días y cuándo se movió por última vez.
     *
     * @param list<int> $ids
     * @param list<int> $almacenes
     *
     * @return array<int, array{gasto: string, ultimo: string|null}>
     */
    private function kardex(array $ids, array $almacenes): array
    {
        if ($almacenes === []) {
            return [];
        }

        $tipos = array_map(static fn (TipoMovimiento $tipo): string => $tipo->value, self::SALIDAS_DE_GASTO);
        $marcas = implode(', ', array_fill(0, count($tipos), '?'));

        $filas = DB::table('movimientos_kardex')
            ->whereIn('item_id', $ids)
            ->whereIn('almacen_id', $almacenes)
            ->groupBy('item_id')
            ->selectRaw(
                "item_id, coalesce(sum(-cantidad) filter (where tipo in ({$marcas}) and ocurrido_en >= ?), 0) as gasto, "
                .'max(ocurrido_en) as ultimo',
                [...$tipos, now()->subDays(self::DIAS_DE_GASTO)],
            )
            ->get();

        $porItem = [];

        foreach ($filas as $fila) {
            $porItem[(int) $fila->item_id] = [
                'gasto'  => is_numeric($fila->gasto) ? (string) $fila->gasto : '0',
                'ultimo' => is_string($fila->ultimo) ? $fila->ultimo : null,
            ];
        }

        return $porItem;
    }
}
