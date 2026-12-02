<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\MargenNoFijableException;
use App\Domain\ValueObjects\Decimal;
use App\Jobs\AjustarPreciosAlDescuentoPorEdad;
use App\Models\MargenObjetivo;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Cambiar el margen es cerrar el anterior y abrir el nuevo.
 *
 * ─────────────────────────────────────────────────────────────────────
 * POR QUÉ ESTO NO ES UN `UPDATE`
 * ─────────────────────────────────────────────────────────────────────
 *
 * Editar el porcentaje de la fila vigente sería un renglón menos de
 * código y borraría la única respuesta que importa: **por qué ese
 * producto se vendía a ese precio en marzo**. Un precio que no se puede
 * explicar es un precio que no se puede defender ante el SAR, ante un
 * paciente que reclama, o ante Mauricio mismo dos años después.
 *
 * Entonces el cambio son dos escrituras dentro de una transacción:
 *
 *   1. al margen vigente se le pone `vigencia_hasta` = el día anterior,
 *   2. se inserta el nuevo desde la fecha elegida.
 *
 * Los dos rangos quedan pegados y sin traslape, que es justo lo que la
 * restricción de exclusión de la tabla exige.
 *
 * ─────────────────────────────────────────────────────────────────────
 * SOLO HACIA ADELANTE
 * ─────────────────────────────────────────────────────────────────────
 *
 * Si ya existe un margen que arranca ese día o después, esto se niega.
 * Meter una fila en medio del historial obligaría a recortar rangos hacia
 * los dos lados, y el precio de una venta que ya ocurrió pasaría a
 * explicarse con una política que ese día no existía.
 */
final class FijadorDeMargenObjetivo
{
    /**
     * ─────────────────────────────────────────────────────────────────
     * LOS RECARGOS VIAJAN CON EL MARGEN (11-oct-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Son la misma política —cuánto deja lo que se vende— y viven en la
     * misma fila. Sin recargos explícitos se conservan los del margen
     * vigente de ese tipo, y si no hay ninguno, los del default de la
     * instalación (`sihla.precios.recargo_por_fraccionar`): cambiar el
     * margen no puede borrar en silencio lo que se decidió del blíster.
     *
     * ─────────────────────────────────────────────────────────────────
     * LO QUE CUBRE DEL DESCUENTO DE LEY TAMBIÉN (2-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * `false` —no decirlo— conserva lo del margen vigente o, si el tipo
     * todavía no tiene, lo del resto de la farmacia. `null` es
     * «todo el de ley», y un `Decimal` es un porcentaje fijo: 0 deja el
     * precio escrito como el de todos. Si cambia y rige desde hoy o
     * antes, los precios de farmacia se recalculan en la cola; si rige
     * más adelante, los recalcula `precios:seguir-el-descuento` ese día.
     *
     * @param TipoItem|null $tipo nulo = el default de la instalación
     * @param Decimal|null $recargoEnvase fracción: 0.10 = 10 %
     * @param Decimal|null $recargoSuelta fracción: 0.25 = 25 %
     * @param Decimal|false|null $cubreDescuento fracción; nulo = todo el de ley; `false` = el que ya tiene
     *
     * @throws MargenNoFijableException
     */
    public function fijar(
        ?TipoItem $tipo,
        Decimal $fraccion,
        string $motivo,
        CarbonInterface $desde,
        ?Decimal $recargoEnvase = null,
        ?Decimal $recargoSuelta = null,
        Decimal|false|null $cubreDescuento = false,
    ): MargenObjetivo {
        $dia = $desde->copy()->startOfDay();

        if ($cubreDescuento instanceof Decimal && ($cubreDescuento->esNegativo() || ! $cubreDescuento->menorQue('1'))) {
            throw MargenNoFijableException::cubreFueraDeRango($cubreDescuento->comoPorcentaje());
        }

        $cubriaAntes = MargenObjetivo::query()
            ->where(fn (Builder $sub): Builder => $this->delMismoTipo($sub, $tipo))
            ->vigentesEn($dia)
            ->first()
            ?->cubreDescuento();

        /*
         * El `@var` no es decorado: `DB::transaction()` está declarado
         * devolviendo `mixed`, así que sin esto el analizador no puede
         * saber que lo que sale del cierre es el modelo.
         *
         * @var MargenObjetivo $creado
         */
        $creado = DB::transaction(function () use (
            $tipo,
            $fraccion,
            $motivo,
            $dia,
            $recargoEnvase,
            $recargoSuelta,
            $cubreDescuento,
        ): MargenObjetivo {
            $posterior = MargenObjetivo::query()
                ->where(fn (Builder $sub): Builder => $this->delMismoTipo($sub, $tipo))
                ->whereDate('vigencia_desde', '>=', $dia->toDateString())
                ->exists();

            if ($posterior) {
                throw MargenNoFijableException::yaHayUnoPosterior(
                    $tipo?->etiqueta() ?? 'todos los tipos',
                    $dia->format('d/m/Y'),
                );
            }

            $vigente = MargenObjetivo::query()
                ->where(fn (Builder $sub): Builder => $this->delMismoTipo($sub, $tipo))
                ->vigentesEn($dia)
                ->first();

            /*
             * `subDay()` y no la misma fecha: `daterange(desde, hasta,
             * '[]')` incluye los dos extremos, así que cerrar el viejo el
             * mismo día en que arranca el nuevo los solaparía por 24
             * horas — y la restricción de exclusión rechazaría el insert.
             */
            $vigente?->update(['vigencia_hasta' => $dia->copy()->subDay()->toDateString()]);

            /*
             * Lo que cubre es UNO para toda la farmacia (2-dic-2026): el
             * tipo que todavía no tenía fila toma el de los demás, no
             * «todo el de ley» porque sí.
             */
            $cubre = $cubreDescuento !== false
                ? $cubreDescuento
                : ($vigente instanceof MargenObjetivo ? $vigente->cubreDescuento() : $this->cubreDeLaFarmacia($tipo));

            return MargenObjetivo::query()->create([
                'tipo_item'       => $tipo,
                'porcentaje'      => $fraccion->paraBase(4),
                'recargo_envase'  => ($recargoEnvase ?? $this->recargoEnvaseDe($vigente))->paraBase(4),
                'recargo_suelta'  => ($recargoSuelta ?? $this->recargoSueltaDe($vigente))->paraBase(4),
                'cubre_descuento' => $cubre?->paraBase(4),
                'motivo'          => $motivo,
                'vigencia_desde'  => $dia->toDateString(),
                'vigencia_hasta'  => null,
            ]);
        });

        if (! self::mismoCubre($cubriaAntes, $creado->cubreDescuento()) && ! $dia->greaterThan(now()->startOfDay())) {
            AjustarPreciosAlDescuentoPorEdad::dispatch()->afterCommit();
        }

        return $creado;
    }

