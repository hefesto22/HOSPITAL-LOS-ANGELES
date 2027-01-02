<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ─────────────────────────────────────────────────────────────────────
 * LA ADMINISTRACIÓN REVISA CADA CORTE (Mauricio, 2-ene-2027)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «Que diga qué corte está bien y cuál está mal, para que lo corrija el
 * usuario que cerró ese turno y le aparezca notificación.»
 *
 *   revision        null       nadie lo ha revisado
 *                   bien       la administración lo dio por bueno
 *                   mal        hay que corregirlo; `revision_nota` dice qué
 *                   corregido  quien lo cerró ya lo corrigió: por revisar
 *                              de nuevo
 *   revisado_por    quién lo marcó, y cuándo (`revisado_en`)
 *   corregido_por   quién lo corrigió, y cuándo (`corregido_en`)
 *
 * El antes y el después de cada corrección van al registro de actividad.
 *
 * Columnas nuevas nulas en una tabla de decenas de filas: no bloquea, y
 * los turnos ya cerrados quedan «sin revisar».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('turnos_de_caja', function (Blueprint $tabla): void {
            $tabla->string('revision', 20)->nullable();
            $tabla->string('revision_nota', 300)->nullable();
            $tabla->foreignId('revisado_por')->nullable()->constrained('users')->nullOnDelete();
            $tabla->timestampTz('revisado_en')->nullable();
            $tabla->foreignId('corregido_por')->nullable()->constrained('users')->nullOnDelete();
            $tabla->timestampTz('corregido_en')->nullable();
        });

        DB::statement(
            "ALTER TABLE turnos_de_caja ADD CONSTRAINT turnos_de_caja_revision_conocida
             CHECK (revision IS NULL OR revision IN ('bien', 'mal', 'corregido'))"
        );

        /*
         * Se revisa un corte, y un turno abierto todavía no lo tiene.
         */
        DB::statement(
            "ALTER TABLE turnos_de_caja ADD CONSTRAINT turnos_de_caja_revision_solo_cerrado
             CHECK (revision IS NULL OR estado = 'cerrado')"
        );

        /*
         * «Está mal» sin decir qué no le sirve a quien lo corrige.
         */
        DB::statement(
            "ALTER TABLE turnos_de_caja ADD CONSTRAINT turnos_de_caja_mal_dice_que
             CHECK (revision IS DISTINCT FROM 'mal' OR revision_nota IS NOT NULL)"
        );

        /*
         * El aviso de arriba de la pantalla pregunta esto en cada página
         * que abre la cajera: los suyos que están por corregir.
         */
        DB::statement(
            "CREATE INDEX turnos_de_caja_por_corregir
             ON turnos_de_caja (cerrado_por)
             WHERE revision = 'mal'"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS turnos_de_caja_por_corregir');

        foreach (['turnos_de_caja_mal_dice_que', 'turnos_de_caja_revision_solo_cerrado', 'turnos_de_caja_revision_conocida'] as $restriccion) {
            DB::statement("ALTER TABLE turnos_de_caja DROP CONSTRAINT IF EXISTS {$restriccion}");
        }

        Schema::table('turnos_de_caja', function (Blueprint $tabla): void {
            $tabla->dropConstrainedForeignId('corregido_por');
            $tabla->dropConstrainedForeignId('revisado_por');
            $tabla->dropColumn(['revision', 'revision_nota', 'revisado_en', 'corregido_en']);
        });
    }
};
