<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La edad de quien pide la cotización (Mauricio, 21-dic-2026).
 *
 * «¿Se le aplican los descuentos a las personas de la tercera edad?» En
 * la cotización no: todos veían el precio de lista y el adulto mayor se
 * llevaba un papel con un total más alto del que iba a pagar.
 *
 * Con un paciente registrado la edad sale de su fecha de nacimiento y
 * esta columna no se usa. Para quien solo pregunta —el CONSUMIDOR FINAL
 * que no se registra— se elige acá: menos de 60, tercera o cuarta edad.
 * Nula es «no se dijo», y se lee como menos de 60.
 *
 * Columna nueva nula en una tabla chica: no bloquea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('presupuestos', function (Blueprint $tabla): void {
            $tabla->string('rango_edad', 10)->nullable();
        });

        DB::statement(
            "ALTER TABLE presupuestos ADD CONSTRAINT presupuestos_rango_edad_valido
             CHECK (rango_edad IS NULL OR rango_edad IN ('normal', 'tercera', 'cuarta'))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE presupuestos DROP CONSTRAINT IF EXISTS presupuestos_rango_edad_valido');

        Schema::table('presupuestos', function (Blueprint $tabla): void {
            $tabla->dropColumn('rango_edad');
        });
    }
};
