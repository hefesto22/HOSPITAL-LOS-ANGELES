<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\AlcanceDeConteo;
use App\Domain\Enums\EstadoConteo;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Models\Almacen;
use App\Models\Conteo;
use App\Models\ConteoLinea;
use App\Models\Item;
use App\Models\Lote;

/**
 * ─────────────────────────────────────────────────────────────────────
 * «CONTAR», EN LA FILA DEL PRODUCTO (21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «que desde aquí se pueda contar». Se cuenta un producto lote
 * por lote, a ciegas —la pantalla no dice cuánto cree el sistema que hay—,
 * y lo contado entra al conteo físico abierto de ese almacén; si no hay
 * uno, se abre uno parcial «desde Existencias».
 *
 * Lo que NO hace, a propósito: corregir la existencia en el momento. Una
 * diferencia solo se asienta al CERRAR el conteo, y lo cierra otra persona
 * (cuatro ojos, `CerradorDeConteo`). Si quien cuenta pudiera también
 * corregir, el conteo dejaría de controlar nada: sería editar la
 * existencia para que cuadre (§9.G4). Si la diferencia pasa la tolerancia,
 * `RegistradorDeConteo` pide volver a contar ese lote, igual que siempre.
 */
final class ContadorDesdeExistencias
{
    public function __construct(
        private readonly AbridorDeConteo $abridor,
        private readonly RegistradorDeConteo $registrador,
    ) {}

    /**
     * @param list<array{lote: Lote|null, cantidad: Decimal, envio: string|null, notas?: string|null}> $lecturas
     *
     * @return list<ConteoLinea>
     *
     * @throws SihlaException
     */
    public function contar(Item $item, Almacen $almacen, array $lecturas): array
    {
        $conteo = Conteo::query()
            ->where('almacen_id', $almacen->id)
            ->where('estado', EstadoConteo::Abierto->value)
            ->first()
            ?? $this->abridor->abrir(
                $almacen,
                AlcanceDeConteo::Parcial,
                'CONTEO DESDE EXISTENCIAS DEL '.now()->format('d/m/Y'),
            );

        $lineas = [];

        foreach ($lecturas as $lectura) {
            $lineas[] = $this->registrador->contar(
                conteo: $conteo,
                item: $item,
                lote: $lectura['lote'],
                cantidad: $lectura['cantidad'],
                notas: $lectura['notas'] ?? null,
                claveDeEnvio: $lectura['envio'],
            );
        }

        return $lineas;
    }
}
