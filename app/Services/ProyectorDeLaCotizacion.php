<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\TipoConvenio;
use App\Domain\ValueObjects\CoberturaAplicada;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\ProyeccionDeLaCotizacion;
use App\Models\Convenio;
use App\Models\Presupuesto;
use Carbon\CarbonInterface;

/**
 * Hace la cuenta de la cotización de antemano (Mauricio, 21-dic-2026).
 *
 * «¿Se le aplican los descuentos a las personas de la tercera edad? ¿Y
 * qué se les entrega, o si es paciente de seguros?» No se aplicaban: el
 * papel salía en precio de lista para todos, y el adulto mayor se llevaba
 * un total más alto del que iba a pagar.
 *
 * Los pasos son los de la cuenta, en el mismo orden:
 *
 *   1. la ley renglón por renglón, con la categoría de cada uno y la
 *      base que declaró el pagador (`LeyPorRenglon`);
 *   2. lo que queda: el total menos la ley;
 *   3. sobre eso, lo que pone el seguro y lo que pone el paciente, con el
 *      residuo del redondeo del lado del paciente
 *      (`CoberturaAplicada::porcionDelPagador()`).
 *
 * ⚠️ El tope del evento, el deducible y la autorización de cada caso no
 * existen todavía en una cotización: el papel dice «sujeto a las
 * condiciones de la póliza».
 */
final readonly class ProyectorDeLaCotizacion
{
    public function __construct(
        private LeyDeLosRenglones $ley,
        private CalculadoraDeCobertura $coberturas,
    ) {}

    public function de(Presupuesto $presupuesto, CarbonInterface $fecha): ProyeccionDeLaCotizacion
    {
        /*
         * ⚠️ El convenio COMPLETO, leído acá, y no la relación ya cargada:
         * el listado y la ficha lo traen con `convenio:id,codigo,nombre`, y
         * con eso `tipo`, la cobertura y la base de la ley llegan nulos sin
         * error (§9.M6). Con baja: una cotización vieja sigue explicándose.
         */
        $convenio = Convenio::query()->withTrashed()->findOrFail($presupuesto->convenio_id);
        $base = $convenio->base_descuento_legal;
        $cobertura = $this->coberturas->paraCotizar($convenio);
        $renglones = $this->ley->deLaCotizacion($presupuesto, $fecha);

        $porRenglon = [];

        foreach (array_keys($renglones->renglones) as $id) {
            $porRenglon[$id] = [
                'fraccion' => $renglones->fraccionDelRenglon($id, $base, $cobertura),
                'monto'    => $renglones->delRenglon($id, $base, $cobertura),
            ];
        }

        $total = Decimal::de($presupuesto->total);
        $deLey = $renglones->llega($base, $cobertura);
        $aPagar = Decimal::de($total->restar($deLey)->redondeado(2));

        if ($aPagar->esNegativo()) {
            $aPagar = Decimal::cero();
        }

        $cubre = $cobertura->porcionDelPagador(Monto::de($aPagar->redondeado(2)))->cantidad();

        return new ProyeccionDeLaCotizacion(
            rango: $presupuesto->rangoDeEdad($fecha),
            edadDelPaciente: $presupuesto->laEdadSaleDelPaciente($fecha),
            pagadorAplicaLaLey: $convenio->aplicaDescuentoLegal(),
            pagador: $convenio->nombre,
            porRenglon: $porRenglon,
            total: $total,
            descuentoDeLey: $deLey,
            aPagar: $aPagar,
            seguro: self::modoDelSeguro($convenio->tipo, $cobertura),
            fraccionDelSeguro: $cobertura->fraccion,
            cubreElSeguro: $cubre,
            pagaElPaciente: Decimal::de($aPagar->restar($cubre)->redondeado(2)),
        );
    }

    /**
     * @return ProyeccionDeLaCotizacion::SEGURO_*|null
     */
    private static function modoDelSeguro(TipoConvenio $tipo, CoberturaAplicada $cobertura): ?string
    {
        if (! $tipo->pagaUnTercero()) {
            return $tipo === TipoConvenio::Reembolso ? ProyeccionDeLaCotizacion::SEGURO_REEMBOLSO : null;
        }

        if (! $cobertura->elegible) {
            return ProyeccionDeLaCotizacion::SEGURO_NO_CUBRE;
        }

        return $cobertura->fraccion->esCero()
            ? ProyeccionDeLaCotizacion::SEGURO_AL_AUTORIZAR
            : ProyeccionDeLaCotizacion::SEGURO_POR_PORCENTAJE;
    }
}
