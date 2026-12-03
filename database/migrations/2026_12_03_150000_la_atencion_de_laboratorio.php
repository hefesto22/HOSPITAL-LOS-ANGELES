<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ─────────────────────────────────────────────────────────────────────────
 * LABORATORIO COMO TIPO DE ATENCIÓN (Mauricio, 3-dic-2026)
 * ─────────────────────────────────────────────────────────────────────────
 *
 * «Hay personas que solo van por exámenes de laboratorio.» Hasta hoy se
 * abrían como «Consulta externa», y la cuenta decía una consulta que no
 * hubo. `TipoEncuentro::Laboratorio` es su propio tipo: no ocupa cama, no
 * es emergencia, y en las listas se distingue del resto.
 *
 * Solo cambia el CHECK que defiende los valores de `encuentros.tipo`
 * (§12): la columna ya es texto. Se cambia en una transacción, con la
 * tabla bloqueada lo que tarda en validar —segundos—.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE encuentros DROP CONSTRAINT IF EXISTS encuentros_tipo_conocido');

        DB::statement(
            "ALTER TABLE encuentros ADD CONSTRAINT encuentros_tipo_conocido
             CHECK (tipo IN ('ambulatorio', 'laboratorio', 'emergencia', 'hospitalizacion', 'cirugia', 'externo'))"
        );
    }

    /**
     * ⚠️ Revertir falla si ya hay atenciones de laboratorio: no se
     * reescriben a otro tipo, que sería inventar lo que pasó.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE encuentros DROP CONSTRAINT IF EXISTS encuentros_tipo_conocido');

        DB::statement(
            "ALTER TABLE encuentros ADD CONSTRAINT encuentros_tipo_conocido
             CHECK (tipo IN ('ambulatorio', 'emergencia', 'hospitalizacion', 'cirugia', 'externo'))"
        );
    }
};
