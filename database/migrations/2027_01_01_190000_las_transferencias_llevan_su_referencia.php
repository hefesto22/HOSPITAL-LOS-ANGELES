<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El número de referencia de cada transferencia (Mauricio, 1-ene-2027).
 *
 * «Cuando pague con transferencia que sea obligatorio que coloque el número
 * de referencia», y que el cierre de caja las liste con él. Hasta hoy se
 * guardaba solo el banco, y para encontrar un depósito en el estado de
 * cuenta había que buscarlo por monto.
 *
 * ⚠️ Las que ya están no tienen número y no hay de dónde sacarlo: el CHECK
 * que lo exige nace `NOT VALID`, así que obliga a toda fila nueva y no
 * rechaza las viejas. En el cierre salen como «Sin referencia». No se
 * valida después: fallaría por esas mismas filas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('abono_medios', function (Blueprint $tabla): void {
            $tabla->string('referencia', 40)->nullable();
        });

        DB::statement(
            "ALTER TABLE abono_medios ADD CONSTRAINT abono_medios_transferencia_con_referencia
             CHECK (forma <> 'transferencia' OR length(btrim(coalesce(referencia, ''))) >= 1) NOT VALID"
        );

        DB::statement(
            "ALTER TABLE abono_medios ADD CONSTRAINT abono_medios_referencia_solo_en_transferencia
             CHECK (forma = 'transferencia' OR referencia IS NULL)"
        );

        /* Para avisar que esa referencia ya se usó, mientras se cobra. */
        DB::statement('CREATE INDEX abono_medios_por_referencia ON abono_medios (referencia) WHERE referencia IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS abono_medios_por_referencia');
        DB::statement('ALTER TABLE abono_medios DROP CONSTRAINT IF EXISTS abono_medios_referencia_solo_en_transferencia');
        DB::statement('ALTER TABLE abono_medios DROP CONSTRAINT IF EXISTS abono_medios_transferencia_con_referencia');

        Schema::table('abono_medios', function (Blueprint $tabla): void {
            $tabla->dropColumn('referencia');
        });
    }
};
