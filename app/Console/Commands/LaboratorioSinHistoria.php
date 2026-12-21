<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Almacen;
use App\Models\Item;
use App\Services\UbicadorDeProducto;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder as ConsultaBase;
use Illuminate\Support\Facades\DB;

/**
 * 🔴 SOLO PARA PRUEBAS: borra todo rastro del inventario de laboratorio
 * (21-dic-2026).
 *
 * Mauricio: «que no haya registro de que algo se cargó al sistema; es para
 * hacer el conteo inicial, queremos probar eso». Deja los productos que
 * maneja laboratorio como recién creados: stock real, en cero y sin
 * historia, así el botón «Inventario inicial» se prueba desde el principio.
 *
 * Borra de esos productos: movimientos del kardex, existencias, costos,
 * lotes, líneas de ajustes, recepciones y conteos (y los encabezados que
 * quedan vacíos en el laboratorio), y lo que gastaron los exámenes. Los
 * cargos de las cuentas QUEDAN: solo pierden el enlace al lote y al
 * movimiento.
 *
 * El kardex y los ajustes no se dejan borrar (§9.0.3): para esto se apagan
 * sus candados DENTRO de la transacción y se vuelven a encender antes de
 * terminar. Si algo falla, PostgreSQL deshace todo, candados incluidos.
 *
 * Se niega a correr fuera de local o del entorno de pruebas: en producción
 * esto sería borrar evidencia.
 */
final class LaboratorioSinHistoria extends Command
{
    protected $signature = 'sihla:laboratorio-sin-historia {--forzar : Correr sin preguntar}';

    protected $description = 'SOLO PRUEBAS: borra todo rastro del inventario de laboratorio para volver a probar el conteo inicial.';

    /** Las tablas cuyas filas de estos productos se borran. */
    private const SE_BORRAN = [
        'movimientos_kardex', 'existencias', 'costos_promedio', 'lotes',
        'ajuste_lineas', 'recepcion_lineas', 'conteo_lineas', 'consumos_de_cargo',
    ];

    public function handle(UbicadorDeProducto $ubicador): int
    {
        if (! self::esUnEntornoDePruebas()) {
            $this->error('Esto solo corre en local o en el entorno de pruebas. En producción sería borrar evidencia.');

            return self::FAILURE;
        }

        $productos = Item::query()->whereJsonContains('manejan_inventario', 'laboratorio')->orderBy('codigo')->get();

        if ($productos->isEmpty()) {
            $this->info('No hay productos que maneje laboratorio.');

            return self::SUCCESS;
        }

        $this->line($productos->count().' productos de laboratorio: '.$productos->pluck('codigo')->implode(', '));

        if (! $this->option('forzar')
            && ! $this->confirm('¿Borrar TODO su historial de inventario? No se puede deshacer.')) {
            $this->warn('No se tocó nada.');

            return self::SUCCESS;
        }

        $ids = $productos->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $laboratorios = Almacen::query()->deTodasLasSedes()->delLaboratorio()->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)->all();

