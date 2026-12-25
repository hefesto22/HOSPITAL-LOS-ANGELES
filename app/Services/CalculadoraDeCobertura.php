<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\TipoItem;
use App\Domain\ValueObjects\CoberturaAplicada;
use App\Domain\ValueObjects\Decimal;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Item;
use App\Models\Presupuesto;
use App\Models\Tarifario;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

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
     * QUÉ RENGLONES DE UNA COTIZACIÓN CUBRE EL SEGURO (24-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * La misma escalera que `para()`, renglón por renglón: lo que está en
     * su lista de precios, con su «elegible», y lo demás según «Cubre lo
     * que no tiene precio propio». Antes se miraba solo esto último, y con
     * eso apagado el papel decía que el Militar no cubría ni los exámenes
     * que tiene en su lista.
     *
     * Si la cotización se cobra con un ítem propio que el seguro tiene en
     * su lista —la cirugía entera—, lo cubre todo.
     *
     * @return array<int, bool> por id de la línea: ¿la cubre?
     */
    public function renglonesQueCubre(Convenio $convenio, Presupuesto $presupuesto, CarbonInterface $fecha): array
    {
        $lineas = $presupuesto->detalle()->get(['id', 'presupuesto_id', 'item_id', 'orden']);

        if (! $convenio->tipo->pagaUnTercero()) {
            return array_fill_keys($lineas->modelKeys(), false);
        }

        $enSuLista = $this->enLaListaDe(
            $convenio,
            array_values(array_filter([$presupuesto->item_cobro_id, ...$lineas->pluck('item_id')->all()], is_int(...))),
            $fecha,
            $presupuesto->sede_id,
        );

        $entera = $enSuLista[$presupuesto->item_cobro_id ?? 0] ?? false;
        $cubre = [];

        foreach ($lineas as $linea) {
            $cubre[$linea->id] = $entera || ($enSuLista[$linea->item_id ?? 0] ?? (bool) $convenio->cubre_por_defecto);
        }

        return $cubre;
    }

    /**
     * Con cuánto cubre lo que cubre, sin cuenta todavía: no hay tope del
     * evento que mirar, y el papel lo dice («sujeto a las condiciones de
     * la póliza»).
     */
    public function paraCotizar(Convenio $convenio): CoberturaAplicada
    {
        if (! $convenio->tipo->pagaUnTercero()) {
            return CoberturaAplicada::ninguna(
                'Paga el paciente: '.$convenio->nombre.' no es un pagador tercero.'
            );
        }

        $fraccion = $convenio->coberturaGeneral();

        if (! $fraccion instanceof Decimal || $fraccion->esCero()) {
            return CoberturaAplicada::seDecideAlFacturar($convenio);
        }

        return CoberturaAplicada::segunElConvenio($convenio, $fraccion, null);
    }

    /**
     * El renglón con que la cotización entra a la cuenta. Es uno solo, y
     * lo cubre si adentro hay algo que el seguro cubre: si no, lo que
     * autorice se recorta a cero y el paciente paga hasta los exámenes de
     * la lista (24-dic-2026).
     *
     * 🔴 Con cosas que NO cubre adentro, cuánto le toca lo limita
     * `CoberturaAplicada::soloSobre()`, que lo pone quien asienta el cargo
     * (`RegistradorDeCargo::coberturaDelPaquete()`). Al principio, con un
     * seguro por porcentaje el renglón mezclado iba entero al paciente: la
     * cotización del Militar decía «paga L 140.25» y la caja le pedía
     * L 322.25.
     */
    public function paraElPaquete(Cuenta $cuenta, Presupuesto $presupuesto, CarbonInterface $fecha): CoberturaAplicada
    {
        $convenio = $cuenta->convenio;

        if ($convenio->tipo->pagaUnTercero()
            && ! in_array(true, $this->renglonesQueCubre($convenio, $presupuesto, $fecha), true)) {
            return CoberturaAplicada::ninguna($convenio->nombre.' no cubre nada de la cotización: se cobra completa al paciente.');
        }

        return $this->para($cuenta, null, pactadoConElPagador: true);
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

        $suyas = $this->enLaListaDe($convenio, $items, $fecha, $sedeId);

        $sinFila = $convenio->cubre_por_defecto
            ? []
            : Item::query()
                ->whereKey(array_values(array_diff($items, array_keys($suyas))))
                ->where('tipo', '<>', TipoItem::Honorario->value)
                ->pluck('id')
                ->all();

        return array_values(array_filter(
            $items,
            static fn (int $item): bool => in_array($item, $sinFila, true)
                || ($suyas[$item] ?? true) === false,
        ));
    }

    /**
     * Los que tienen precio propio en la lista del convenio, y si los
     * cubre: «elegible» apagado es que la póliza lo excluye.
     *
     * @param array<int, int> $items
     *
     * @return array<int, bool> por id del ítem
     */
    private function enLaListaDe(Convenio $convenio, array $items, CarbonInterface $fecha, ?int $sedeId): array
    {
        return Tarifario::query()
            ->vigentesEn($fecha)
            ->where('convenio_id', $convenio->id)
            ->whereIn('item_id', $items)
            ->where(static fn (Builder $consulta): Builder => $consulta->whereNull('sede_id')->orWhere('sede_id', $sedeId))
            ->get(['item_id', 'elegible'])
            ->groupBy('item_id')
            ->map(static fn (Collection $filas): bool => $filas->contains('elegible', true))
            ->all();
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
