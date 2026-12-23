<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoConteo;
use App\Domain\Enums\MotivoDeAjuste;
use App\Domain\Enums\TipoDeAjuste;
use App\Domain\Exceptions\AjusteException;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaAjustada;
use App\Models\Ajuste;
use App\Models\Almacen;
use App\Models\Conteo;
use App\Models\ConteoLinea;
use App\Models\Existencia;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Lote;
use App\Support\AlmacenesDelUsuario;
use App\Support\ProductosDelRol;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Corregir la existencia desde Existencias (23-dic-2026).
 *
 * Mauricio: «además de bajar, que se pueda subir la cantidad, además de
 * contar, para que lo hagan en laboratorio; laboratorio no le pide a
 * nadie, él controla todo».
 *
 *   · Subir: había más de lo que dice el sistema. En cualquier estante,
 *     diciendo por qué. Pasa por el tope de siempre, menos en el estante
 *     que se controla solo.
 *   · Dejar en lo contado: SOLO el estante que se controla solo
 *     (`Almacen::seControlaSolo()`). Ahí el que cuenta corrige en el
 *     momento; en los demás la diferencia espera a que otro cierre el
 *     conteo (`ContadorDesdeExistencias`).
 *
 * La existencia no se edita (§9.G1): cada corrección es un movimiento del
 * kardex con quién, cuándo, cuánto había y por qué.
 */
final class CorrectorDesdeExistencias
{
    public function __construct(
        private readonly RegistradorDeAjuste $ajustes,
        private readonly RegistradorDeConteo $conteos,
        private readonly CalculadoraDeCostoPromedio $costos,
    ) {}

    /**
     * @throws AjusteException
     */
    public function subir(Existencia $existencia, Decimal $cantidad, string $texto, ?string $claveIdempotencia = null): Ajuste
    {
        $item = Item::query()->findOrFail($existencia->item_id);
        $almacen = Almacen::query()->deTodasLasSedes()->findOrFail($existencia->almacen_id);
        $lote = $existencia->lote_id === null ? null : Lote::query()->find($existencia->lote_id);
        $texto = trim($texto);

        if ($texto === '') {
            throw AjusteException::faltaLaExplicacion(MotivoDeAjuste::ErrorDeRegistro->etiqueta());
        }

        /*
         * Lo contado y sin cerrar se asienta al cerrar el conteo: subirlo
         * además a mano sumaría dos veces la misma diferencia.
         */
        $conteo = $this->conteoAbiertoEn($almacen);

        if ($conteo instanceof Conteo && $this->diferenciaPendiente($conteo, $item, $lote)) {
            throw AjusteException::yaEstaContadoSinCerrar($item->etiqueta(), $conteo->id, $almacen->seControlaSolo());
        }

        return $this->ajustes->registrar(
            almacen: $almacen,
            tipo: TipoDeAjuste::Correccion,
            lineas: [new LineaAjustada(
                item: $item,
                lote: $lote,
                motivo: MotivoDeAjuste::ErrorDeRegistro,
                cantidad: $cantidad,
                esEntrada: true,
                texto: $texto,
            )],
            motivo: 'SUBIDA DESDE EXISTENCIAS DEL '.now()->format('d/m/Y H:i'),
            notas: $texto,
            claveIdempotencia: $claveIdempotencia,
        );
    }

