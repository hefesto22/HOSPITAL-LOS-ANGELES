<?php

declare(strict_types=1);

namespace App\Domain\Enums;

/**
 * Lo que la administración dijo del corte de un turno (Mauricio,
 * 2-ene-2027). Sin valor: todavía nadie lo revisó.
 */
enum RevisionDelCierre: string
{
    case Bien = 'bien';
    case Mal = 'mal';

    /** Estaba mal y quien lo cerró ya lo corrigió: falta verlo de nuevo. */
    case Corregido = 'corregido';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Bien      => 'Está bien',
            self::Mal       => 'Está mal',
            self::Corregido => 'Corregido',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Bien      => 'success',
            self::Mal       => 'danger',
            self::Corregido => 'info',
        };
    }
}
