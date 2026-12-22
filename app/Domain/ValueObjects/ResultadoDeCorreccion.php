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
    public function __construct(
        public Decimal $total,
        public Decimal $aCargoDelSeguro,
        public Decimal $saldoDelPaciente,
        public ?Abono $recibo = null,
        public ?Factura $factura = null,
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
