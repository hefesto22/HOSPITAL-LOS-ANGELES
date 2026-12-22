<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

/**
 * Lo que dice un borrador de factura, ya traducido (ADR-0010).
 *
 * `renglones` son los cargos que SIGUEN: el que falta, se quita. Los de
 * una cirugía presupuestada no van acá: no se tocan.
 */
final readonly class CorreccionDeFactura
{
    /**
     * @param list<LineaCorregida> $renglones
     * @param list<LineaCorregida> $nuevos
     * @param list<int> $cargosVistos los cargos que había al guardar el borrador
     * @param Monto|null $cubreElSeguro lo que el seguro autorizó, si cambió
     * @param array<string, DescuentoDelBorrador> $descuentos farmacia, servicios y honorarios; sin la llave, queda el de la cuenta
     */
    public function __construct(
        public ClienteDeFactura $cliente,
        public array $renglones,
        public array $nuevos,
        public array $cargosVistos,
        public ?string $nota = null,
        public ?Monto $cubreElSeguro = null,
        public array $descuentos = [],
    ) {}
}
