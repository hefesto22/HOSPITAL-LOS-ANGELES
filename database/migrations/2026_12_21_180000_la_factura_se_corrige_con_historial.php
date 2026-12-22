<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La factura emitida se puede corregir, y cada corrección queda escrita
 * (ADR-0010, Mauricio, 21-dic-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * QUÉ CAMBIA Y QUÉ NO
 * ─────────────────────────────────────────────────────────────────────
 *
 * El trigger `sihla_factura_inmutable()` rechazaba cualquier cambio en el
 * cliente y en los montos. Ahora los divide en tres:
 *
 *   · LO QUE NO CAMBIA NUNCA: número, correlativo, rango, CAI, fecha
 *     límite, tipo, cuenta, fecha y hora de emisión, y el paciente.
 *   · LO QUE CAMBIA SOLO CON SU FILA DE HISTORIAL: el cliente y los
 *     montos. La fila se escribe ANTES, en `factura_ediciones`, y el
 *     trigger la busca. Un UPDATE suelto se sigue rechazando igual.
 *   · LO QUE YA ERA LIBRE: la nota y los comentarios.
 *
 * Una factura anulada o ya entregada no se corrige ni con historial.
 *
 * El plazo de la declaración lo cuida `RestriccionFiscalDeFactura` y no
 * este trigger: depende de `sihla.facturacion.dia_limite_anulacion`, y
 * copiar ese número acá serían dos reglas que un día dirían distinto.
 *
 * ─────────────────────────────────────────────────────────────────────
 * LOS RENGLONES ESTABAN SIN PROTEGER
 * ─────────────────────────────────────────────────────────────────────
 *
 * `factura_lineas` no tenía trigger: la cabecera era inmutable y el
 * detalle se podía editar con un UPDATE sin que nadie se enterara. Desde
 * hoy sus renglones siguen la misma regla que la cabecera.
 *
 * ⚠️ Migración nueva: las que ya corrieron en producción no se tocan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facturas', function (Blueprint $tabla): void {
            /* Cuándo salió el papel del hospital, y quién lo entregó. */
            $tabla->timestampTz('entregada_en')->nullable();
            $tabla->foreignId('entregada_por')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('factura_ediciones', function (Blueprint $tabla): void {
            $tabla->id();

            $tabla->foreignId('sede_id')->constrained('sedes')->restrictOnDelete();
            $tabla->foreignId('factura_id')->constrained('facturas')->cascadeOnDelete();

            /* 1, 2, 3…: la corrección número tal de esta factura. */
            $tabla->unsignedInteger('version');

            $tabla->string('motivo', 300);

            /* Quien corrige declaró que el papel anterior no está afuera. */
            $tabla->boolean('papel_en_el_hospital');

            /* La factura entera, cabecera y renglones, antes y después. */
            $tabla->jsonb('antes');
            $tabla->jsonb('despues');

            $tabla->decimal('total_antes', 14, 2);
            $tabla->decimal('total_despues', 14, 2);

            $tabla->timestampTz('editada_en');
            $tabla->foreignId('editada_por')->constrained('users')->restrictOnDelete();

            $tabla->unique(['factura_id', 'version'], 'factura_ediciones_version_unica');
        });

        DB::statement(
            'ALTER TABLE factura_ediciones ADD CONSTRAINT factura_ediciones_con_motivo
             CHECK (length(btrim(motivo)) >= 10)'
        );

        DB::statement(
            'ALTER TABLE factura_ediciones ADD CONSTRAINT factura_ediciones_papel_en_el_hospital
             CHECK (papel_en_el_hospital)'
        );

        // ── El historial no se edita ni se borra ──────────────────────

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION sihla_edicion_de_factura_fija() RETURNS trigger AS $$
            BEGIN
                /* Si se borró la factura entera —solo en una base de prueba—, su historial se va con ella. */
                IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM facturas WHERE id = OLD.factura_id) THEN
                    RETURN OLD;
                END IF;

                RAISE EXCEPTION 'El historial de correcciones de una factura no se modifica ni se borra.'
                    USING ERRCODE = 'restrict_violation';
            END;
            $$ LANGUAGE plpgsql
        SQL);

        DB::statement(
            'CREATE TRIGGER factura_ediciones_fijas
             BEFORE UPDATE OR DELETE ON factura_ediciones
             FOR EACH ROW EXECUTE FUNCTION sihla_edicion_de_factura_fija()'
        );

        // ── ¿Hay una corrección abierta para esta factura? ────────────

        /*
         * `EditorDeFactura` escribe la fila del historial y anota su id en
         * una variable que vive solo hasta el final de la transacción. Acá
         * se verifica que esa fila exista, que sea de ESTA factura y que
         * sea la última.
         */
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION sihla_correccion_abierta(la_factura bigint) RETURNS numeric AS $$
                SELECT e.total_despues
                  FROM factura_ediciones e
                 WHERE e.id = NULLIF(current_setting('sihla.edicion_factura', true), '')::bigint
                   AND e.factura_id = la_factura
                   AND e.version = (SELECT max(u.version) FROM factura_ediciones u WHERE u.factura_id = la_factura)
            $$ LANGUAGE sql STABLE
        SQL);

        DB::statement($this->triggerConCorreccion());

        // ── Los renglones, con la misma regla ─────────────────────────

        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION sihla_factura_linea_fija() RETURNS trigger AS $$
            DECLARE
                la_factura bigint;
                cuantas integer;
                puestas integer;
            BEGIN
                la_factura := CASE WHEN TG_OP = 'INSERT' THEN NEW.factura_id ELSE OLD.factura_id END;

                IF sihla_correccion_abierta(la_factura) IS NOT NULL THEN
                    RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
                END IF;

                IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM facturas WHERE id = la_factura) THEN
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

                    SELECT lineas INTO cuantas FROM facturas WHERE id = la_factura;
                    SELECT count(*) INTO puestas FROM factura_lineas WHERE factura_id = la_factura AND NOT encabezado;

                    IF puestas < cuantas THEN
                        RETURN NEW;
                    END IF;
                END IF;

                RAISE EXCEPTION 'Los renglones de una factura emitida solo cambian con «Editar factura», que deja el historial.'
                    USING ERRCODE = 'restrict_violation';
            END;
            $$ LANGUAGE plpgsql
        SQL);

        DB::statement(
            'CREATE TRIGGER factura_lineas_fijas
             BEFORE INSERT OR UPDATE OR DELETE ON factura_lineas
             FOR EACH ROW EXECUTE FUNCTION sihla_factura_linea_fija()'
        );
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS factura_lineas_fijas ON factura_lineas');
        DB::statement('DROP FUNCTION IF EXISTS sihla_factura_linea_fija()');

        /*
         * La función primero: el cuerpo de un plpgsql es texto, y si
         * siguiera nombrando lo que se borra reventaría recién la próxima
         * vez que alguien anule una factura.
         */
        DB::statement($this->triggerDeAntes());

        DB::statement('DROP FUNCTION IF EXISTS sihla_correccion_abierta(bigint)');

        Schema::dropIfExists('factura_ediciones');
        DB::statement('DROP FUNCTION IF EXISTS sihla_edicion_de_factura_fija()');

        Schema::table('facturas', function (Blueprint $tabla): void {
            $tabla->dropConstrainedForeignId('entregada_por');
            $tabla->dropColumn('entregada_en');
        });
    }

    private function triggerConCorreccion(): string
    {
        return <<<'SQL'
            CREATE OR REPLACE FUNCTION sihla_factura_inmutable() RETURNS trigger AS $$
            BEGIN
                IF ROW(NEW.*) IS NOT DISTINCT FROM ROW(OLD.*) THEN
                    RETURN NEW;
                END IF;

                /* 1. La identidad del documento fiscal: no cambia nunca. */
                IF (NEW.id, NEW.sede_id, NEW.tipo, NEW.numero, NEW.correlativo, NEW.rango_cai_id,
                    NEW.cai, NEW.fecha_limite_emision, NEW.cuenta_id, NEW.paciente_nombre,
                    NEW.paciente_documento, NEW.paciente_documento_tipo, NEW.paciente_poliza,
                    NEW.paciente_poliza_tipo, NEW.emitida_en, NEW.fecha_operacion, NEW.created_by)
                   IS DISTINCT FROM
                   (OLD.id, OLD.sede_id, OLD.tipo, OLD.numero, OLD.correlativo, OLD.rango_cai_id,
                    OLD.cai, OLD.fecha_limite_emision, OLD.cuenta_id, OLD.paciente_nombre,
                    OLD.paciente_documento, OLD.paciente_documento_tipo, OLD.paciente_poliza,
                    OLD.paciente_poliza_tipo, OLD.emitida_en, OLD.fecha_operacion, OLD.created_by)
                THEN
                    RAISE EXCEPTION 'La factura % ya está emitida: su número, su CAI, su fecha y su paciente no cambian. Si eso está mal, se anula y se emite otra.', OLD.numero
                        USING ERRCODE = 'restrict_violation';
                END IF;

                /* 2. El cliente y los montos: solo con su fila de historial. */
                IF (NEW.cliente_nombre, NEW.cliente_documento, NEW.cliente_documento_tipo,
                    NEW.bruto, NEW.descuento_legal, NEW.descuento_comercial, NEW.exonerado,
                    NEW.exento, NEW.gravado, NEW.gravado_15, NEW.gravado_18, NEW.isv, NEW.isv_15,
                    NEW.isv_18, NEW.total, NEW.a_cargo_del_seguro, NEW.lineas)
                   IS DISTINCT FROM
                   (OLD.cliente_nombre, OLD.cliente_documento, OLD.cliente_documento_tipo,
                    OLD.bruto, OLD.descuento_legal, OLD.descuento_comercial, OLD.exonerado,
                    OLD.exento, OLD.gravado, OLD.gravado_15, OLD.gravado_18, OLD.isv, OLD.isv_15,
                    OLD.isv_18, OLD.total, OLD.a_cargo_del_seguro, OLD.lineas)
                THEN
                    IF OLD.estado <> 'emitida' OR NEW.estado <> 'emitida' THEN
                        RAISE EXCEPTION 'La factura % está anulada: ya no se corrige.', OLD.numero
                            USING ERRCODE = 'restrict_violation';
                    END IF;

                    IF OLD.entregada_en IS NOT NULL THEN
                        RAISE EXCEPTION 'La factura % ya se entregó: no se corrige. Lo que corresponde es una nota de crédito.', OLD.numero
                            USING ERRCODE = 'restrict_violation';
                    END IF;

                    IF sihla_correccion_abierta(OLD.id) IS DISTINCT FROM NEW.total THEN
                        RAISE EXCEPTION 'La factura % ya está emitida: su cliente y sus montos solo cambian con «Editar factura», que deja el historial.', OLD.numero
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END IF;

                /* 3. Entregada es para siempre: el papel ya salió. */
                IF OLD.entregada_en IS NOT NULL AND NEW.entregada_en IS DISTINCT FROM OLD.entregada_en THEN
                    RAISE EXCEPTION 'La factura % ya figura como entregada: eso no se deshace.', OLD.numero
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

    /**
     * El cuerpo que dejó `2026_12_03_160000`, para poder volver atrás.
     */
    private function triggerDeAntes(): string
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
                    NEW.paciente_documento, NEW.paciente_documento_tipo, NEW.paciente_poliza, NEW.paciente_poliza_tipo,
                    NEW.emitida_en, NEW.fecha_operacion, NEW.bruto, NEW.descuento_legal,
                    NEW.descuento_comercial, NEW.exento, NEW.gravado, NEW.isv, NEW.total, NEW.a_cargo_del_seguro, NEW.created_by)
                   IS DISTINCT FROM
                   (OLD.id, OLD.sede_id, OLD.tipo, OLD.numero, OLD.correlativo, OLD.rango_cai_id,
                    OLD.cai, OLD.fecha_limite_emision, OLD.cuenta_id, OLD.cliente_nombre,
                    OLD.cliente_documento, OLD.cliente_documento_tipo, OLD.paciente_nombre,
                    OLD.paciente_documento, OLD.paciente_documento_tipo, OLD.paciente_poliza, OLD.paciente_poliza_tipo,
                    OLD.emitida_en, OLD.fecha_operacion, OLD.bruto, OLD.descuento_legal,
                    OLD.descuento_comercial, OLD.exento, OLD.gravado, OLD.isv, OLD.total, OLD.a_cargo_del_seguro, OLD.created_by)
                THEN
                    RAISE EXCEPTION 'La factura % ya está emitida: su número, su CAI, su cliente y sus montos no se editan. Se corrige con una nota de crédito.', OLD.numero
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
};
