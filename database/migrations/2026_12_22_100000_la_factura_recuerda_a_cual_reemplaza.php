<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La factura que sale de un borrador guarda la fecha de la que corrige y
 * su número (ADR-0010, Mauricio, 22-dic-2026).
 *
 * Congelado al emitir y no calculado al leer: calculado, una factura
 * vieja que había reemplazado a otra empezaba a imprimirse con renglones
 * que no tenía el día que salió. Las que ya existen quedan en nulo y se
 * imprimen igual que siempre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facturas', function (Blueprint $tabla): void {
            $tabla->timestampTz('fecha_original')->nullable();
            $tabla->string('reemplaza_a', 30)->nullable();
        });

        DB::statement(
            'ALTER TABLE facturas ADD CONSTRAINT facturas_reemplazo_completo
             CHECK ((fecha_original IS NULL) = (reemplaza_a IS NULL))'
        );

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION sihla_factura_reemplazo_fijo() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'La factura % ya está emitida: su fecha original y a cuál reemplaza no se editan.', OLD.numero
                    USING ERRCODE = 'restrict_violation';
            END;
            $$ LANGUAGE plpgsql
            SQL);

        DB::statement(
            'CREATE TRIGGER facturas_reemplazo_fijo
             BEFORE UPDATE ON facturas
             FOR EACH ROW
             WHEN ((OLD.fecha_original, OLD.reemplaza_a) IS DISTINCT FROM (NEW.fecha_original, NEW.reemplaza_a))
             EXECUTE FUNCTION sihla_factura_reemplazo_fijo()'
        );
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS facturas_reemplazo_fijo ON facturas');
        DB::statement('DROP FUNCTION IF EXISTS sihla_factura_reemplazo_fijo()');
        DB::statement('ALTER TABLE facturas DROP CONSTRAINT IF EXISTS facturas_reemplazo_completo');

        Schema::table('facturas', function (Blueprint $tabla): void {
            $tabla->dropColumn(['fecha_original', 'reemplaza_a']);
        });
    }
};
