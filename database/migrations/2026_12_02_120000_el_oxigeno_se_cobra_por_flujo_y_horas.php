<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El cargo recuerda el flujo y las horas de lo que se cobra por litro.
 *
 * ─────────────────────────────────────────────────────────────────────
 * «24» NO DICE NADA; «1 L/h × 24 h» SÍ
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio, 2-dic-2026: el oxígeno se cobra según los litros que usa
 * cada paciente, en litros por HORA —«a uno se le ingresa 1 litro por
 * hora y a otro 10 litros por hora»—. Lo que enfermería sabe es el flujo
 * del dial y cuánto tiempo estuvo puesto; la cantidad la saca el sistema.
 *
 * `cantidad` sigue siendo lo que se cobra y lo que suma el reporte de
 * consumo (flujo × horas, en litros). Estas dos columnas son el porqué
 * de ese número, para que la cuenta y la factura se lean «1 L/h × 24 h»
 * y el paciente reconozca lo que se le cobró.
 *
 * Nulas en todo lo que no se cobra por flujo, que es casi todo.
 *
 * ─────────────────────────────────────────────────────────────────────
 * LA REVERSA NIEGA LAS HORAS, NO EL FLUJO
 * ─────────────────────────────────────────────────────────────────────
 *
 * Igual que `cantidad_presentacion` (2026_08_31_120100): la reversa nace
 * en negativo para que el par sume cero. El flujo es una tasa y sigue
 * positivo; lo que se devuelve son las horas. Por eso `horas` solo tiene
 * prohibido el cero, y `flujo` tiene que ser mayor que cero.
 *
 * ⚠️ Entran a la tupla del trigger `cargos_append_only`: cómo se midió
 * es parte del snapshot y no se edita después, igual que el envase. La
 * función se reescribe ENTERA partiendo del cuerpo vigente —el de
 * `2026_08_31_120200`, con la vuelta `facturado → pendiente`—, no del
 * original: esa lección ya costó siete pruebas rojas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cargos', function (Blueprint $tabla): void {
            /*
             * Cuatro decimales como el resto de las cantidades: hora y
             * media es 1.5, y medio litro por hora es un flujo real.
             */
            $tabla->decimal('flujo', 14, 4)->nullable()->after('cantidad_presentacion');
            $tabla->decimal('horas', 14, 4)->nullable()->after('flujo');
        });

        /*
         * Los dos o ninguno: un flujo sin horas no dice cuánto, y unas
         * horas sin flujo no dicen de qué.
         */
        DB::statement(
            'ALTER TABLE cargos
             ADD CONSTRAINT cargos_flujo_completo
             CHECK ((flujo IS NULL) = (horas IS NULL))'
        );

        DB::statement(
            'ALTER TABLE cargos
             ADD CONSTRAINT cargos_flujo_positivo
             CHECK (flujo IS NULL OR flujo > 0)'
        );

        DB::statement(
            'ALTER TABLE cargos
             ADD CONSTRAINT cargos_horas_no_cero
             CHECK (horas IS NULL OR horas <> 0)'
        );

        DB::statement(self::funcionConLasColumnas(
            'NEW.item_presentacion_id, NEW.cantidad_presentacion, NEW.flujo, NEW.horas)',
            'OLD.item_presentacion_id, OLD.cantidad_presentacion, OLD.flujo, OLD.horas)',
        ));
    }

    public function down(): void
    {
        DB::statement(self::funcionConLasColumnas(
            'NEW.item_presentacion_id, NEW.cantidad_presentacion)',
            'OLD.item_presentacion_id, OLD.cantidad_presentacion)',
        ));

        DB::statement('ALTER TABLE cargos DROP CONSTRAINT IF EXISTS cargos_horas_no_cero');
        DB::statement('ALTER TABLE cargos DROP CONSTRAINT IF EXISTS cargos_flujo_positivo');
        DB::statement('ALTER TABLE cargos DROP CONSTRAINT IF EXISTS cargos_flujo_completo');

        Schema::table('cargos', function (Blueprint $tabla): void {
            $tabla->dropColumn(['horas', 'flujo']);
        });
    }

    /**
     * El cuerpo vigente de `sihla_cargo_solo_transiciona()` con el final
     * de la tupla inmutable que se le pase. Lo demás —el DELETE, las
     * transiciones con `facturado → pendiente`— es el de
     * `2026_08_31_120200`, copiado tal cual.
     */
    private static function funcionConLasColumnas(string $finalNuevo, string $finalViejo): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION sihla_cargo_solo_transiciona() RETURNS trigger AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'Un cargo no se borra. Se corrige asentando un cargo de reversa que deja rastro (SIHLA §9.0.3).'
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF ROW(NEW.*) IS NOT DISTINCT FROM ROW(OLD.*) THEN
                    RETURN NEW;
                END IF;

                IF (NEW.id, NEW.fecha_operacion, NEW.cuenta_id, NEW.encuentro_id, NEW.item_id,
                    NEW.cantidad, NEW.precio_unitario, NEW.bruto, NEW.subtotal, NEW.total,
                    NEW.isv, NEW.base_exenta, NEW.base_gravada, NEW.descuento_legal,
                    NEW.descuento_comercial, NEW.porcion_paciente, NEW.porcion_aseguradora,
                    NEW.costo_unitario, NEW.costo_total, NEW.movimiento_id, NEW.tarifario_id,
                    NEW.convenio_id, NEW.regimen_isv, NEW.clave_idempotencia, NEW.created_by,
            {$finalNuevo}
                   IS DISTINCT FROM
                   (OLD.id, OLD.fecha_operacion, OLD.cuenta_id, OLD.encuentro_id, OLD.item_id,
                    OLD.cantidad, OLD.precio_unitario, OLD.bruto, OLD.subtotal, OLD.total,
                    OLD.isv, OLD.base_exenta, OLD.base_gravada, OLD.descuento_legal,
                    OLD.descuento_comercial, OLD.porcion_paciente, OLD.porcion_aseguradora,
                    OLD.costo_unitario, OLD.costo_total, OLD.movimiento_id, OLD.tarifario_id,
                    OLD.convenio_id, OLD.regimen_isv, OLD.clave_idempotencia, OLD.created_by,
            {$finalViejo}
                THEN
                    RAISE EXCEPTION 'El cargo % ya está asentado: su monto, su cantidad y su snapshot de precio no se editan. Se corrige con una reversa (SIHLA §8.5-5).', OLD.id
                        USING ERRCODE = 'restrict_violation';
                END IF;

                IF OLD.estado <> NEW.estado AND NOT (
                       (OLD.estado = 'pendiente'  AND NEW.estado IN ('facturado', 'anulado', 'trasladado'))
                    OR (OLD.estado = 'facturado'  AND NEW.estado IN ('anulado', 'pendiente'))
                    OR (OLD.estado = 'trasladado' AND NEW.estado IN ('facturado', 'anulado'))
                ) THEN
                    RAISE EXCEPTION 'Transición no permitida en el cargo %: de % a %.', OLD.id, OLD.estado, NEW.estado
                        USING ERRCODE = 'restrict_violation';
                END IF;

                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql
            SQL;
    }
};
