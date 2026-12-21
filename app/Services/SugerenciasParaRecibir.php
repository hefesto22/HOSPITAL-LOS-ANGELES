<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\ValueObjects\Decimal;
use App\Models\Existencia;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\PrincipioActivo;
use App\Support\AlmacenesDelUsuario;
use App\Support\ProductosDelRol;

/**
 * Lo que aparece debajo del buscador de «Recibir mercadería» mientras se
 * escribe.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 SE VE MIENTRAS SE ESCRIBE (Mauricio, 21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «Acá no funciona al buscar por nombre, mejorémoslo más profesional».
 * El campo buscaba solo al apretar Enter y los resultados salían como
 * botones chicos debajo: escribir «LAMIN» y esperar no mostraba nada.
 * Ahora la lista sale sola, con el código, en qué envases viene y cuánto
 * hay, y se elige con las flechas y Enter o tocándola.
 *
 * ⚠️ Solo PROPONE. Agregar la línea sigue siendo el escaneo de siempre
 * (`RecepcionForm::agregarLoEscaneado()`): elegir un resultado le manda
 * su código. Y un código exacto —el EAN de la caja, la etiqueta de la
 * gaveta, el código del hospital— no se elige de esta lista: `directo`
 * le dice a la pantalla que lo mande tal cual, porque el escaneo además
 * sabe de qué ENVASE es.
 */
final class SugerenciasParaRecibir
{
    /** Cuántos se listan; con más, se afina escribiendo. */
    public const A_LA_VISTA = 8;

    /**
     * @return array{
     *     texto: string,
     *     directo: bool,
     *     resultados: list<array{id: int, codigo: string, nombre: string, tipo: string, envases: string, area: string, hay: string, sin_existencia: bool}>,
     *     hay_mas: bool,
     *     de_otra_area: string|null
     * }
     */
    public function buscar(string $texto): array
    {
        $texto = trim($texto);

        $respuesta = [
            'texto'        => $texto,
            'directo'      => false,
            'resultados'   => [],
            'hay_mas'      => false,
            'de_otra_area' => null,
        ];

        if (! Item::alcanzaParaBuscar($texto)) {
            return $respuesta;
        }

        $respuesta['directo'] = self::esUnCodigoExacto($texto);

        /*
         * Uno de más para saber si hay más que los que se ven, sin un
         * segundo `count()` sobre el catálogo en cada tecla (§13.2).
         */
        $encontrados = Item::buscar($texto, limite: self::A_LA_VISTA + 1, soloVigentes: true, soloLoQueRecibe: true);
        $respuesta['hay_mas'] = $encontrados->count() > self::A_LA_VISTA;

        $items = $encontrados->take(self::A_LA_VISTA);
        $items->load(['presentaciones', 'unidadDispensacion']);

        $hay = $this->cuantoHay(array_values(array_map(static fn (mixed $id): int => (int) $id, $items->modelKeys())));
        $conArea = self::convieneDecirQuienLoManeja();

        foreach ($items as $item) {
            $respuesta['resultados'][] = $this->fila($item, $hay[$item->id] ?? '0', $conArea);
        }

        if ($respuesta['resultados'] === []) {
            $respuesta['de_otra_area'] = $this->deOtraArea($texto);
        }

        return $respuesta;
    }

    /**
     * @return array{id: int, codigo: string, nombre: string, tipo: string, envases: string, area: string, hay: string, sin_existencia: bool}
     */
    private function fila(Item $item, string $total, bool $conArea): array
    {
        $unidad = $item->unidadDispensacion->codigo ?? '';
        $unidad = $unidad !== '' ? $unidad : 'UND';

        $envases = $item->presentaciones
            ->sortBy('nombre')
            ->map(static fn (ItemPresentacion $presentacion): string => $presentacion->envase())
            ->values()
            ->all();

        $comoViene = $envases === []
            ? 'SUELTO, POR '.$unidad
            : implode(' · ', array_slice($envases, 0, 3)).(count($envases) > 3 ? ' · +'.(count($envases) - 3) : '');

        if ($item->tieneStockInfinito()) {
            $hay = 'Sin control de existencia';
            $sinExistencia = false;
        } else {
            $cantidad = Decimal::de(is_numeric($total) ? $total : '0');
            $sinExistencia = ! $cantidad->mayorQue('0');
            $hay = $sinExistencia
                ? 'Sin existencia'
                : 'Hay '.ItemPresentacion::sinCerosDeMas($cantidad->redondeado(2)).' '.$unidad;
        }

        return [
            'id'             => $item->id,
            'codigo'         => $item->codigo,
            'nombre'         => $item->nombre,
            'tipo'           => $item->tipo->value,
            'envases'        => $comoViene,
            'area'           => $conArea ? ProductosDelRol::quienesLoManejan($item) : '',
            'hay'            => $hay,
            'sin_existencia' => $sinExistencia,
        ];
    }

    /**
     * Cuánto hay de cada uno en los almacenes que esta persona ve, en UNA
     * consulta agrupada: sin esto eran ocho sumas por tecla (§13.2).
     *
     * @param list<int> $ids
     *
     * @return array<int, string>
     */
    private function cuantoHay(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $consulta = Existencia::query()
            ->whereIn('item_id', $ids)
            ->selectRaw('item_id, sum(cantidad) as total')
            ->groupBy('item_id');

        $almacenes = AlmacenesDelUsuario::idsQueVe();

        if ($almacenes !== null) {
            $consulta->whereIn('almacen_id', $almacenes);
        }

        $totales = [];

        foreach ($consulta->toBase()->get() as $fila) {
            $totales[(int) $fila->item_id] = is_numeric($fila->total) ? (string) $fila->total : '0';
        }

        return $totales;
    }

    /**
     * Un código que ya dice QUÉ es, con su envase: el escaneo lo resuelve
     * mejor que cualquier elección de la lista.
     */
    private static function esUnCodigoExacto(string $texto): bool
    {
        if (PrincipioActivo::pareceUnCodigoSuyo($texto)) {
            return true;
        }

        return ItemPresentacion::query()->where('codigo_barras', $texto)->exists()
            || Item::porCodigo($texto) instanceof Item;
    }

    /**
     * Quien recibe para UN área ya sabe quién lo maneja: a laboratorio
     * todo le diría «LABORATORIO». Se dice cuando ve más de un área.
     */
    private static function convieneDecirQuienLoManeja(): bool
    {
        $areas = ProductosDelRol::areasDe();

        return $areas === null || count($areas) > 1;
    }

    /**
     * Si no encontró nada de lo suyo pero existe con ese nombre en otra
     * área, se dice: «no está en el catálogo» mandaría a crearlo dos
     * veces.
     */
    private function deOtraArea(string $texto): ?string
    {
        $ajeno = Item::buscar($texto, limite: 10, soloVigentes: true)
            ->first(static fn (Item $item): bool => $item->se_almacena && ! ProductosDelRol::puedeRecibir($item));

        if (! $ajeno instanceof Item) {
            return null;
        }

        return $ajeno->etiqueta().' lo maneja '.ProductosDelRol::quienesLoManejan($ajeno)
            .'. Si es de ustedes, se cambia en su ficha.';
    }
}
