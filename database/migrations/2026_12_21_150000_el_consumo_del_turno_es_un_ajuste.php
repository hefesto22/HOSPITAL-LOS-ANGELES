<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El consumo del turno del laboratorio (Mauricio, 21-dic-2026).
 *
 * «Al finalizar el turno marcará cuántos de cada uno usó y los bajará del
 * stock»: tubos, la prueba repetida, el kit dañado, los controles, lo
 * entregado a hospitalización. Es un ajuste más —documento, kardex y
 * costo, o nada— con su tipo y sus motivos. Los CHECK se rehacen con las
 * listas escritas acá: una migración no lee el enum, que va a seguir
 * cambiando.
 *
 * Solo cambia la regla, no las filas: es instantáneo.
 */
return new class extends Migration
{
    private const TIPOS_ANTES = ['diferencia_de_conteo', 'merma', 'vencimiento', 'correccion'];

    private const MOTIVOS_ANTES = [
        'sobrante_de_conteo', 'faltante_de_conteo', 'derrame', 'rotura', 'dosis_parcial',
        'error_de_preparacion', 'contaminacion', 'cadena_de_frio_rota', 'vencido', 'error_de_registro',
    ];

    private const MOTIVOS_NUEVOS = [
        'uso_en_el_laboratorio', 'entregado_a_hospitalizacion', 'prueba_repetida', 'kit_danado',
        'control_de_calidad',
    ];

    public function up(): void
    {
        $this->reglas(
            [...self::TIPOS_ANTES, 'consumo_del_turno'],
            [...self::MOTIVOS_ANTES, ...self::MOTIVOS_NUEVOS],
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
