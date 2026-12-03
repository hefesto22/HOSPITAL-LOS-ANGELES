<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ─────────────────────────────────────────────────────────────────────────
 * PÓLIZA O NÚMERO DE SERIE (Mauricio, 3-dic-2026)
 * ─────────────────────────────────────────────────────────────────────────
 *
 * «Donde dice número de póliza, que esté también número de serie»: el
 * carné del Hospital Militar no trae póliza, trae un «No. Serie» del
 * beneficiario (FAHO-5551-A). El número sigue en la misma columna
 * —`cuentas.numero_poliza`, `facturas.paciente_poliza`— y al lado se
 * guarda cuál de los dos es, para que la factura diga «No. de serie» y no
 * «Póliza».
 *
 * En la factura entra al trigger de inmutabilidad junto al número: lo que
 * dice el papel emitido no cambia después. Las que ya existen quedan como
 * póliza, que es lo que dicen.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE cuentas ADD COLUMN numero_poliza_tipo varchar(10) NOT NULL DEFAULT 'poliza'");
        DB::statement(
            "ALTER TABLE cuentas ADD CONSTRAINT cuentas_numero_poliza_tipo_conocido
             CHECK (numero_poliza_tipo IN ('poliza', 'serie'))"
        );

        DB::statement("ALTER TABLE facturas ADD COLUMN paciente_poliza_tipo varchar(10) NOT NULL DEFAULT 'poliza'");
        DB::statement(
            "ALTER TABLE facturas ADD CONSTRAINT facturas_paciente_poliza_tipo_conocido
             CHECK (paciente_poliza_tipo IN ('poliza', 'serie'))"
        );

        DB::statement($this->triggerInmutable(conElTipo: true));
    }

    public function down(): void
    {
        DB::statement($this->triggerInmutable(conElTipo: false));

        DB::statement('ALTER TABLE facturas DROP CONSTRAINT IF EXISTS facturas_paciente_poliza_tipo_conocido');
        DB::statement('ALTER TABLE facturas DROP COLUMN IF EXISTS paciente_poliza_tipo');

        DB::statement('ALTER TABLE cuentas DROP CONSTRAINT IF EXISTS cuentas_numero_poliza_tipo_conocido');
        DB::statement('ALTER TABLE cuentas DROP COLUMN IF EXISTS numero_poliza_tipo');
    }

    /**
     * El trigger de `2026_11_06_100000`, con el tipo del número junto al
     * número.
     */
    private function triggerInmutable(bool $conElTipo): string
    {
        $nuevo = $conElTipo ? ', NEW.paciente_poliza_tipo' : '';
        $viejo = $conElTipo ? ', OLD.paciente_poliza_tipo' : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION sihla_factura_inmutable() RETURNS trigger AS \$\$
            BEGIN
                IF ROW(NEW.*) IS NOT DISTINCT FROM ROW(OLD.*) THEN
                    RETURN NEW;
                END IF;

                IF (NEW.id, NEW.sede_id, NEW.tipo, NEW.numero, NEW.correlativo, NEW.rango_cai_id,
                    NEW.cai, NEW.fecha_limite_emision, NEW.cuenta_id, NEW.cliente_nombre,
                    NEW.cliente_documento, NEW.cliente_documento_tipo, NEW.paciente_nombre,
                    NEW.paciente_documento, NEW.paciente_documento_tipo, NEW.paciente_poliza{$nuevo},
                    NEW.emitida_en, NEW.fecha_operacion, NEW.bruto, NEW.descuento_legal,
                    NEW.descuento_comercial, NEW.exento, NEW.gravado, NEW.isv, NEW.total, NEW.a_cargo_del_seguro, NEW.created_by)
                   IS DISTINCT FROM
                   (OLD.id, OLD.sede_id, OLD.tipo, OLD.numero, OLD.correlativo, OLD.rango_cai_id,
                    OLD.cai, OLD.fecha_limite_emision, OLD.cuenta_id, OLD.cliente_nombre,
                    OLD.cliente_documento, OLD.cliente_documento_tipo, OLD.paciente_nombre,
                    OLD.paciente_documento, OLD.paciente_documento_tipo, OLD.paciente_poliza{$viejo},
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
            \$\$ LANGUAGE plpgsql;
            SQL;
    }
};
