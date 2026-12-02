<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 CUÁNTO DEL DESCUENTO DE LEY VA DENTRO DEL PRECIO (2-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * La doctora: «que se trabaje con descuento real para la tercera y cuarta
 * edad». Mauricio: «que se pueda configurar: si es 0, son precios y
 * descuentos reales; si es otro número, ahí empiezan a cambiar los
 * precios».
 *
 * Hasta hoy la lista era SIEMPRE el precio escrito ÷ (1 − el descuento de
 * ley más alto): con el 40 % de la cuarta edad, L 8 → L 13.50 para todos,
 * y la cuarta edad pagaba los L 8. Ahora ese divisor es configuración, por
 * tipo y con vigencia, junto al margen y los recargos:
 *
 *   · nulo → todo el descuento de ley, y sigue a la ley si cambia. Es lo
 *     que había, y es lo que reciben las filas que ya existen: la
 *     migración no cambia ningún precio.
 *   · 0.0000 → nada: el precio escrito es el de todos y el descuento de
 *     ley es real. L 8 → L 8, la cuarta edad paga L 4.80.
 *   · 0.2000 → L 8 ÷ 0.80 = L 10, la cuarta edad paga L 6.
 *
 * Fracción, igual que el margen y los recargos. Menor que 1: con 1 el
 * divisor sería cero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('margenes_objetivo', function (Blueprint $tabla): void {
            $tabla->decimal('cubre_descuento', 5, 4)->nullable();
        });

        DB::statement(
            'ALTER TABLE margenes_objetivo
             ADD CONSTRAINT margenes_objetivo_cubre_descuento_en_rango
             CHECK (cubre_descuento IS NULL OR (cubre_descuento >= 0 AND cubre_descuento < 1))'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE margenes_objetivo DROP CONSTRAINT IF EXISTS margenes_objetivo_cubre_descuento_en_rango');

        Schema::table('margenes_objetivo', function (Blueprint $tabla): void {
            $tabla->dropColumn('cubre_descuento');
        });
    }
};
