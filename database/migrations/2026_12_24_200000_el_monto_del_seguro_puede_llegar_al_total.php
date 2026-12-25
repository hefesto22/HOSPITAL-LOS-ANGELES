<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que pone el seguro se escribe, y vale hasta el total (Mauricio,
 * 24-dic-2026: «todo eso se maneja desde Hospital Militar pone y el resto
 * le toca pagar al paciente como copago»).
 *
 * El monto autorizado se recorta a los renglones que el seguro cubre
 * (6-dic-2026). Al editar la factura, si se escribe más que eso, el número
 * manda: esta marca lo dice, y los renglones siguen diciendo la verdad
 * —«no lo cubre el seguro»— sin tener que cambiarlos uno por uno.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cuentas', function (Blueprint $tabla): void {
            $tabla->boolean('autorizado_hasta_el_total')->default(false)->after('monto_autorizado');
        });

        DB::statement(
            'ALTER TABLE cuentas
             ADD CONSTRAINT cuentas_hasta_el_total_lleva_monto
             CHECK (NOT autorizado_hasta_el_total OR monto_autorizado IS NOT NULL)'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE cuentas DROP CONSTRAINT IF EXISTS cuentas_hasta_el_total_lleva_monto');

        Schema::table('cuentas', function (Blueprint $tabla): void {
            $tabla->dropColumn('autorizado_hasta_el_total');
        });
    }
};
