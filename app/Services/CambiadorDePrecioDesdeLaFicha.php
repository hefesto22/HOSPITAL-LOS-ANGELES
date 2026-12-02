<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Exceptions\PrecioNoFijableException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\PreciosPorForma;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Sede;
use App\Models\Tarifario;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * El precio de cada forma, cambiado desde la ficha del producto
 * (Mauricio, 2-dic-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * «DE ACÁ QUE SE CAMBIE EL PRECIO A CADA PRESENTACIÓN, ASÍ MÁS FÁCIL»
 * ─────────────────────────────────────────────────────────────────────
 *
 * La ficha muestra el precio escrito de cada forma —la caja, el blíster,
 * la unidad suelta— y se cambia ahí mismo, como en el alta. Lo que se
 * guarda es lo mismo que guarda «Cambiar el precio»: el mínimo de la
 * principal con sus recargos (`PreciosDesdeLosMinimos`) y las listas de
 * cada forma, con el porqué (`FijadorDePreciosPorForma`). El historial y
 * los ajustes automáticos quedan igual que por cualquier otra puerta.
 *
 *   · Rige desde hoy. Si con el precio que empezó HOY ya se cobró, ese
 *     precio es historia que un cargo cita: el nuevo arranca mañana, como
 *     en los ajustes automáticos (`ReajustadorDePrecios`).
 *   · Lo que un ajuste automático dejó programado para más adelante, y
 *     nadie usó, se descarta: una persona acaba de decidir el precio. Lo
 *     que programó una persona no se toca, y el fijador lo dice.
 *   · Se escribe donde se está cobrando: si la sede de quien edita tiene
 *     su propio precio de lista, en esa sede; si no, en el de todas. Un
 *     precio escrito para todas debajo del de la sede no cambiaría nada
 *     en el mostrador.
 */
final class CambiadorDePrecioDesdeLaFicha
{
    public function __construct(
        private readonly PreciosDesdeLosMinimos $precios,
        private readonly FijadorDePreciosPorForma $fijador,
    ) {}

    /**
     * @param array<string, Decimal|null> $porEnvase `PreciosDesdeLosMinimos::clave()` del envase => lo escrito
     * @param int|null $sedeId la de quien edita
     *
     * @return array{precios: PreciosPorForma, desde: CarbonInterface, sede: Sede|null}
     *
     * @throws PrecioNoFijableException
     */
    public function cambiar(Item $item, ?Decimal $suelta, array $porEnvase, ?int $sedeId, string $motivo): array
    {
        $motivo = trim($motivo) === '' ? 'CAMBIADO DESDE LA FICHA DEL PRODUCTO' : trim($motivo);

        /** @var array{precios: PreciosPorForma, desde: CarbonInterface, sede: Sede|null} $cambio */
        $cambio = DB::transaction(function () use ($item, $suelta, $porEnvase, $sedeId, $motivo): array {
            $sede = $this->sedeQueCobra($item, $sedeId);
            $desde = now()->startOfDay();

            if ($this->yaSeCobroConElDeHoy($item, $sede?->id, $desde)) {
                $desde = $desde->addDay();
            }

            $this->descartarLosAjustesProgramados($item, $sede?->id, $desde);

            $presentaciones = ItemPresentacion::query()
                ->with('unidad')
                ->where('item_id', $item->id)
                ->get();

            $precios = $this->precios->calcular($item, $presentaciones, $suelta, $porEnvase, $desde);

            $this->fijador->fijar($item, $precios, $sede, $motivo, $desde);

            return ['precios' => $precios, 'desde' => $desde, 'sede' => $sede];
        });

        return $cambio;
    }

    private function sedeQueCobra(Item $item, ?int $sedeId): ?Sede
    {
        if ($sedeId === null) {
            return null;
        }

        $tieneLaSuya = $this->deLaLlave($item, $sedeId)->vigentesEn(now())->exists();

        return $tieneLaSuya ? Sede::query()->find($sedeId) : null;
    }

    /**
     * ¿Con alguno de los precios que empezaron ese día ya se cobró?
     */
    private function yaSeCobroConElDeHoy(Item $item, ?int $sedeId, CarbonInterface $dia): bool
    {
        foreach ($this->deLaLlave($item, $sedeId)->whereDate('vigencia_desde', $dia->toDateString())->get() as $fila) {
            if ($fila->yaSeUso()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lo que un ajuste dejó para después de `$desde` y nadie usó. Lo que
     * empieza ESE día lo reemplaza el fijador; lo de una persona se queda.
     */
    private function descartarLosAjustesProgramados(Item $item, ?int $sedeId, CarbonInterface $desde): void
    {
        $programadas = $this->deLaLlave($item, $sedeId)
            ->whereDate('vigencia_desde', '>', $desde->toDateString())
            ->get();

        $deUnAjuste = $programadas->every(
            fn (Tarifario $fila): bool => str_contains($fila->motivo, ReajustadorDePrecios::PREFIJO) && ! $fila->yaSeUso(),
        );

        if ($programadas->isEmpty() || ! $deUnAjuste) {
            return;
        }

        foreach ($programadas as $fila) {
            $fila->delete();
        }
    }

    /**
     * @return Builder<Tarifario>
     */
    private function deLaLlave(Item $item, ?int $sedeId): Builder
    {
        $consulta = Tarifario::query()
            ->where('item_id', $item->id)
            ->whereNull('convenio_id');

        return $sedeId === null
            ? $consulta->whereNull('sede_id')
            : $consulta->where('sede_id', $sedeId);
    }
}
