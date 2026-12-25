<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\TipoItem;
use App\Domain\ValueObjects\CoberturaAplicada;
use App\Domain\ValueObjects\Decimal;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Item;
use App\Models\Tarifario;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cuánto pone el pagador en esta línea — decidido AHORA, no al cerrar.
 *
 * ─────────────────────────────────────────────────────────────────────
 * POR QUÉ ESTO NO PUEDE SER UN TRABAJO DE FIN DE MES
 * ─────────────────────────────────────────────────────────────────────
 *
 * §8.6.3: «La división paciente/aseguradora se calcula en el momento del
 * cargo, no al cierre. Calcularlo al final significa que nunca se supo
 * cuánto debía el paciente mientras estaba internado — y ya se fue.»
 *
 * Y hay una razón técnica encima de la operativa: si la división se
 * calculara al cerrar, habría que EDITAR cargos ya asentados, y eso el
 * §9.0.3 no lo permite. Calcularla al momento es lo único compatible con
 * una tabla append-only.
 *
 * ─────────────────────────────────────────────────────────────────────
 * LA ESCALERA DE ELEGIBILIDAD
 * ─────────────────────────────────────────────────────────────────────
 *
 *   1. ¿El pagador es un tercero? Contado no cubre nada, por definición.
 *   2. ¿Hay fila de tarifario firmada con este pagador para este ítem?
 *      Entonces manda su bandera `elegible` — es donde se declaran las
 *      exclusiones de la póliza (§8.5-6).
 *   3. Si no hay fila propia, manda `cubre_por_defecto` del convenio.
 *      Salvo que el pagador lo haya pactado por otro lado —el precio de
 *      un médico hecho para ESE seguro—: lo pactado se cubre (6-nov-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * ⚠️ LO QUE ESTA CLASE NO HACE TODAVÍA
 * ─────────────────────────────────────────────────────────────────────
 *
 * Deducible anual, precertificación, carencias y máximo vitalicio son del
 * bloque 4b, porque necesitan acumuladores por persona y año póliza
 * (§8.6.5). Lo que sí hace es dejar el snapshot completo en cada cargo,
 * así que cuando lleguen, no habrá que recalcular nada hacia atrás.
 */
final class CalculadoraDeCobertura
{
    public function para(Cuenta $cuenta, ?Tarifario $fila, bool $pactadoConElPagador = false): CoberturaAplicada
    {
        $convenio = $cuenta->convenio;

        if (! $convenio->tipo->pagaUnTercero()) {
            return CoberturaAplicada::ninguna(
                'Paga el paciente: '.$convenio->nombre.' no es un pagador tercero.'
            );
        }

        if (! $pactadoConElPagador && ! $this->esElegible($convenio, $fila)) {
            return CoberturaAplicada::ninguna(
                $convenio->nombre.' no cubre este ítem: se cobra completo al paciente.'
            );
        }

        $fraccion = $convenio->coberturaGeneral();

        /*
         * Cobertura vacía: cada cuenta se autoriza aparte al facturar
         * (13-oct-2026). El renglón queda elegible y en cero hasta
         * entonces; ver `CoberturaAplicada::seDecideAlFacturar()`.
         */
        if (! $fraccion instanceof Decimal) {
            return CoberturaAplicada::seDecideAlFacturar($convenio);
        }

        /*
         * Cero por ciento general es lo mismo que la cobertura vacía: el
         * seguro cubre el renglón, pero lo que pone se anota cuenta por
         * cuenta al facturar —el Militar aprobaba un MONTO por caso—.
         *
         * ⚠️ Elegible, no «ninguna» (6-dic-2026). Desde que lo que el
         * seguro no cubre va entero al paciente, un renglón «ninguna» ya
         * no recibe nada de lo autorizado: con «ninguna», un seguro al
         * 0 % que aprobaba L 6,000 terminaba poniendo L 0.00.
         */
        if ($fraccion->esCero()) {
            return CoberturaAplicada::seDecideAlFacturar($convenio);
        }

        $disponible = $cuenta->disponibleDelTope();

        /*
         * ⚠️ Con el tope agotado NO se devuelve «ninguna».
         *
         * Sería lo intuitivo y sería un error: el cargo quedaría
         * congelado con `elegible = false` y cobertura cero, o sea
         * indistinguible de un ítem que la póliza EXCLUYE. En el bloque
         * 12 esas dos cosas se negocian distinto —lo excluido no se
         * reclama, lo topado sí se discute— y para entonces el dato ya no
         * se puede reconstruir.
         *
         * Se conserva la elegibilidad y el porcentaje pactado, y el tope
         * hace su trabajo dejando la porción de la aseguradora en cero.
         * «Topado» se lee como `cobertura_fraccion > 0` con
         * `porcion_aseguradora = 0`.
         */
        return CoberturaAplicada::segunElConvenio($convenio, $fraccion, $disponible);
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * LO QUE CUBRIRÍA EL SEGURO, ANTES DE QUE HAYA CUENTA (21-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * La cotización adelanta cuánto pone el seguro y cuánto el paciente.
     * Es la misma escalera que `para()`, para el renglón con que se cobra
     * el paquete —que no tiene fila propia en el tarifario: su precio es
     * el acordado—, con una diferencia: sin cuenta no hay tope del evento
     * que mirar, y el papel lo dice («sujeto a las condiciones de la
     * póliza»).
     */
    public function paraCotizar(Convenio $convenio): CoberturaAplicada
    {
        if (! $convenio->tipo->pagaUnTercero()) {
            return CoberturaAplicada::ninguna(
                'Paga el paciente: '.$convenio->nombre.' no es un pagador tercero.'
            );
        }

        if (! $this->esElegible($convenio, null)) {
            return CoberturaAplicada::ninguna(
                $convenio->nombre.' no cubre este ítem: se cobra completo al paciente.'
            );
        }

        $fraccion = $convenio->coberturaGeneral();

        if (! $fraccion instanceof Decimal || $fraccion->esCero()) {
            return CoberturaAplicada::seDecideAlFacturar($convenio);
        }

        return CoberturaAplicada::segunElConvenio($convenio, $fraccion, null);
    }

    /**
     * De varios ítems, cuáles no cubre este convenio, antes de cargarlos:
     * para decirlo en el buscador. Es la misma escalera que `para()`, en
     * una sola consulta.
     *
     * Un honorario sin fila propia no se afirma: depende de lo pactado
     * con el médico que se elija.
     *
     * @param array<int, int> $items
     *
     * @return list<int>
     */
    public function cualesNoCubre(Convenio $convenio, array $items, CarbonInterface $fecha, ?int $sedeId = null): array
    {
        if ($items === [] || ! $convenio->tipo->pagaUnTercero()) {
            return [];
        }

        $suyas = Tarifario::query()
            ->vigentesEn($fecha)
            ->where('convenio_id', $convenio->id)
            ->whereIn('item_id', $items)
            ->where(static fn (Builder $consulta): Builder => $consulta->whereNull('sede_id')->orWhere('sede_id', $sedeId))
            ->get(['item_id', 'elegible'])
            ->groupBy('item_id');

        $sinFila = $convenio->cubre_por_defecto
            ? []
            : Item::query()
                ->whereKey(array_values(array_diff($items, $suyas->keys()->all())))
                ->where('tipo', '<>', TipoItem::Honorario->value)
                ->pluck('id')
                ->all();

        return array_values(array_filter(
            $items,
            static fn (int $item): bool => in_array($item, $sinFila, true)
                || ($suyas->has($item) && ! $suyas->get($item)?->contains('elegible', true)),
        ));
    }

    /**
     * La fila firmada gana; si no la hay, la política general del
     * convenio. Nunca un `if` con el nombre de una aseguradora adentro
     * (§1.1).
     */
    private function esElegible(Convenio $convenio, ?Tarifario $fila): bool
    {
        if ($fila instanceof Tarifario && $fila->convenio_id !== null) {
            return (bool) $fila->elegible;
        }

        return (bool) $convenio->cubre_por_defecto;
    }
}