    /**
     * Cambia el margen de un tipo EN SU LUGAR (2-dic-2026).
     *
     * Mauricio: «no debe crearse uno nuevo, debe reemplazarse el
     * existente». Es configuración: lo que explica cada precio ya fijado
     * quedó escrito en el precio mismo, así que reescribir esta fila no
     * deja ningún precio sin explicación. Si cambia lo que cubre del
     * descuento de ley, los precios de farmacia de ese tipo se recalculan
     * en la cola, con el porqué en el historial de cada uno.
     *
     * @param Decimal|null $cubreDescuento fracción; nulo = todo el de ley
     * @param string|null $motivo vacío = se queda el que tenía
     *
     * @throws MargenNoFijableException
     */
    public function cambiar(
        MargenObjetivo $margen,
        Decimal $fraccion,
        Decimal $recargoEnvase,
        Decimal $recargoSuelta,
        ?Decimal $cubreDescuento,
        ?string $motivo,
    ): MargenObjetivo {
        if ($cubreDescuento instanceof Decimal && ($cubreDescuento->esNegativo() || ! $cubreDescuento->menorQue('1'))) {
            throw MargenNoFijableException::cubreFueraDeRango($cubreDescuento->comoPorcentaje());
        }

        $antes = $margen->cubreDescuento();
        $motivo = $motivo === null ? '' : trim($motivo);

        $margen->update([
            'porcentaje'      => $fraccion->paraBase(4),
            'recargo_envase'  => $recargoEnvase->paraBase(4),
            'recargo_suelta'  => $recargoSuelta->paraBase(4),
            'cubre_descuento' => $cubreDescuento?->paraBase(4),
            'motivo'          => $motivo === '' ? $margen->motivo : $motivo,
        ]);

        if (! self::mismoCubre($antes, $cubreDescuento)) {
            AjustarPreciosAlDescuentoPorEdad::dispatch(
                $margen->tipo_item,
                self::porQueCambioLoQueCubre($antes, $cubreDescuento),
            )->afterCommit();
        }

        return $margen;
    }

