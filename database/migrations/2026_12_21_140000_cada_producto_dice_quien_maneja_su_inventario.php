<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Quién maneja el inventario de cada producto (Mauricio, 21-dic-2026).
 *
 * «Debe haber para seleccionar más de uno: laboratorio, farmacia, bodega;
 * que se seleccione desde dónde se maneja el inventario, porque si lo
 * maneja laboratorio los otros no pueden tocar esas existencias.»
 *
 * Reemplaza la marca de sí/no de laboratorio de la migración anterior por
 * la lista de áreas (`sihla.inventario.areas_de_inventario`). Lo de
 * siempre lo manejan farmacia y bodega; lo que estaba marcado para
 * laboratorio, solo laboratorio. Un área que no está en la lista no
 * recibe, ni mueve, ni cuenta, ni ajusta ese producto (`ProductosDelRol`).
 *
 * Columna con default constante: PostgreSQL no reescribe la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            "ALTER TABLE items ADD COLUMN manejan_inventario jsonb NOT NULL DEFAULT '[\"farmacia\", \"bodega\"]'::jsonb"
        );

        DB::statement(
            "UPDATE items SET manejan_inventario = '[\"laboratorio\"]'::jsonb WHERE lo_maneja_laboratorio"
        );

        DB::statement(
            "ALTER TABLE items ADD CONSTRAINT items_manejan_inventario_es_lista
             CHECK (jsonb_typeof(manejan_inventario) = 'array' AND jsonb_array_length(manejan_inventario) > 0)"
        );

        DB::statement('ALTER TABLE items DROP COLUMN lo_maneja_laboratorio');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE items ADD COLUMN lo_maneja_laboratorio boolean NOT NULL DEFAULT false');

        DB::statement(
            "UPDATE items SET lo_maneja_laboratorio = true WHERE manejan_inventario @> '[\"laboratorio\"]'::jsonb"
        );

        DB::statement('ALTER TABLE items DROP CONSTRAINT IF EXISTS items_manejan_inventario_es_lista');
        DB::statement('ALTER TABLE items DROP COLUMN manejan_inventario');
    }
};
