<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * LA YARDA DE LA LISTA DE INSUMOS (Mauricio, 1-dic-2026).
 *
 * El papel para esterilizar se compra en rollos de 200 yardas y el
 * hospital le puso precio a la yarda. CENTÍMETRO y METRO ya existían; la
 * yarda no, y sin ella `catalogo:insumos` no tendría en qué dispensarlo.
 *
 * Es de longitud y admite fracción, igual que el metro: se puede cortar
 * yarda y media.
 *
 * Va en una migración y no solo en `UnidadesSeeder`, por lo mismo que
 * `2026_10_14_120000_las_unidades_que_pide_la_lista_de_productos`: entra
 * sola con el `migrate --force` del despliegue, y si el hospital ya la
 * creó desde la pantalla —con este código o con el mismo nombre— no la
 * duplica ni la pisa.
 */
return new class extends Migration
{
    private const CODIGO = 'YARDA';

    private const NOMBRE = 'YARDA';

    public function up(): void
    {
        $yaEsta = DB::table('unidades')
            ->whereNull('deleted_at')
            ->where(function (Builder $consulta): void {
                $consulta->where('codigo', self::CODIGO)
                    ->orWhereRaw('upper(btrim(nombre)) = ?', [self::NOMBRE]);
            })
            ->exists();

        if ($yaEsta) {
            return;
        }

        $ahora = now();

        DB::table('unidades')->insert([
            'codigo'           => self::CODIGO,
            'nombre'           => self::NOMBRE,
            'simbolo'          => 'yd',
            'magnitud'         => 'longitud',
            'permite_fraccion' => true,
            'contiene_envases' => false,
            'created_at'       => $ahora,
            'updated_at'       => $ahora,
        ]);
    }

    /**
     * ⚠️ Solo si nadie la usa: las llaves foráneas son RESTRICT.
     */
    public function down(): void
    {
        $consulta = DB::table('unidades')->where('codigo', self::CODIGO);

        foreach ([
            ['items', 'unidad_dispensacion_id'],
            ['items', 'unidad_fraccion_id'],
            ['item_presentaciones', 'unidad_id'],
            ['cargos', 'unidad_id'],
            ['presupuesto_lineas', 'unidad_id'],
        ] as [$tabla, $columna]) {
            $consulta->whereNotExists(
                fn (Builder $q) => $q->from($tabla)->whereColumn("{$tabla}.{$columna}", 'unidades.id'),
            );
        }

        $consulta->delete();
    }
};
