<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Se retira el cobro por flujo × horas de `2026_12_02_120000`.
 *
 * ─────────────────────────────────────────────────────────────────────
 * EL HOSPITAL NO COBRA POR LITRO: COBRA LA HORA DE CADA FLUJO
 * ─────────────────────────────────────────────────────────────────────
 *
 * El mismo día, con la lista del sistema viejo a la vista, se vio que el
 * oxígeno no se cobra por litro sino por hora, con una tarifa por flujo
 * que no es proporcional: a 1 litro la hora vale L 30 y a 10 litros
 * L 220, no L 300. Mauricio (2-dic-2026): cada flujo es un servicio que
 * se cobra por hora y «se resta del mismo tanque»; el tanque entra como
 * 10 TANQUE = 59,000 L. Eso lo hace «Qué gasta» (`consumos_de_servicio`),
 * no el cargo: `cargos.flujo` y `cargos.horas` no los escribe nadie.
 *
 * Una migración aplicada no se edita (§12): se corrige con esta. En una
 * base nueva corren las dos y el resultado es el de antes de la 120000.
 *
 * El orden importa: primero la función del trigger vuelve a la tupla sin
 * las dos columnas —si no, el próximo UPDATE de un cargo buscaría
 * `NEW.flujo` en una fila que ya no la tiene— y recién después se quitan.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(self::funcionConLasColumnas(
            'NEW.item_presentacion_id, NEW.cantidad_presentacion)',
            'OLD.item_presentacion_id, OLD.cantidad_presentacion)',
        ));

        DB::statement('ALTER TABLE cargos DROP CONSTRAINT IF EXISTS cargos_horas_no_cero');
        DB::statement('ALTER TABLE cargos DROP CONSTRAINT IF EXISTS cargos_flujo_positivo');
        DB::statement('ALTER TABLE cargos DROP CONSTRAINT IF EXISTS cargos_flujo_completo');
        DB::statement('ALTER TABLE cargos DROP COLUMN IF EXISTS horas');
        DB::statement('ALTER TABLE cargos DROP COLUMN IF EXISTS flujo');
    }

    /**
     * Repone lo que dejó la 120000, para que su propio `down()` encuentre
     * las columnas al deshacer las dos en cadena.
     */
    public function down(): void
    {
        Schema::table('cargos', function (Blueprint $tabla): void {
            $tabla->decimal('flujo', 14, 4)->nullable();
            $tabla->decimal('horas', 14, 4)->nullable();
        });

        DB::statement('ALTER TABLE cargos ADD CONSTRAINT cargos_flujo_completo CHECK ((flujo IS NULL) = (horas IS NULL))');
        DB::statement('ALTER TABLE cargos ADD CONSTRAINT cargos_flujo_positivo CHECK (flujo IS NULL OR flujo > 0)');
        DB::statement('ALTER TABLE cargos ADD CONSTRAINT cargos_horas_no_cero CHECK (horas IS NULL OR horas <> 0)');

        DB::statement(self::funcionConLasColumnas(
            'NEW.item_presentacion_id, NEW.cantidad_presentacion, NEW.flujo, NEW.horas)',
            'OLD.item_presentacion_id, OLD.cantidad_presentacion, OLD.flujo, OLD.horas)',
        ));
    }

    /**
     * El cuerpo vigente de `sihla_cargo_solo_transiciona()` —el de
     * `2026_08_31_120200`, con la vuelta `facturado → pendiente`— con el
     * final de la tupla inmutable que se le pase.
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
