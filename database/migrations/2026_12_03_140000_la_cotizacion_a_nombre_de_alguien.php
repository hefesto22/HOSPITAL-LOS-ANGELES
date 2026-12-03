<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La cotización a nombre de alguien que todavía no es paciente, y si ya
 * se le entregó (Mauricio, 3-dic-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * «A VECES PIDEN COTIZACIÓN SOLO POR EXÁMENES»
 * ─────────────────────────────────────────────────────────────────────
 *
 * Alguien llega o llama a preguntar cuánto le salen tres exámenes. Hasta
 * acá había que registrarlo como paciente —expediente, identidad— para
 * poder darle un papel con el precio, y nadie registra a quien solo
 * pregunta. Ahora el presupuesto va a nombre de un paciente registrado
 * O a nombre de alguien escrito a mano, con un teléfono si lo deja.
 *
 * Las dos cosas no van juntas: si se elige al paciente, el nombre suelto
 * se borra. Y lo que no se puede es ninguna de las dos: un papel sin a
 * quién se le prometió el precio es el que nadie sabe explicar después.
 *
 * Para agregarlo a una cuenta SÍ hace falta el paciente: la cuenta es de
 * un expediente. Lo exige la base, no solo el botón.
 *
 * ─────────────────────────────────────────────────────────────────────
 * ENVIADO NO ES UN ESTADO NUEVO
 * ─────────────────────────────────────────────────────────────────────
 *
 * Vigente → Enviado → Anulado son lo que ve quien cotiza, pero «enviado»
 * es solo una marca de cuándo y quién se lo entregó: el presupuesto
 * sigue en borrador, se sigue corrigiendo y se puede agregar a la cuenta
 * igual. Un estado nuevo habría obligado a tocar el trigger de los
 * renglones, el índice de la bandeja y cada lugar que pregunta «¿se puede
 * editar?», para algo que no cambia ninguna regla.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE presupuestos ALTER COLUMN expediente_id DROP NOT NULL');
        DB::statement('ALTER TABLE presupuestos ALTER COLUMN persona_id DROP NOT NULL');

        Schema::table('presupuestos', function (Blueprint $tabla): void {
            $tabla->string('a_nombre_de', 150)->nullable();
            $tabla->string('telefono', 30)->nullable();

            $tabla->timestampTz('enviado_en')->nullable();
            $tabla->foreignId('enviado_por')->nullable()->constrained('users')->nullOnDelete();
            $tabla->index('enviado_por');
        });

        DB::statement(
            "ALTER TABLE presupuestos ADD CONSTRAINT presupuestos_tiene_a_quien
             CHECK (expediente_id IS NOT NULL OR length(btrim(coalesce(a_nombre_de, ''))) >= 3)"
        );

        DB::statement(
            'ALTER TABLE presupuestos ADD CONSTRAINT presupuestos_paciente_o_nombre
             CHECK (expediente_id IS NULL OR a_nombre_de IS NULL)'
        );

        DB::statement(
            'ALTER TABLE presupuestos ADD CONSTRAINT presupuestos_paciente_completo
             CHECK ((expediente_id IS NULL) = (persona_id IS NULL))'
        );

        DB::statement(
            'ALTER TABLE presupuestos ADD CONSTRAINT presupuestos_sin_paciente_sin_ingreso
             CHECK (expediente_id IS NOT NULL OR encuentro_id IS NULL)'
        );

        DB::statement(
            "ALTER TABLE presupuestos ADD CONSTRAINT presupuestos_a_la_cuenta_con_paciente
             CHECK (estado <> 'agregado' OR expediente_id IS NOT NULL)"
        );
    }

    /**
     * ⚠️ Falla si ya hay cotizaciones a nombre de alguien sin registrar:
     * volver a exigir el paciente las dejaría sin a quién. Es a propósito
     * —deshacer esto no puede borrar papeles que alguien tiene en la
     * mano—.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE presupuestos DROP CONSTRAINT IF EXISTS presupuestos_a_la_cuenta_con_paciente');
        DB::statement('ALTER TABLE presupuestos DROP CONSTRAINT IF EXISTS presupuestos_sin_paciente_sin_ingreso');
        DB::statement('ALTER TABLE presupuestos DROP CONSTRAINT IF EXISTS presupuestos_paciente_completo');
        DB::statement('ALTER TABLE presupuestos DROP CONSTRAINT IF EXISTS presupuestos_paciente_o_nombre');
        DB::statement('ALTER TABLE presupuestos DROP CONSTRAINT IF EXISTS presupuestos_tiene_a_quien');

        Schema::table('presupuestos', function (Blueprint $tabla): void {
            $tabla->dropIndex(['enviado_por']);
            $tabla->dropConstrainedForeignId('enviado_por');
            $tabla->dropColumn(['a_nombre_de', 'telefono', 'enviado_en']);
        });

        DB::statement('ALTER TABLE presupuestos ALTER COLUMN persona_id SET NOT NULL');
        DB::statement('ALTER TABLE presupuestos ALTER COLUMN expediente_id SET NOT NULL');
    }
};
