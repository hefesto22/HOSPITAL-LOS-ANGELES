<?php

declare(strict_types=1);

namespace App\Domain\Enums;

/**
 * Qué número del seguro identifica al paciente (Mauricio, 3-dic-2026).
 *
 * Las aseguradoras dan una póliza. El carné del Hospital Militar no trae
 * póliza: trae un «No. Serie» (FAHO-5551-A) del beneficiario. Es el mismo
 * dato —con qué número busca el seguro al asegurado— y va en el mismo
 * lugar; cambia cómo se llama en la cuenta y en el papel de la factura.
 */
enum NumeroDelSeguro: string
{
    case Poliza = 'poliza';
    case Serie = 'serie';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Poliza => 'Póliza',
            self::Serie  => 'No. de serie',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function opciones(): array
    {
        $opciones = [];

        foreach (self::cases() as $caso) {
            $opciones[$caso->value] = $caso->etiqueta();
        }

        return $opciones;
    }
}
