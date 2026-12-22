<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Domain\Enums\FormaDePago;

/**
 * Todo lo que se decidió al corregir una factura (ADR-0010).
 *
 * `renglones` son los que ya estaban y SIGUEN: el que falta, se quita.
 * Los de una cirugía presupuestada no van acá: no se tocan.
 */
final readonly class CorreccionDeFactura
{
    /**
     * @param list<LineaCorregida> $renglones
     * @param list<LineaCorregida> $nuevos
     * @param int $versionVista cuántas correcciones tenía la factura cuando se abrió la pantalla
     * @param Monto|null $cubreElSeguro lo que el seguro autorizó, si cambió
     * @param FormaDePago|null $cobrarCon con qué paga el paciente la diferencia, si la hay
     */
    public function __construct(
        public ClienteDeFactura $cliente,
        public array $renglones,
        public array $nuevos,
        public string $motivo,
        public bool $papelEnElHospital,
        public int $versionVista,
        public ?string $nota = null,
        public ?Monto $cubreElSeguro = null,
        public ?FormaDePago $cobrarCon = null,
        public ?string $banco = null,
    ) {}
}