        $borrado = DB::transaction(function () use ($ids, $laboratorios, $productos, $ubicador): array {
            $movimientos = DB::table('movimientos_kardex')->whereIn('item_id', $ids)->pluck('id')->all();
            $lotes = DB::table('lotes')->whereIn('item_id', $ids)->pluck('id')->all();
            $referencias = self::quienesApuntanAlKardexYALosLotes();
            $tablas = array_values(array_unique([...self::SE_BORRAN, 'ajustes', 'recepciones', 'conteos',
                ...array_column($referencias, 'tabla')]));

            foreach ($tablas as $tabla) {
                DB::statement('ALTER TABLE '.self::nombre($tabla).' DISABLE TRIGGER USER');
            }

            /*
             * Lo que no se borra y apunta a lo que sí —un cargo de tubos con
             * su lote y su movimiento— se queda sin el enlace.
             */
            foreach ($referencias as $referencia) {
                if (in_array($referencia['tabla'], self::SE_BORRAN, true)) {
                    continue;
                }

                $apuntados = $referencia['referida'] === 'lotes' ? $lotes : $movimientos;

                if ($apuntados !== []) {
                    DB::table($referencia['tabla'])
                        ->whereIn($referencia['columna'], $apuntados)
                        ->update([$referencia['columna'] => null]);
                }
            }

            $cuantos = [];

            $cuantos['lo que gastaron los exámenes'] = DB::table('consumos_de_cargo')->whereIn('insumo_id', $ids)->delete();
            $cuantos['líneas de ajustes'] = DB::table('ajuste_lineas')->whereIn('item_id', $ids)->delete();
            $cuantos['líneas de recepciones'] = DB::table('recepcion_lineas')->whereIn('item_id', $ids)->delete();
            $cuantos['líneas de conteos'] = DB::table('conteo_lineas')->whereIn('item_id', $ids)->delete();

            $cuantos['ajustes vacíos'] = DB::table('ajustes')->whereIn('almacen_id', $laboratorios)
                ->whereNotExists(function (ConsultaBase $sub): void {
                    $sub->from('ajuste_lineas')->whereColumn('ajuste_lineas.ajuste_id', 'ajustes.id');
                })
                ->delete();
            $cuantos['recepciones vacías'] = DB::table('recepciones')->whereIn('almacen_id', $laboratorios)
                ->whereNotExists(function (ConsultaBase $sub): void {
                    $sub->from('recepcion_lineas')->whereColumn('recepcion_lineas.recepcion_id', 'recepciones.id');
                })
                ->delete();
            $cuantos['conteos vacíos'] = DB::table('conteos')->whereIn('almacen_id', $laboratorios)
                ->whereNotExists(function (ConsultaBase $sub): void {
                    $sub->from('conteo_lineas')->whereColumn('conteo_lineas.conteo_id', 'conteos.id');
                })
                ->delete();

            $cuantos['existencias'] = DB::table('existencias')->whereIn('item_id', $ids)->delete();
            $cuantos['movimientos del kardex'] = DB::table('movimientos_kardex')->whereIn('item_id', $ids)->delete();
            $cuantos['costos'] = DB::table('costos_promedio')->whereIn('item_id', $ids)->delete();
            $cuantos['lotes'] = DB::table('lotes')->whereIn('item_id', $ids)->delete();

            foreach ($tablas as $tabla) {
                DB::statement('ALTER TABLE '.self::nombre($tabla).' ENABLE TRIGGER USER');
            }

            /* Stock real, en cero, sin lugares de infinito: como recién creados. */
            foreach ($productos as $producto) {
                if ($producto->stock_infinito) {
                    $producto->stock_infinito = false;
                    $producto->save();
                }

                $ubicador->cerrarTodas($producto, 'SIN HISTORIA PARA VOLVER A PROBAR EL CONTEO INICIAL');
            }

            return $cuantos;
        });

        foreach ($borrado as $que => $cuantos) {
            $this->line("  {$que}: {$cuantos}");
        }

        $this->info("✓ {$productos->count()} productos de laboratorio sin historia: stock real, en cero. "
            .'En Existencias, cada uno tiene «Inventario inicial».');

        return self::SUCCESS;
    }

    private static function esUnEntornoDePruebas(): bool
    {
        $url = config('app.url');

        return app()->environment('local', 'testing')
            || str_contains(base_path(), 'pruebas')
            || (is_string($url) && str_contains(mb_strtolower($url), 'pruebas'));
    }

    /**
     * Las columnas que apuntan al kardex o a los lotes, leídas de la base:
     * si mañana otra tabla apunta a un lote, esto la encuentra sola.
     *
     * @return list<array{tabla: string, columna: string, referida: string}>
     */
    private static function quienesApuntanAlKardexYALosLotes(): array
    {
        $filas = DB::select(
            "SELECT cl.relname AS tabla, a.attname AS columna, ref.relname AS referida
               FROM pg_constraint c
               JOIN pg_class cl ON cl.oid = c.conrelid
               JOIN pg_class ref ON ref.oid = c.confrelid
               JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
              WHERE c.contype = 'f'
                AND c.conparentid = 0
                AND ref.relname IN ('movimientos_kardex', 'lotes')"
        );

        $referencias = [];

        foreach ($filas as $fila) {
            if (is_object($fila) && is_string($fila->tabla ?? null) && is_string($fila->columna ?? null)
                && is_string($fila->referida ?? null)) {
                $referencias[] = ['tabla' => $fila->tabla, 'columna' => $fila->columna, 'referida' => $fila->referida];
            }
        }

        return $referencias;
    }

    /**
     * El nombre de la tabla entre comillas dobles: viene de la base o de
     * una lista fija, pero va pegado a SQL.
     */
    private static function nombre(string $tabla): string
    {
        return '"'.str_replace('"', '""', $tabla).'"';
    }
}
