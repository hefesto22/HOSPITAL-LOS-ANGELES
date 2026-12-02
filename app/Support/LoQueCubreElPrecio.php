<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\ValueObjects\Decimal;

/**
 * Cómo se explica, en pantalla, cuánto del descuento de ley va dentro del
 * precio de farmacia (2-dic-2026).
 *
 * Es el mismo número en el alta, en «Cambiar el precio» y en la ficha
 * del producto, así que la frase vive en un solo lugar: si la ficha
 * dijera una cosa y el alta otra, la cajera no sabría a cuál creerle.
 *
 *   · vacío → todo el de ley: el precio sube y la cuarta edad paga lo
 *     escrito (lo de siempre hasta el 2-dic-2026);
 *   · 0 %   → lo escrito es el precio de todos y el descuento es real;
 *   · 20 %  → el precio sube para cubrir esa parte; el resto es real.
 */
final class LoQueCubreElPrecio
{
    /**
     * Una oración, para debajo de una tabla de precios.
     */
    public static function explicacion(?Decimal $cubre): string
    {
        if (! $cubre instanceof Decimal) {
            return 'El precio sube para cubrir todo el descuento de ley: la cuarta edad paga lo escrito.';
        }

        if ($cubre->esCero()) {
            return 'Lo escrito es el precio para todos: la tercera y la cuarta edad reciben su descuento de ley encima.';
        }

        return 'El precio sube para cubrir '.$cubre->comoPorcentaje().' del descuento de ley; '
            .'el resto es descuento real para la tercera y la cuarta edad.';
    }

    /**
     * Cómo se lee en la tabla de «Márgenes y recargos».
     */
    public static function rotulo(?Decimal $cubre): string
    {
        if (! $cubre instanceof Decimal) {
            return 'Todo el de ley';
        }

        return $cubre->esCero() ? '0 % · descuento real' : $cubre->comoPorcentaje();
    }
}
