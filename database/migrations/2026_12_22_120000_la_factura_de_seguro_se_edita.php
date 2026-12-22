<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La factura de seguro se edita sobre sí misma (Mauricio, 22-dic-2026).
 *
 * «Se edita esa factura sin cambiar CAI ni número de factura ni fecha,
 * solo se editan los datos.» Se van los borradores y la fecha original:
 * ya no sale otra factura, así que no hay nada que reemplace a nada.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 LO QUE LA BASE SIGUE SIN DEJAR
 * ─────────────────────────────────────────────────────────────────────
 *
 * El número, el CAI, las fechas y el paciente no cambian NUNCA. El
 * cliente, los montos y los renglones solo cambian dentro de
 * `EditorDeFactura`, que antes guarda en `factura_copias` cómo estaba: un
 * UPDATE suelto, un import o un script siguen rebotando como siempre.
 *
 * ⚠️ Migración nueva: las que ya corrieron no se tocan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('factura_copias', function (Blueprint $tabla): void {
            $tabla->id();
            $tabla->foreignId('sede_id')->index()->constrained('sedes')->restrictOnDelete();
            $tabla->foreignId('factura_id')->index()->constrained('facturas')->cascadeOnDelete();

            /* La factura y sus renglones, como estaban antes de editarla. */
            $tabla->jsonb('factura');
            $tabla->jsonb('renglones');

            $tabla->timestampTz('guardada_en');
            $tabla->foreignId('guardada_por')->index()->constrained('users')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION sihla_factura_copia_fija() RETURNS trigger AS $$
            BEGIN
                /* Si se borró la factura entera —solo en una base de prueba—, sus copias se van con ella. */
                IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM facturas WHERE id = OLD.factura_id) THEN
                    RETURN OLD;
                END IF;

                RAISE EXCEPTION 'La copia de una factura no se modifica ni se borra.'
                    USING ERRCODE = 'restrict_violation';
            END;
            $$ LANGUAGE plpgsql
            SQL);

        DB::statement(
            'CREATE TRIGGER factura_copias_fijas
             BEFORE UPDATE OR DELETE ON factura_copias
             FOR EACH ROW EXECUTE FUNCTION sihla_factura_copia_fija()'
        );

        /*
         * ¿Se está editando ESTA factura? `EditorDeFactura` anota el id
         * de la copia en una variable que muere con la transacción. Tiene
         * que existir, ser de esta factura y ser la última.
         */
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION sihla_factura_en_edicion(la_factura bigint) RETURNS boolean AS $$
                SELECT COALESCE(
                    (SELECT max(c.id) FROM factura_copias c WHERE c.factura_id = la_factura)
                        = NULLIF(current_setting('sihla.edicion_factura', true), '')::bigint,
                    false
                )
            $$ LANGUAGE sql STABLE
            SQL);

        DB::statement($this->factura(seEdita: true));
        DB::statement($this->renglones(seEditan: true));

        DB::statement('DROP TRIGGER IF EXISTS facturas_reemplazo_fijo ON facturas');
        DB::statement('DROP FUNCTION IF EXISTS sihla_factura_reemplazo_fijo()');
        DB::statement('ALTER TABLE facturas DROP CONSTRAINT IF EXISTS facturas_reemplazo_completo');

        Schema::table('facturas', function (Blueprint $tabla): void {
            $tabla->dropColumn(['fecha_original', 'reemplaza_a']);
        });

        Schema::dropIfExists('factura_borradores');
    }

    public function down(): void
    {
        DB::statement($this->factura(seEdita: false));
        DB::statement($this->renglones(seEditan: false));
        DB::statement('DROP FUNCTION IF EXISTS sihla_factura_en_edicion(bigint)');

        Schema::dropIfExists('factura_copias');
        DB::statement('DROP FUNCTION IF EXISTS sihla_factura_copia_fija()');

        /* Lo que `2026_12_22_100000` espera encontrar para deshacerse. */
        Schema::table('facturas', function (Blueprint $tabla): void {
            $tabla->timestampTz('fecha_original')->nullable();
            $tabla->string('reemplaza_a', 30)->nullable();
        });
    }

    private function factura(bool $seEdita): string
    {
        $salvo = $seEdita ? "AND NOT (OLD.estado = 'emitida' AND NEW.estado = 'emitida' AND sihla_factura_en_edicion(OLD.id))" : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION sihla_factura_inmutable() RETURNS trigger AS \$\$
            BEGIN
                IF ROW(NEW.*) IS NOT DISTINCT FROM ROW(OLD.*) THEN
                    RETURN NEW;
                END IF;

                /* Lo que hace que sea ESA factura: no cambia nunca, ni al editarla. */
                IF (NEW.id, NEW.sede_id, NEW.tipo, NEW.numero, NEW.correlativo, NEW.rango_cai_id,
                    NEW.cai, NEW.fecha_limite_emision, NEW.cuenta_id, NEW.convenio_id, NEW.paciente_nombre,
                    NEW.paciente_documento, NEW.paciente_documento_tipo, NEW.paciente_poliza,
                    NEW.paciente_poliza_tipo, NEW.emitida_en, NEW.fecha_operacion, NEW.created_by)
                   IS DISTINCT FROM
                   (OLD.id, OLD.sede_id, OLD.tipo, OLD.numero, OLD.correlativo, OLD.rango_cai_id,
                    OLD.cai, OLD.fecha_limite_emision, OLD.cuenta_id, OLD.convenio_id, OLD.paciente_nombre,
                    OLD.paciente_documento, OLD.paciente_documento_tipo, OLD.paciente_poliza,
                    OLD.paciente_poliza_tipo, OLD.emitida_en, OLD.fecha_operacion, OLD.created_by)
                THEN
                    RAISE EXCEPTION 'La factura % ya está emitida: su número, su CAI, su fecha y su paciente no cambian.', OLD.numero
                        USING ERRCODE = 'restrict_violation';
                END IF;

                /* El cliente y los montos: solo desde «Editar factura». */
                IF (NEW.cliente_nombre, NEW.cliente_documento, NEW.cliente_documento_tipo, NEW.bruto,
                    NEW.descuento_legal, NEW.descuento_comercial, NEW.exonerado, NEW.exento,
                    NEW.gravado, NEW.gravado_15, NEW.gravado_18, NEW.isv, NEW.isv_15, NEW.isv_18,
                    NEW.total, NEW.a_cargo_del_seguro, NEW.lineas)
                   IS DISTINCT FROM
                   (OLD.cliente_nombre, OLD.cliente_documento, OLD.cliente_documento_tipo, OLD.bruto,
                    OLD.descuento_legal, OLD.descuento_comercial, OLD.exonerado, OLD.exento,
                    OLD.gravado, OLD.gravado_15, OLD.gravado_18, OLD.isv, OLD.isv_15, OLD.isv_18,
                    OLD.total, OLD.a_cargo_del_seguro, OLD.lineas)
                   {$salvo}
                THEN
                    RAISE EXCEPTION 'La factura % ya está emitida: su cliente y sus montos no se cambian por fuera del sistema.', OLD.numero
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF OLD.estado <> NEW.estado AND NOT (OLD.estado = 'emitida' AND NEW.estado = 'anulada') THEN
                    RAISE EXCEPTION 'Transición no permitida en la factura %: de % a %.', OLD.numero, OLD.estado, NEW.estado
                        USING ERRCODE = 'restrict_violation';
                END IF;

                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql
            SQL;
    }

    private function renglones(bool $seEditan): string
    {
        $salvo = $seEditan
            ? "IF TG_OP = 'DELETE' AND sihla_factura_en_edicion(OLD.factura_id) THEN RETURN OLD; END IF;"
            : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION sihla_factura_linea_fija() RETURNS trigger AS \$\$
            DECLARE
                cuantas integer;
                puestas integer;
            BEGIN
                /* Si se borró la factura entera —solo en una base de prueba—, sus renglones se van con ella. */
                IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM facturas WHERE id = OLD.factura_id) THEN
                    RETURN OLD;
                END IF;

                {$salvo}

                /*
                 * La cabecera ya dice cuántos renglones cobran, y después
                 * se escriben ellos. Uno de más es alguien agregándole
                 * algo a una factura que ya salió.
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

                RAISE EXCEPTION 'Los renglones de una factura emitida no se cambian por fuera del sistema.'
                    USING ERRCODE = 'restrict_violation';
            END;
            \$\$ LANGUAGE plpgsql
            SQL;
    }
};
