<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Models\Abono;

/**
 * Cómo quedó —o cómo quedaría— la factura corregida.
 *
 * `saldoDelPaciente`: positivo es lo que falta cobrarle; negativo, lo que
 * hay que devolverle.
 */
final readonly class ResultadoDeCorreccion
{
    public function __construct(
        public Decimal $totalAntes,
        public Decimal $totalAhora,
        public Decimal $aCargoDelSeguro,
        public Decimal $saldoDelPaciente,
        public ?Abono $recibo = null,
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