    /**
     * Deja cada lote en lo que se contó y devuelve cuánto había.
     *
     * Volver a mandar lo mismo no corrige dos veces: ya no hay diferencia.
     *
     * @param list<array{lote: Lote|null, cantidad: Decimal, notas?: string|null}> $lecturas
     *
     * @return list<array{lote: string, habia: Decimal, contado: Decimal}>
     *
     * @throws SihlaException
     */
    public function dejarEnLoContado(Item $item, Almacen $almacen, array $lecturas): array
    {
        if (! $almacen->seControlaSolo() || $item->es_controlado) {
            throw AjusteException::loCorrigeElConteo($almacen->nombre);
        }

        AlmacenesDelUsuario::exigirAcceso($almacen);
        ProductosDelRol::exigirQuePuedaManejar($item);

        return DB::transaction(function () use ($item, $almacen, $lecturas): array {
            /*
             * El conteo, el costo y la existencia, en ese orden: es el
             * mismo en que los toman `CerradorDeConteo` y
             * `RegistradorDeAjuste`. En otro orden se traban entre sí.
             */
            $conteo = $this->conteoAbiertoEn($almacen, conCandado: true);
            $this->costos->vigenteBloqueado($item, $almacen);

            $lineas = [];
            $comoQuedo = [];

            foreach ($lecturas as $lectura) {
                $lote = $lectura['lote'];
                $contado = $lectura['cantidad'];

                if ($contado->esNegativo()) {
                    throw AjusteException::laCantidadDebeSerPositiva($item->etiqueta());
                }

                $habia = $this->loQueHayBloqueado($item, $lote, $almacen);
                $diferencia = $contado->restar($habia);

                $comoQuedo[] = [
                    'lote'    => $lote instanceof Lote ? $lote->numero : 'Sin lote',
                    'habia'   => $habia,
                    'contado' => $contado,
                ];

                if ($diferencia->esCero()) {
                    continue;
                }

                $lineas[] = new LineaAjustada(
                    item: $item,
                    lote: $lote,
                    motivo: MotivoDeAjuste::ErrorDeRegistro,
                    cantidad: $diferencia->esNegativo() ? $diferencia->por('-1') : $diferencia,
                    esEntrada: ! $diferencia->esNegativo(),
                    texto: self::textoDelConteo($habia, $contado, $lectura['notas'] ?? null),
                );
            }

            if ($lineas !== []) {
                $this->ajustes->registrar(
                    almacen: $almacen,
                    tipo: TipoDeAjuste::Correccion,
                    lineas: $lineas,
                    motivo: 'CONTEO DESDE EXISTENCIAS DEL '.now()->format('d/m/Y H:i'),
                );
            }

            /*
             * Si esos lotes estaban contados en un conteo sin cerrar, se
             * vuelven a contar ahí con lo de ahora: ya no difieren. Si
             * no, al cerrarlo se corregiría otra vez lo mismo.
             */
            if ($conteo instanceof Conteo) {
                foreach ($lecturas as $lectura) {
                    if ($this->diferenciaPendiente($conteo, $item, $lectura['lote'])) {
                        $this->conteos->contar($conteo, $item, $lectura['lote'], $lectura['cantidad'], $lectura['notas'] ?? null);
                    }
                }
            }

            return $comoQuedo;
        });
    }

    private function loQueHayBloqueado(Item $item, ?Lote $lote, Almacen $almacen): Decimal
    {
        $fila = Existencia::query()
            ->where('item_id', $item->id)
            ->where('almacen_id', $almacen->id)
            ->where(fn (Builder $sub): Builder => $lote instanceof Lote
                ? $sub->where('lote_id', $lote->id)
                : $sub->whereNull('lote_id'))
            ->lockForUpdate()
            ->first();

        return $fila instanceof Existencia ? $fila->cantidadDecimal() : Decimal::cero();
    }

    private function conteoAbiertoEn(Almacen $almacen, bool $conCandado = false): ?Conteo
    {
        $consulta = Conteo::query()
            ->where('almacen_id', $almacen->id)
            ->where('estado', EstadoConteo::Abierto->value);

        if ($conCandado) {
            $consulta->sharedLock();
        }

        return $consulta->first();
    }

    /**
     * ¿Ese lote ya se contó en ese conteo y no cuadró?
     */
    private function diferenciaPendiente(Conteo $conteo, Item $item, ?Lote $lote): bool
    {
        return ConteoLinea::query()
            ->where('conteo_id', $conteo->id)
            ->where('item_id', $item->id)
            ->where(fn (Builder $sub): Builder => $lote instanceof Lote
                ? $sub->where('lote_id', $lote->id)
                : $sub->whereNull('lote_id'))
            ->whereNotNull('cantidad_contada')
            ->whereColumn('cantidad_contada', '<>', 'cantidad_sistema')
            ->exists();
    }

    private static function textoDelConteo(Decimal $habia, Decimal $contado, ?string $notas): string
    {
        $texto = 'EL SISTEMA DECÍA '.ItemPresentacion::sinCerosDeMas($habia->redondeado(2))
            .', SE CONTARON '.ItemPresentacion::sinCerosDeMas($contado->redondeado(2));

        $notas = $notas === null ? '' : trim($notas);

        return $notas === '' ? $texto : $texto.' · '.$notas;
    }
}
