<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Domain\Exceptions\CargoException;
use App\Models\ItemPresentacion;

/**
 * Lo que se cobra por litro: cuántos litros por hora y cuántas horas.
 *
 * ─────────────────────────────────────────────────────────────────────
 * EL OXÍGENO (Mauricio, 2-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «A uno se le ingresa 1 litro por hora y a otro 10 litros por hora, así
 * que se cobra en base a la cantidad de litros que usa». Y los tanques se
 * compran en esa misma medida. Lo que enfermería sabe es el flujo del
 * dial y cuánto tiempo estuvo puesto; la multiplicación la hace esto, y
 * en un solo lugar.
 *
 * Las horas pueden ser negativas: es la reversa de un cargo, que niega
 * las horas y deja el flujo, para que el par sume cero. Lo que no puede
 * ser es cero —ni el flujo ni las horas—, ni un flujo negativo: son los
 * mismos CHECK de `cargos`.
 */
final readonly class FlujoPorHoras
{
    public function __construct(
        public Decimal $flujo,
        public Decimal $horas,
    ) {
        /*
         * A los cuatro decimales de la columna: un 0.00001 pasa un `> 0`
         * a escala 12 y se guarda como cero, y ahí lo rechaza el CHECK
         * con un error crudo de PostgreSQL.
         */
        $flujoEnLaColumna = Decimal::de($flujo->redondeado(4));
        $horasEnLaColumna = Decimal::de($horas->redondeado(4));

        if (! $flujoEnLaColumna->mayorQue('0') || $horasEnLaColumna->esCero()) {
            throw CargoException::flujoInvalido();
        }
    }

    /**
     * Los litros que se cobran: flujo × horas, a los cuatro decimales de
     * `cargos.cantidad`.
     */
    public function cantidad(): Decimal
    {
        return Decimal::de($this->flujo->por($this->horas)->redondeado(4));
    }

    /**
     * «2 L/h × 8 h», para la cuenta, la factura y el recuadro de la línea.
     *
     * La unidad va como se escribe —`L/h`, `h`— y no en mayúsculas: es
     * una unidad, como `mg` o `ml` (§10.4).
     */
    public function comoSeLee(): string
    {
        return ItemPresentacion::sinCerosDeMas($this->flujo->redondeado(4)).' L/h × '
            .ItemPresentacion::sinCerosDeMas($this->horas->redondeado(4)).' h';
    }
}
