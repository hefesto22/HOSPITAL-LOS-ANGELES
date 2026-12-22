<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Enums\RegimenIsv;
use App\Models\FacturaEdicion;

/**
 * Qué cambió en una corrección, para leerlo: «Total: L 500.00 → L 450.00».
 *
 * Se arma al mirar, de las dos fotos que guarda `factura_ediciones`. No se
 * guarda la lista: las fotos son la verdad y esto es una forma de verlas.
 */
final class CambiosDeLaFactura
{
    private const CABECERA = [
        'cliente_nombre'               => 'Cliente',
        'cliente_documento_tipo'       => 'Tipo de documento',
        'cliente_documento'            => 'Documento',
        'cliente_direccion'            => 'Dirección',
        'cliente_telefono'             => 'Teléfono',
        'cliente_orden_exenta'         => 'Orden de compra exenta',
        'cliente_constancia_exonerado' => 'Constancia de exonerado',
        'cliente_registro_sag'         => 'Registro SAG',
        'nota'                         => 'Nota',
        'comentarios'                  => 'Comentarios',
        'bruto'                        => 'Subtotal antes de descuentos',
        'descuento_legal'              => 'Descuento de ley',
        'descuento_comercial'          => 'Descuento del hospital',
        'exonerado'                    => 'Importe exonerado',
        'exento'                       => 'Importe exento',
        'gravado_15'                   => 'Gravado 15 %',
        'gravado_18'                   => 'Gravado 18 %',
        'isv_15'                       => 'ISV 15 %',
        'isv_18'                       => 'ISV 18 %',
        'total'                        => 'Total',
        'a_cargo_del_seguro'           => 'A cargo del seguro',
    ];

    private const MONTOS = [
        'bruto', 'descuento_legal', 'descuento_comercial', 'exonerado', 'exento', 'gravado_15', 'gravado_18',
        'isv_15', 'isv_18', 'total', 'a_cargo_del_seguro',
    ];

    private const DEL_RENGLON = [
        'cantidad'            => 'cantidad',
        'precio_unitario'     => 'precio',
        'descuento_comercial' => 'descuento',
        'regimen_isv'         => 'impuesto',
        'total'               => 'total',
    ];

    /**
     * @return list<array{que: string, antes: string, ahora: string}>
     */
    public static function de(FacturaEdicion $edicion): array
    {
        $cambios = [];

        foreach (self::CABECERA as $columna => $rotulo) {
            $antes = $edicion->antes['cabecera'][$columna] ?? null;
            $ahora = $edicion->despues['cabecera'][$columna] ?? null;

            if ($antes !== $ahora) {
                $cambios[] = [
                    'que'   => $rotulo,
                    'antes' => self::valor($columna, $antes),
                    'ahora' => self::valor($columna, $ahora),
                ];
            }
        }

        return [...self::renglones($edicion), ...$cambios];
    }

    /**
     * @return list<array{que: string, antes: string, ahora: string}>
     */
    private static function renglones(FacturaEdicion $edicion): array
    {
        $eran = [];

        foreach ($edicion->antes['lineas'] as $linea) {
            if ($linea['encabezado'] !== true) {
                $eran[(int) $linea['cargo_id']] ??= $linea;
            }
        }

        $cambios = [];
        $siguen = [];

        foreach ($edicion->despues['lineas'] as $linea) {
            $de = (int) ($linea['reemplaza_a'] ?? $linea['cargo_id']);
            $antes = $eran[$de] ?? null;
            $siguen[$de] = true;

            if ($linea['encabezado'] === true) {
                continue;
            }

            if ($antes === null) {
                $cambios[] = [
                    'que'   => 'Se agregó: '.$linea['descripcion'],
                    'antes' => '—',
                    'ahora' => self::resumen($linea),
                ];

                continue;
            }

            if (! isset($linea['reemplaza_a'])) {
                continue;
            }

            foreach (self::DEL_RENGLON as $columna => $rotulo) {
                if ($antes[$columna] !== $linea[$columna]) {
                    $cambios[] = [
                        'que'   => $linea['descripcion'].' · '.$rotulo,
                        'antes' => self::valor($columna, $antes[$columna]),
                        'ahora' => self::valor($columna, $linea[$columna]),
                    ];
                }
            }
        }

        foreach ($eran as $cargo => $linea) {
            if (! isset($siguen[$cargo])) {
                $cambios[] = [
                    'que'   => 'Se quitó: '.$linea['descripcion'],
                    'antes' => self::resumen($linea),
                    'ahora' => '—',
                ];
            }
        }

        return $cambios;
    }

    /**
     * @param array<string, string|int|bool|null> $linea
     */
    private static function resumen(array $linea): string
    {
        return self::valor('cantidad', $linea['cantidad']).' × '.self::valor('precio_unitario', $linea['precio_unitario'])
            .' = '.self::valor('total', $linea['total']);
    }

    private static function valor(string $columna, string|int|bool|null $valor): string
    {
        if ($valor === null || $valor === '') {
            return '—';
        }

        if (in_array($columna, [...self::MONTOS, 'precio_unitario'], true) && is_numeric($valor)) {
            return 'L '.number_format((float) $valor, 2);
        }

        if ($columna === 'cantidad' && is_string($valor) && str_contains($valor, '.')) {
            return rtrim(rtrim($valor, '0'), '.');
        }

        if ($columna === 'regimen_isv' && is_string($valor)) {
            return RegimenIsv::tryFrom($valor)?->etiqueta() ?? $valor;
        }

        return $columna === 'cliente_documento_tipo' ? mb_strtoupper((string) $valor) : (string) $valor;
    }
}
