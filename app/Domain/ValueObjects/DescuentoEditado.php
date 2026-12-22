<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

/**
 * Uno de los tres descuentos de «Descuentos», como quedó al editar la factura:
 * farmacia, servicios u honorarios (ADR-0010).
 *
 * En porcentaje o en lempiras, nunca los dos. Vacío es «sin descuento».
 */
final readonly class DescuentoEditado
{
    /** Menos letras no explican nada: lo mismo que pide la cuenta. */
    private const LETRAS_DEL_MOTIVO = 10;

    public function __construct(
        public ?Decimal $fraccion,
        public ?Decimal $monto,
        public string $motivo,
        public bool $enLempiras,
    ) {}

    public function hay(): bool
    {
        return $this->fraccion instanceof Decimal || $this->monto instanceof Decimal;
    }

    public function leFaltaElMotivo(): bool
    {
        return $this->hay() && mb_strlen($this->motivo) < self::LETRAS_DEL_MOTIVO;
    }

    /** ¿Es el que la cuenta ya tiene puesto? */
    public function esElMismo(?Decimal $fraccion, ?Decimal $monto, ?string $motivo): bool
    {
        return $this->fraccion?->redondeado(4) === $fraccion?->redondeado(4)
            && $this->monto?->redondeado(2) === $monto?->redondeado(2)
            && (! $this->hay() || $this->motivo === (string) $motivo);
    }
}
