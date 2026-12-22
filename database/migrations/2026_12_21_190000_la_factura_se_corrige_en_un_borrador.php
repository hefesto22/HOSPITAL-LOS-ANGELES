<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La factura emitida vuelve a ser fija; lo que se edita es un borrador
 * (ADR-0010, Mauricio, 21-dic-2026).
 *
 * `2026_12_21_180000` dejaba corregir una factura emitida con su mismo
 * número y guardaba un historial. Eso se va. Queda:
 *
 *   · `factura_borradores`: lo tecleado y nada más. Sin quién, sin
 *     cuándo, sin versiones. No es un documento fiscal.
 *   · `facturas`: ni el cliente, ni los montos, ni la identidad cambian
 *     después de emitir. Solo se anula, como antes.
 *   · `factura_lineas`: sus renglones tampoco. Antes de ese día no los
 *     cuidaba nadie.
 *
 * ⚠️ Migración nueva: las que ya corrieron no se tocan. Sirve igual si la
 * 180000 corrió o si no.
 *
 * 🔴 NO SE PIERDE NADA FISCAL. Si alguna factura alcanzó a corregirse, lo
 * que decía al emitirse está solo en `factura_ediciones`: con una fila
 * adentro, esa tabla se queda donde está, sin que nadie más la escriba.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement($this->facturaFija());
        DB::statement($this->renglonesFijos());

        DB::statement('DROP TRIGGER IF EXISTS factura_lineas_fijas ON factura_lineas');
        DB::statement(
            'CREATE TRIGGER factura_lineas_fijas
             BEFORE INSERT OR UPDATE OR DELETE ON factura_lineas
             FOR EACH ROW EXECUTE FUNCTION sihla_factura_linea_fija()'
        );

        DB::statement('DROP FUNCTION IF EXISTS sihla_correccion_abierta(bigint)');

        if (Schema::hasTable('factura_ediciones') && DB::table('factura_ediciones')->doesntExist()) {
            Schema::drop('factura_ediciones');
            DB::statement('DROP FUNCTION IF EXISTS sihla_edicion_de_factura_fija()');
        }

        if (Schema::hasColumn('facturas', 'entregada_en') && DB::table('facturas')->whereNotNull('entregada_en')->doesntExist()) {
            Schema::table('facturas', function (Blueprint $tabla): void {
                $tabla->dropConstrainedForeignId('entregada_por');
                $tabla->dropColumn('entregada_en');
            });
        }

        Schema::create('factura_borradores', function (Blueprint $tabla): void {
            $tabla->id();
            $tabla->foreignId('sede_id')->constrained('sedes')->restrictOnDelete();

            /* Uno por cuenta: dos borradores de lo mismo serían dos verdades. */
            $tabla->foreignId('cuenta_id')->unique()->constrained('cuentas')->cascadeOnDelete();

            /* La factura que reemplaza, si corrige una. */
            $tabla->foreignId('factura_id')->nullable()->index()->constrained('facturas')->cascadeOnDelete();

            $tabla->jsonb('datos')->nullable();

            /* Cuánto daba al guardarlo; nulo si todavía no se puede emitir. */
            $tabla->decimal('total', 14, 2)->nullable();

            $tabla->index('sede_id');
        });
    }

    /**
     * Los triggers estrictos se quedan: volver atrás no es motivo para
     * dejar una factura emitida sin cuidar.
     */
    public function down(): void
    {
        Schema::dropIfExists('factura_borradores');

        /* Lo que `2026_12_21_180000` espera encontrar para deshacerse. */
        if (! Schema::hasColumn('facturas', 'entregada_en')) {
            Schema::table('facturas', function (Blueprint $tabla): void {
                $tabla->timestampTz('entregada_en')->nullable();
                $tabla->foreignId('entregada_por')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }

    private function facturaFija(): string
    {
        return <<<'SQL'
            CREATE OR REPLACE FUNCTION sihla_factura_inmutable() RETURNS trigger AS $$
            BEGIN
                IF ROW(NEW.*) IS NOT DISTINCT FROM ROW(OLD.*) THEN
                    RETURN NEW;
                END IF;

                IF (NEW.id, NEW.sede_id, NEW.tipo, NEW.numero, NEW.correlativo, NEW.rango_cai_id,
                    NEW.cai, NEW.fecha_limite_emision, NEW.cuenta_id, NEW.cliente_nombre,
                    NEW.cliente_documento, NEW.cliente_documento_tipo, NEW.paciente_nombre,
                    NEW.paciente_documento, NEW.paciente_documento_tipo, NEW.paciente_poliza,
                    NEW.paciente_poliza_tipo, NEW.emitida_en, NEW.fecha_operacion, NEW.bruto,
                    NEW.descuento_legal, NEW.descuento_comercial, NEW.exonerado, NEW.exento,
                    NEW.gravado, NEW.gravado_15, NEW.gravado_18, NEW.isv, NEW.isv_15, NEW.isv_18,
                    NEW.total, NEW.a_cargo_del_seguro, NEW.lineas, NEW.created_by)
                   IS DISTINCT FROM
                   (OLD.id, OLD.sede_id, OLD.tipo, OLD.numero, OLD.correlativo, OLD.rango_cai_id,
                    OLD.cai, OLD.fecha_limite_emision, OLD.cuenta_id, OLD.cliente_nombre,
                    OLD.cliente_documento, OLD.cliente_documento_tipo, OLD.paciente_nombre,
                    OLD.paciente_documento, OLD.paciente_documento_tipo, OLD.paciente_poliza,
                    OLD.paciente_poliza_tipo, OLD.emitida_en, OLD.fecha_operacion, OLD.bruto,
                    OLD.descuento_legal, OLD.descuento_comercial, OLD.exonerado, OLD.exento,
                    OLD.gravado, OLD.gravado_15, OLD.gravado_18, OLD.isv, OLD.isv_15, OLD.isv_18,
                    OLD.total, OLD.a_cargo_del_seguro, OLD.lineas, OLD.created_by)
                THEN
                    RAISE EXCEPTION 'La factura % ya está emitida: su número, su CAI, su cliente y sus montos no se editan. Se anula y se emite otra, o se corrige con una nota de crédito.', OLD.numero
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF OLD.estado <> NEW.estado AND NOT (OLD.estado = 'emitida' AND NEW.estado = 'anulada') THEN
                    RAISE EXCEPTION 'Transición no permitida en la factura %: de % a %.', OLD.numero, OLD.estado, NEW.estado
                        USING ERRCODE = 'restrict_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql
            SQL;
    }

    private function renglonesFijos(): string
    {
        return <<<'SQL'
            CREATE OR REPLACE FUNCTION sihla_factura_linea_fija() RETURNS trigger AS $$
            DECLARE
                cuantas integer;
                puestas integer;
            BEGIN
                /* Si se borró la factura entera —solo en una base de prueba—, sus renglones se van con ella. */
                IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM facturas WHERE id = OLD.factura_id) THEN
                    RETURN OLD;
                END IF;

                /*
                 * Al emitir se escribe la cabecera, que ya dice cuántos
                 * renglones cobran, y después ellos. Uno de más es alguien
                 * agregándole algo a una factura que ya salió.
                 */
                IF TG_OP = 'INSERT' THEN
                    IF NEW.encabezado THEN
                        RETURN NEW;
                    END IF;

                    SELECT lineas INTO cuantas FROM facturas WHERE id = NEW.factura_id;
                    SELECT count(*) INTO puestas FROM factura_lineas WHERE factura_id = NEW.factura_id AND NOT encabezado;

                    IF puestas < cuantas THEN
                        RETURN NEW;
                    END IF;
                END IF;

                RAISE EXCEPTION 'Los renglones de una factura emitida no se editan: se anula y se emite otra.'
                    USING ERRCODE = 'restrict_violation';
            END;
            $$ LANGUAGE plpgsql
            SQL;
    }
};
