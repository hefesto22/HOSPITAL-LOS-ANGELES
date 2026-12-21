<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Domain\Enums\MotivoDeAjuste;
use App\Domain\Exceptions\AjusteException;
use App\Models\Item;
use App\Models\Lote;

/**
 * Lo que alguien baja del estante (21-dic-2026): qué producto, cuánto,
 * por qué y, si lo sabe, de qué lote.
 *
 * Sin lote, el sistema lo reparte: primero el kit abierto, después el que
 * vence antes, y nunca de un lote vencido (`DescargadorDeExistencias`).
 * Quien anota «usé 3 tubos» no sabe ni le importa de qué caja salieron;
 * quien da de baja un kit dañado sí, y por eso puede elegirlo.
 */
final readonly class RenglonDeBaja
{
    public ?string $texto;

    /**
     * @param Decimal $cantidad SIEMPRE positiva, en la unidad del kardex
     *
     * @throws AjusteException
     */
    public function __construct(
        public Item $item,
        public MotivoDeAjuste $motivo,
        public Decimal $cantidad,
        public ?Lote $lote = null,
        ?string $texto = null,
    ) {
        $texto = $texto === null ? '' : trim($texto);
        $this->texto = $texto === '' ? null : $texto;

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

        if (! $this->motivo->admiteSalida()) {
            throw AjusteException::elMotivoNoAdmiteEsaDireccion($this->motivo->etiqueta(), false);
        }

        if ($this->motivo->pideExplicacion() && $this->texto === null) {
            throw AjusteException::faltaLaExplicacion($this->motivo->etiqueta());
        }

        if ($this->lote instanceof Lote && $this->lote->item_id !== $this->item->id) {
            throw AjusteException::elLoteNoEsDelItem($this->item->etiqueta(), $this->lote->numero);
        }
    }
}
