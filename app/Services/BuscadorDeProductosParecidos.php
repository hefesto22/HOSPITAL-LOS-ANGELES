<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Item;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Los productos que ya están y se llaman casi igual.
 *
 * El duplicado con otra grafía —«JERINGA 5CC» y «JERINGA DE 5CC»— solo
 * lo reconoce una persona, y nace justo en el alta. Por eso se avisa y no
 * se decide solo: el alta lo muestra debajo del nombre y la carga de la
 * lista lo dice al final (`catalogo:insumos`). La misma vara para los
 * dos.
 *
 * Mira también los retirados: uno retirado con el mismo nombre es lo
 * primero que hay que ver antes de crear otro.
 */
final class BuscadorDeProductosParecidos
{
    /**
     * Desde qué parecido (pg_trgm, de 0 a 1) se avisa. Con 0.6,
     * «JERINGA 5CC» encuentra «JERINGA DE 5CC» (0.8) sin traer cada
     * jeringa del catálogo.
     */
    public const PARECIDO = '0.6';

    /**
     * Los más parecidos primero.
     *
     * @param int|null $salvo el que se está editando, que no es repetido de sí mismo
     *
     * @return Collection<int, Item>
     */
    public function para(string $nombre, ?int $salvo = null, int $cuantos = 3): Collection
    {
        $nombre = self::limpio($nombre);

        if (mb_strlen($nombre) < 3) {
            return new Collection;
        }

        return Item::query()
            ->where('se_almacena', true)
            ->when($salvo !== null, fn (Builder $consulta): Builder => $consulta->whereKeyNot($salvo))
            ->whereRaw('similarity(nombre, ?) >= '.self::PARECIDO, [$nombre])
            ->orderByRaw('similarity(nombre, ?) desc', [$nombre])
            ->orderBy('id')
            ->limit($cuantos)
            ->get(['id', 'codigo', 'nombre', 'vigencia_desde', 'vigencia_hasta']);
    }

    /**
     * ¿Se llama exactamente así? Con los mismos espacios y mayúsculas
     * con que se guarda.
     */
    public static function mismoNombre(Item $item, string $nombre): bool
    {
        return self::limpio($item->nombre) === self::limpio($nombre);
    }

    private static function limpio(string $texto): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $texto) ?? ''));
    }
}
