<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El inventario que maneja laboratorio (Mauricio, 21-dic-2026).
 *
 * «Habrá productos como tubos y otros que se manejará el stock desde
 * laboratorio.» No son solo los kits: la categoría no alcanza para decir
 * de quién es el inventario de un producto. Es una marca de la ficha.
 *
 * Al laboratorista le sale solo lo marcado (`ProductosDelRol`). Los kits
 * que ya existen nacen marcados.
 *
 * Columna con default constante: PostgreSQL no reescribe la tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('items', function (Blueprint $tabla): void {
            $tabla->boolean('lo_maneja_laboratorio')->default(false);
        });

        DB::table('items')
            ->whereIn('categoria_id', DB::table('categorias_item')->select('id')->where('codigo', 'REA'))
            ->update(['lo_maneja_laboratorio' => true]);
    }

    public function down(): void
    {
        Schema::table('items', function (Blueprint $tabla): void {
            $tabla->dropColumn('lo_maneja_laboratorio');
        });
    }
};
