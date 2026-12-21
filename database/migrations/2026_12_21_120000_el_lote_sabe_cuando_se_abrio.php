<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La fecha de apertura del lote (Mauricio, 21-dic-2026).
 *
 * Los kits del laboratorio pasan a stock real, y un kit abierto no es lo
 * mismo que uno cerrado: el reactivo dura menos desde que se abre, y
 * mientras hay uno abierto las pruebas salen de ese y no del que está
 * sellado en el estante.
 *
 * Nula es «sin abrir». Se anota al recibir —el kit que ya estaba abierto
 * cuando se carga el inventario—, desde Existencias, o sola con el primer
 * examen que saca una prueba de ese lote.
 *
 * Columna nueva nula: no reescribe la tabla ni la bloquea.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lotes', function (Blueprint $tabla): void {
            $tabla->date('fecha_apertura')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lotes', function (Blueprint $tabla): void {
            $tabla->dropColumn('fecha_apertura');
        });
    }
};
