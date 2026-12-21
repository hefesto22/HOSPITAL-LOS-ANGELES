<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El inventario inicial como tipo y motivo de ajuste (21-dic-2026).
 *
 * Lo que había en el estante el día que un producto empezó a llevar
 * existencia —pasó de stock infinito a real, o nunca le entró nada a ese
 * almacén— entra como su propio documento, y no como una recepción: no
 * se le compró a nadie, y los reportes de compras no lo tienen que ver.
 * Tampoco como «sobrante de conteo»: no se contó contra nada.
 *
 * Las listas van escritas enteras, no leídas del enum: una migración es
 * una foto del momento, y el enum va a seguir creciendo.
 */
return new class extends Migration
{
    private const TIPOS_ANTES = ['diferencia_de_conteo', 'merma', 'vencimiento', 'correccion', 'consumo_del_turno'];

    private const MOTIVOS_ANTES = [
        'sobrante_de_conteo', 'faltante_de_conteo', 'derrame', 'rotura', 'dosis_parcial',
        'error_de_preparacion', 'contaminacion', 'cadena_de_frio_rota', 'vencido', 'error_de_registro',
        'uso_en_el_laboratorio', 'entregado_a_hospitalizacion', 'prueba_repetida', 'kit_danado',
        'control_de_calidad',
    ];

    public function up(): void
    {
        $this->reglas(
            [...self::TIPOS_ANTES, 'inventario_inicial'],
            [...self::MOTIVOS_ANTES, 'inventario_inicial'],
        );
    }

    public function down(): void
    {
        $this->reglas(self::TIPOS_ANTES, self::MOTIVOS_ANTES);
    }

    /**
     * @param list<string> $tipos
     * @param list<string> $motivos
     */
    private function reglas(array $tipos, array $motivos): void
    {
        DB::statement('ALTER TABLE ajustes DROP CONSTRAINT IF EXISTS ajustes_tipo_valido');
        DB::statement(
            'ALTER TABLE ajustes ADD CONSTRAINT ajustes_tipo_valido CHECK (tipo IN ('.self::lista($tipos).'))'
        );

        DB::statement('ALTER TABLE ajuste_lineas DROP CONSTRAINT IF EXISTS ajuste_lineas_motivo_valido');
        DB::statement(
            'ALTER TABLE ajuste_lineas ADD CONSTRAINT ajuste_lineas_motivo_valido CHECK (motivo IN ('.self::lista($motivos).'))'
        );
    }

    /**
     * @param list<string> $valores
     */
    private static function lista(array $valores): string
    {
        return implode(', ', array_map(static fn (string $valor): string => "'".$valor."'", $valores));
    }
};
