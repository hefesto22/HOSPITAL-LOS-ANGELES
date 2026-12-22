<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Exceptions\FacturaException;
use Carbon\CarbonImmutable;

/**
 * Hasta cuándo se puede trabajar con borradores de factura (ADR-0010).
 *
 * Es una función temporal: Mauricio la pidió hasta el 31 de diciembre de
 * 2026, inclusive. El último instante que vale es el final de ese día en
 * Honduras; un segundo después no hay botón, ni pantalla, ni servicio.
 *
 * 🔴 Una sola regla para la interfaz y el servidor. La preguntan las
 * policies y la exige `EmisorDeBorrador` en cada operación, así que una
 * pestaña abierta desde antes de medianoche tampoco guarda ni emite.
 */
final class PlazoDeBorradores
{
    public static function hasta(): CarbonImmutable
    {
        $dia = config('sihla.facturacion.borradores_hasta');

        return CarbonImmutable::parse(is_string($dia) ? $dia : '2026-12-31', 'America/Tegucigalpa')->endOfDay();
    }

    public static function abierto(): bool
    {
        return now()->lessThanOrEqualTo(self::hasta());
    }

    /**
     * @throws FacturaException
     */
    public static function exigir(): void
    {
        if (! self::abierto()) {
            throw FacturaException::terminoElPlazoDeLosBorradores(self::hasta()->format('d/m/Y'));
        }
    }
}
