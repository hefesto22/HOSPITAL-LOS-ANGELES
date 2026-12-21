<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\MotivoDeAjuste;
use App\Domain\Exceptions\AjusteException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaAjustada;
use App\Models\Ajuste;
use App\Models\Almacen;
use App\Models\Existencia;
use App\Models\Item;
use App\Models\Lote;

/**
 * ─────────────────────────────────────────────────────────────────────
 * «BAJAR», EN LA FILA DEL PRODUCTO (21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «ajustes y bajas desde Existencias, en cada producto, más
 * fácil y más profesional». Una baja es un ajuste de un solo renglón: de
 * qué lote, cuánto y por qué. Lo asienta `RegistradorDeAjuste` como
 * siempre —kardex, costo, tope de autorización, controlados no—; acá solo
 * se arma el renglón y se dicen en castellano las negativas de antes.
 *
 * El tipo del documento sale del motivo: un «Vencido» es baja por
 * vencimiento, una «Rotura» es merma, «Uso en el laboratorio» es consumo
 * del turno. Así cada baja cae en su reporte sin que nadie elija dos veces.
 */
final class DescargadorDeExistencias
{
    public function __construct(
        private readonly RegistradorDeAjuste $ajustes,
    ) {}

    /**
     * @throws AjusteException
     */
    public function bajar(
        Existencia $existencia,
        MotivoDeAjuste $motivo,
        Decimal $cantidad,
        ?string $texto = null,
        ?string $claveIdempotencia = null,
    ): Ajuste {
        $item = Item::query()->findOrFail($existencia->item_id);
        $almacen = Almacen::query()->deTodasLasSedes()->findOrFail($existencia->almacen_id);
        $lote = $existencia->lote_id === null ? null : Lote::query()->find($existencia->lote_id);
        $texto = $texto === null || trim($texto) === '' ? null : trim($texto);

        if ($motivo->pideExplicacion() && $texto === null) {
            throw AjusteException::faltaLaExplicacion($motivo->etiqueta());
        }

        $hay = $existencia->cantidadDecimal();

        if ($cantidad->mayorQue($hay)) {
            throw AjusteException::noAlcanza(
                $item->etiqueta(),
                $hay->redondeado(2),
                $cantidad->redondeado(2),
            );
        }

        $linea = new LineaAjustada(
            item: $item,
            lote: $lote,
            motivo: $motivo,
            cantidad: $cantidad,
            esEntrada: false,
            texto: $texto,
        );

        return $this->ajustes->registrar(
            almacen: $almacen,
            tipo: $motivo->tipo(),
            lineas: [$linea],
            motivo: 'BAJA DESDE EXISTENCIAS DEL '.now()->format('d/m/Y H:i').' · '.mb_strtoupper($motivo->etiqueta()),
            notas: $texto,
            claveIdempotencia: $claveIdempotencia,
        );
    }
}
