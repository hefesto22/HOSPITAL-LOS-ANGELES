<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Domain\Exceptions\AjusteException;
use App\Models\Item;
use Carbon\CarbonInterface;

/**
 * Un lote que se encontró en el estante el día de la carga inicial
 * (21-dic-2026): su número, cuándo vence, cuándo se abrió y cuánto hay,
 * en la unidad del kardex.
 *
 * Se valida al construirse, igual que `LineaRecibida`: así vale lo mismo
 * si la carga viene de Existencias, de un comando o de un import.
 */
final readonly class LoteContado
{
    public ?string $numero;

    /**
     * @throws AjusteException
     */
    public function __construct(
        public Item $item,
        ?string $numero,
        public Decimal $cantidad,
        public ?CarbonInterface $vencimiento = null,
        public ?CarbonInterface $apertura = null,
    ) {
        $numero = $numero === null ? '' : mb_strtoupper(trim($numero));
        $this->numero = $numero === '' ? null : $numero;

        $this->verificar();
    }

    /**
     * @throws AjusteException
     */
    private function verificar(): void
    {
        if ($this->cantidad->esCero() || $this->cantidad->esNegativo()) {
            throw AjusteException::laCantidadDebeSerPositiva($this->item->etiqueta());
        }

        if ($this->item->requiere_lote && $this->numero === null) {
            throw AjusteException::faltaElLote($this->item->etiqueta());
        }

        if ($this->apertura instanceof CarbonInterface && $this->numero === null) {
            throw AjusteException::aperturaSinLote($this->item->etiqueta());
        }

        if ($this->apertura instanceof CarbonInterface && $this->apertura->toDateString() > now()->toDateString()) {
            throw AjusteException::aperturaEnElFuturo($this->item->etiqueta());
        }
    }
}
