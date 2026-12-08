<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El cierre del POS en cada turno (Mauricio, 8-dic-2026).
 *
 * «Al cerrar caja, que marque con cuánto cierra el POS, en cada turno.»
 * La cajera saca el cierre del lote del POS del banco y escribe su TOTAL;
 * el sistema lo compara con lo que se cobró con tarjeta en el turno.
 *
 *   tarjeta_esperada   lo cobrado con tarjeta en el turno, congelado al
 *                      cerrar (como `efectivo_esperado`: un recibo
 *                      anulado mañana no cambia el cierre de anoche)
 *   tarjeta_pos        el total del papel del POS
 *   tarjeta_diferencia = tarjeta_pos − tarjeta_esperada
 *
 * Los tres van juntos o ninguno. Los turnos que se cerraron antes de hoy
 * no tienen POS y quedan así: que el turno cerrado lo traiga lo exige
 * `AbridorDeTurnoDeCaja::cerrar()`, no un CHECK, porque corregir el fondo
 * de un turno viejo vuelve a escribir la fila y no puede inventarle un
 * cierre de POS que nadie hizo.
 *
 * Columnas nuevas nulas en una tabla de decenas de filas: no bloquea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('turnos_de_caja', function (Blueprint $tabla): void {
            $tabla->decimal('tarjeta_esperada', 14, 2)->nullable();
            $tabla->decimal('tarjeta_pos', 14, 2)->nullable();
            $tabla->decimal('tarjeta_diferencia', 14, 2)->nullable();
        });

        DB::statement(
            'ALTER TABLE turnos_de_caja ADD CONSTRAINT turnos_de_caja_pos_completo
             CHECK (
                 (tarjeta_esperada IS NULL AND tarjeta_pos IS NULL AND tarjeta_diferencia IS NULL)
                 OR (tarjeta_esperada IS NOT NULL AND tarjeta_pos IS NOT NULL AND tarjeta_diferencia IS NOT NULL)
             )'
        );

        DB::statement(
            'ALTER TABLE turnos_de_caja ADD CONSTRAINT turnos_de_caja_pos_cuadra
             CHECK (tarjeta_diferencia IS NULL OR tarjeta_diferencia = tarjeta_pos - tarjeta_esperada)'
        );

        DB::statement(
            'ALTER TABLE turnos_de_caja ADD CONSTRAINT turnos_de_caja_pos_no_negativo
             CHECK ((tarjeta_pos IS NULL OR tarjeta_pos >= 0)
                AND (tarjeta_esperada IS NULL OR tarjeta_esperada >= 0))'
        );

        /*
         * El POS se cierra con el turno: uno abierto no tiene cierre de POS.
         */
        DB::statement(
            "ALTER TABLE turnos_de_caja ADD CONSTRAINT turnos_de_caja_pos_solo_cerrado
             CHECK (estado = 'cerrado' OR tarjeta_pos IS NULL)"
        );
    }

    public function down(): void
    {
        foreach (['turnos_de_caja_pos_solo_cerrado', 'turnos_de_caja_pos_no_negativo', 'turnos_de_caja_pos_cuadra', 'turnos_de_caja_pos_completo'] as $restriccion) {
            DB::statement("ALTER TABLE turnos_de_caja DROP CONSTRAINT IF EXISTS {$restriccion}");
        }

        Schema::table('turnos_de_caja', function (Blueprint $tabla): void {
            $tabla->dropColumn(['tarjeta_esperada', 'tarjeta_pos', 'tarjeta_diferencia']);
        });
    }
};
