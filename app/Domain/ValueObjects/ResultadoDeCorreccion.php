<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Models\Abono;
use App\Models\Factura;

/**
 * Cómo saldría —o cómo salió— la factura de un borrador.
 *
 * `saldoDelPaciente`: positivo es lo que falta cobrarle; negativo, lo que
 * hay que devolverle.
 */
final readonly class ResultadoDeCorreccion
{
    /**
     * @param array<string, Decimal> $sumas las de `EmisorDeFactura::sumar()`
     * @param array<string, RenglonDeCuenta> $renglones cómo queda cada uno: «c12» el del cargo 12, «n0» el primero agregado
     * @param array<string, string|null> $descuentos lo que quedó aplicado en cada uno, para decirlo: «10 %», «L 500.00»
     * @param array<string, string> $maximos hasta cuánto se puede rebajar en lempiras
     * @param string|null $falta lo que falta para poder emitir, aunque los números ya estén
     */
    public function __construct(
        public Decimal $total,
        public Decimal $aCargoDelSeguro,
        public Decimal $saldoDelPaciente,
        public ?Abono $recibo = null,
        public ?Factura $factura = null,
        public array $sumas = [],
        public array $renglones = [],
        public ?string $falta = null,
        public array $descuentos = [],
        public array $maximos = [],
    ) {}

    public function faltaCobrar(): bool
    {
        return $this->saldoDelPaciente->mayorQue('0');
    }

    public function hayQueDevolver(): ?Decimal
    {
        return $this->saldoDelPaciente->esNegativo()
            ? Decimal::cero()->restar($this->saldoDelPaciente)
            : null;
    }
}
