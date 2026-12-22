<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Domain\Enums\RegimenIsv;
use App\Domain\Exceptions\CargoException;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\ItemPresentacion;

/**
 * Un renglón de la factura como tiene que quedar (ADR-0010).
 *
 * Con `cargoId` es uno que ya estaba; con `item`, uno que se agrega. La
 * cantidad y el precio van como se leen en el papel: dos cajas a L 200,
 * no doscientas tabletas a L 2.
 */
final readonly class LineaCorregida
{
    private function __construct(
        public ?int $cargoId,
        public ?Item $item,
        public Decimal $cantidad,
        public ?Decimal $precio,
        public Decimal $descuento,
        public ?RegimenIsv $regimen,
        public ?ItemPresentacion $presentacion = null,
        public ?Almacen $almacen = null,
        public ?int $medicoId = null,
    ) {
        $deQue = $item instanceof Item ? $item->nombre : 'el renglón';

        if (! Decimal::de($cantidad->redondeado(4))->mayorQue('0')) {
            throw CargoException::cantidadInvalida($deQue);
        }
    }

    public static function delCargo(
        int $cargoId,
        Decimal $cantidad,
        Decimal $precio,
        Decimal $descuento,
        RegimenIsv $regimen,
    ): self {
        return new self($cargoId, null, $cantidad, $precio, $descuento, $regimen);
    }

    /**
     * Sin precio, sale del tarifario del pagador; sin régimen, el del ítem.
     */
    public static function nueva(
        Item $item,
        Decimal $cantidad,
        ?Decimal $precio = null,
        ?Decimal $descuento = null,
        ?RegimenIsv $regimen = null,
        ?ItemPresentacion $presentacion = null,
        ?Almacen $almacen = null,
        ?int $medicoId = null,
    ): self {
        return new self(
            null,
            $item,
            $cantidad,
            $precio,
            $descuento ?? Decimal::cero(),
            $regimen,
            $presentacion,
            $almacen,
            $medicoId,
        );
    }
}