    /**
     * Cuánto del descuento de ley va dentro del precio, UNO para toda la
     * farmacia (Mauricio, 2-dic-2026): «medicamento o material es el mismo
     * descuento, así que en vez de dos solo uno, para que afecte a todo
     * medicamento y material». Los dos tipos caen en la misma categoría
     * del Art. 30 (numeral 6).
     *
     * Cada tipo conserva su fila —el margen y los recargos son de cada
     * uno, y no se tocan—; esto les escribe a todas el mismo porcentaje,
     * en su lugar. Si alguna cambió, los precios de farmacia se recalculan
     * en la cola, en un solo trabajo, con el porqué en el historial.
     *
     * @param Decimal|null $cubreDescuento fracción; nulo = todo el de ley
     *
     * @throws MargenNoFijableException
     */
    public function cambiarLoQueCubreEnFarmacia(?Decimal $cubreDescuento): void
    {
        if ($cubreDescuento instanceof Decimal && ($cubreDescuento->esNegativo() || ! $cubreDescuento->menorQue('1'))) {
            throw MargenNoFijableException::cubreFueraDeRango($cubreDescuento->comoPorcentaje());
        }

        $cambian = MargenObjetivo::query()
            ->whereNull('vigencia_hasta')
            ->whereIn('tipo_item', self::tiposDeFarmacia())
            ->orderBy('id')
            ->get()
            ->reject(fn (MargenObjetivo $margen): bool => self::mismoCubre($margen->cubreDescuento(), $cubreDescuento))
            ->values();

        $primera = $cambian->first();

        if (! $primera instanceof MargenObjetivo) {
            return;
        }

        $antes = $primera->cubreDescuento();

        DB::transaction(function () use ($cambian, $cubreDescuento): void {
            foreach ($cambian as $margen) {
                $margen->update(['cubre_descuento' => $cubreDescuento?->paraBase(4)]);
            }
        });

        AjustarPreciosAlDescuentoPorEdad::dispatch(null, self::porQueCambioLoQueCubre($antes, $cubreDescuento))->afterCommit();
    }

    /**
     * Los tipos de farmacia: los que se compran y llevan su precio desde
     * un mínimo. Comparten el descuento de ley (Art. 30, numeral 6), así
     * que comparten lo que el precio cubre de él.
     *
     * @return list<string>
     */
    public static function tiposDeFarmacia(): array
    {
        return array_values(array_map(
            static fn (TipoItem $tipo): string => $tipo->value,
            array_filter(TipoItem::cases(), static fn (TipoItem $tipo): bool => $tipo->precioDerivadoDelCosto()),
        ));
    }

    /**
     * Lo que cubre hoy el resto de la farmacia, para el tipo que todavía
     * no tiene fila. Fuera de farmacia, o sin ninguna fila, todo el de ley.
     */
    private function cubreDeLaFarmacia(?TipoItem $tipo): ?Decimal
    {
        if (! $tipo instanceof TipoItem || ! in_array($tipo->value, self::tiposDeFarmacia(), true)) {
            return null;
        }

        return MargenObjetivo::query()
            ->whereNull('vigencia_hasta')
            ->whereIn('tipo_item', self::tiposDeFarmacia())
            ->where('tipo_item', '!=', $tipo->value)
            ->orderBy('id')
            ->first()
            ?->cubreDescuento();
    }

    /**
     * «CAMBIÓ LO QUE EL PRECIO CUBRE DEL DESCUENTO DE LEY (TODO EL DE LEY
     * → 0 %)»: lo que queda en el historial de cada precio recalculado.
     */
    private static function porQueCambioLoQueCubre(?Decimal $antes, ?Decimal $ahora): string
    {
        return 'CAMBIÓ LO QUE EL PRECIO CUBRE DEL DESCUENTO DE LEY ('
            .ReajustadorDePrecios::cubreComoTexto($antes).' → '.ReajustadorDePrecios::cubreComoTexto($ahora).')';
    }

    /**
     * Nulo y nulo son lo mismo («todo el de ley»); nulo y 0 % no.
     */
    private static function mismoCubre(?Decimal $una, ?Decimal $otra): bool
    {
        if (! $una instanceof Decimal || ! $otra instanceof Decimal) {
            return ! $una instanceof Decimal && ! $otra instanceof Decimal;
        }

        return $una->igualA($otra);
    }

    private function recargoEnvaseDe(?MargenObjetivo $vigente): Decimal
    {
        return $vigente instanceof MargenObjetivo
            ? $vigente->recargoEnvase()
            : self::porDefecto('envase');
    }

    private function recargoSueltaDe(?MargenObjetivo $vigente): Decimal
    {
        return $vigente instanceof MargenObjetivo
            ? $vigente->recargoSuelta()
            : self::porDefecto('suelta');
    }

    /**
     * El default de la instalación. Sin configuración, cero: un recargo
     * inventado sería un precio que nadie decidió.
     */
    public static function porDefecto(string $cual): Decimal
    {
        $configurado = config('sihla.precios.recargo_por_fraccionar.'.$cual);

        return is_string($configurado) && is_numeric($configurado)
            ? Decimal::de($configurado)
            : Decimal::cero();
    }

    /**
     * El default de la instalación se identifica por el nulo, y en SQL un
     * `where tipo_item = null` no encuentra nada nunca.
     *
     * @param Builder<MargenObjetivo> $consulta
     *
     * @return Builder<MargenObjetivo>
     */
    private function delMismoTipo(Builder $consulta, ?TipoItem $tipo): Builder
    {
        return $tipo instanceof TipoItem
            ? $consulta->where('tipo_item', $tipo->value)
            : $consulta->whereNull('tipo_item');
    }
}
