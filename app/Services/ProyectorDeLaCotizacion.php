<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoCargo;
use App\Domain\Enums\PoliticaCargo;
use App\Domain\Enums\TipoConvenio;
use App\Domain\ValueObjects\CoberturaAplicada;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\ProyeccionDeLaCotizacion;
use App\Models\Convenio;
use App\Models\Cuenta;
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
 *      (`CoberturaAplicada::porcionDelPagador()`). El seguro pone solo
 *      sobre los renglones que cubre; los demás son copago (24-dic-2026).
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
        $cubre = $this->coberturas->renglonesQueCubre($convenio, $presupuesto, $fecha);
        $sinCubrir = CoberturaAplicada::ninguna($convenio->nombre.' no cubre este renglón.');
        $renglones = $this->ley->deLaCotizacion($presupuesto, $fecha);

        $porRenglon = [];
        $deLey = Decimal::cero();
        $noLoCubre = Decimal::cero();

        foreach ($renglones->renglones as $id => $renglon) {
            $suya = ($cubre[$id] ?? false) ? $cobertura : $sinCubrir;
            $monto = $renglones->delRenglon($id, $base, $suya);

            $porRenglon[$id] = ['fraccion' => $renglones->fraccionDelRenglon($id, $base, $suya), 'monto' => $monto];
            $deLey = $deLey->sumar($monto);

            if (! $suya->elegible) {
                $noLoCubre = $noLoCubre->sumar($renglon['base']->restar($monto));
            }
        }

        $total = Decimal::de($presupuesto->total);
        $deLey = Decimal::de($deLey->redondeado(2));
        $aPagar = Decimal::de($total->restar($deLey)->redondeado(2));

        if ($aPagar->esNegativo()) {
            $aPagar = Decimal::cero();
        }

        $loSuyo = $aPagar->restar($noLoCubre);
        $pone = $cobertura->porcionDelPagador(Monto::de($loSuyo->esNegativo() ? '0' : $loSuyo->redondeado(2)))->cantidad();
        $cubreAlgo = $cubre === [] || in_array(true, $cubre, true);

        return new ProyeccionDeLaCotizacion(
            rango: $presupuesto->rangoDeEdad($fecha),
            edadDelPaciente: $presupuesto->laEdadSaleDelPaciente($fecha),
            pagadorAplicaLaLey: $convenio->aplicaDescuentoLegal(),
            pagador: $convenio->nombre,
            porRenglon: $porRenglon,
            total: $total,
            descuentoDeLey: $deLey,
            aPagar: $aPagar,
            seguro: self::modoDelSeguro($convenio->tipo, $cubreAlgo ? $cobertura : $sinCubrir),
            fraccionDelSeguro: $cobertura->fraccion,
            cubreElSeguro: $pone,
            pagaElPaciente: Decimal::de($aPagar->restar($pone)->redondeado(2)),
            sinCubrir: $convenio->tipo->pagaUnTercero() ? array_keys($cubre, false, true) : [],
            noLoCubre: Decimal::de($noLoCubre->redondeado(2)),
        );
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * LO QUE EL SEGURO NO CUBRE ADENTRO DE LA COTIZACIÓN (24-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * La cotización entra a la cuenta en UN renglón, y el renglón va como
     * cubierto si adentro hay algo cubierto. Con «cubre 100 %» escrito al
     * facturar, el seguro cargaba también con lo que el papel decía «No lo
     * cubre el seguro». Esto es cuánto de esos renglones es del paciente.
     *
     * Si al renglón le cambiaron el monto en la cuenta —un descuento, un
     * precio fijado—, la parte no cubierta cambia en la misma proporción.
     */
    public function loQueNoCubreAdentroDe(Cuenta $cuenta): Monto
    {
        if (! $cuenta->convenio->tipo->pagaUnTercero()) {
            return Monto::cero();
        }

        $paquetes = $cuenta->cargos()
            ->whereNotIn('estado', [EstadoCargo::Anulado->value, EstadoCargo::Anulacion->value, EstadoCargo::Trasladado->value])
            ->where('politica_cargo', PoliticaCargo::Cobrable->value)
            ->where('elegible', true)
            ->whereNotNull('presupuesto_id')
            ->whereNull('presupuesto_linea_id')
            ->get();

        $suma = Decimal::cero();

        foreach ($paquetes as $paquete) {
            $proyeccion = $this->de(Presupuesto::query()->findOrFail($paquete->presupuesto_id), $paquete->ocurrido_en);
            $afuera = $proyeccion->noLoCubre;

            /* Si no cubre NADA manda el cargo: entró como cubierto. */
            if ($proyeccion->seguro === ProyeccionDeLaCotizacion::SEGURO_NO_CUBRE
                || ! $afuera instanceof Decimal
                || ! $afuera->mayorQue('0')
                || ! $proyeccion->aPagar->mayorQue('0')) {
                continue;
            }

            $total = Decimal::de($paquete->total);
            $parte = $total->igualA($proyeccion->aPagar)
                ? $afuera
                : Decimal::de($total->por($afuera)->entre($proyeccion->aPagar)->redondeado(2));

            $suma = $suma->sumar($parte->mayorQue($total) ? $total : $parte);
        }

        return Monto::de($suma->redondeado(2));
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
