<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un honorario de «un médico o varios» (Mauricio, 5-dic-2026).
 *
 * «Que pueda ser sin seleccionar médico en honorario de médico general, ya
 * que a veces son varios médicos los que atienden.» `items.cobra_el_honorario`
 * suma un tercer valor, `medico_o_varios`: al cargarlo, el médico se elige
 * si atendió uno y se deja vacío si fueron varios. Ver
 * `QuienCobraElHonorario::MedicoOVarios`.
 *
 * El CHECK se rehace con el valor nuevo y la misma regla de antes: solo un
 * honorario puede ser de algo distinto de «médico». Ningún ítem cambia
 * solo: cuál es de «un médico o varios» se marca en su ficha.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE items DROP CONSTRAINT IF EXISTS items_cobra_el_honorario_check');

        DB::statement(<<<'SQL'
            ALTER TABLE items
            ADD CONSTRAINT items_cobra_el_honorario_check
            CHECK (
                cobra_el_honorario IN ('medico', 'personal', 'medico_o_varios')
                AND (tipo = 'honorario' OR cobra_el_honorario = 'medico')
            )
        SQL);
    }

    public function down(): void
    {
        DB::statement("UPDATE items SET cobra_el_honorario = 'medico' WHERE cobra_el_honorario = 'medico_o_varios'");
        DB::statement('ALTER TABLE items DROP CONSTRAINT IF EXISTS items_cobra_el_honorario_check');

        DB::statement(<<<'SQL'
            ALTER TABLE items
            ADD CONSTRAINT items_cobra_el_honorario_check
            CHECK (
                cobra_el_honorario IN ('medico', 'personal')
                AND (tipo = 'honorario' OR cobra_el_honorario = 'medico')
            )
        SQL);
    }
};
