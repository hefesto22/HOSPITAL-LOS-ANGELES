<?php

declare(strict_types=1);

namespace App\Domain\Enums;

/**
 * Por qué una factura NO se corrige desde «Editar factura», y qué
 * procedimiento le toca en su lugar.
 *
 * Son razones FISCALES, no permisos: ni dirección ni el super admin las
 * saltan. Quién puede editar lo decide `FacturaPolicy::editar()`.
 */
enum BloqueoFiscal: string
{
    case EdicionApagada = 'edicion_apagada';
    case NoEsFactura = 'no_es_factura';
    case Anulada = 'anulada';
    case PeriodoDeclarado = 'periodo_declarado';
    case Entregada = 'entregada';

    public function porQue(): string
    {
        return match ($this) {
            self::EdicionApagada   => 'La edición de facturas está apagada en este sistema.',
            self::NoEsFactura      => 'Solo se corrigen facturas: una nota de crédito o de débito no se edita.',
            self::Anulada          => 'Está anulada.',
            self::PeriodoDeclarado => 'El mes de esta factura ya se declaró al SAR.',
            self::Entregada        => 'Ya se entregó: hay un papel con este número fuera del hospital.',
        };
    }

    public function queHacer(): string
    {
        return match ($this) {
            self::EdicionApagada   => 'Se anula y se emite otra. La edición la enciende quien administra el servidor (SIHLA_EDITAR_FACTURAS).',
            self::NoEsFactura      => 'Se anula y se emite otra.',
            self::Anulada          => 'Se factura otra vez desde la cuenta del paciente.',
            self::PeriodoDeclarado => 'Lo que corresponde es una nota de crédito o de débito y, si cambia lo declarado, la rectificativa. Consultalo con el contador.',
            self::Entregada        => 'Lo que corresponde es una nota de crédito o de débito. Consultalo con el contador.',
        };
    }
}
