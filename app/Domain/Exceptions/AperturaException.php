<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Lo que impide anotar cuándo se abrió un lote (21-dic-2026).
 */
final class AperturaException extends SihlaException
{
    public static function enElFuturo(string $lote): self
    {
        return new self(
            "La fecha de apertura del lote {$lote} es de un día que todavía no llegó. Si el kit "
            .'sigue cerrado, dejala vacía.'
        );
    }

    public static function noEsDeSuEstante(string $lote): self
    {
        return new self(
            "El lote {$lote} no está en ningún almacén tuyo, así que no le podés anotar la apertura."
        );
    }
}
