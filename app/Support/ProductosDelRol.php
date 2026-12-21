<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Exceptions\AjusteException;
use App\Domain\Exceptions\RecepcionException;
use App\Models\Item;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Qué productos maneja cada área del inventario (21-dic-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * CADA PRODUCTO DICE QUIÉN MANEJA SU INVENTARIO
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «que se seleccione desde dónde se maneja el inventario —
 * laboratorio, farmacia, bodega—, porque si lo maneja laboratorio los
 * otros no pueden tocar esas existencias». Cada producto lleva la lista
 * de áreas (`items.manejan_inventario`): lo de siempre, farmacia y
 * bodega; los kits y los tubos, laboratorio.
 *
 * Un área que no está en la lista no recibe, no mueve, no cuenta y no
 * ajusta ese producto. Verlo en Existencias sí: ver no descuadra nada.
 *
 * Las áreas son los roles de `sihla.inventario.areas_de_inventario`, los
 * mismos de `almacenes_por_rol`. Un usuario con algún rol que no es un
 * área —dirección— no tiene restricción: gana el permiso más amplio,
 * igual que en los otros mapas. Sin usuario —consola, colas, seeders— no
 * se filtra.
 */
final class ProductosDelRol
{
    /**
     * Las áreas de inventario de ese usuario, o null si no tiene
     * restricción.
     *
     * @return list<string>|null
     */
    public static function areasDe(?User $usuario = null): ?array
    {
        $usuario ??= self::usuario();

        if (! $usuario instanceof User) {
            return null;
        }

        $areas = array_keys(self::nombres());

        if ($areas === []) {
            return null;
        }

        $suyas = [];

        foreach ($usuario->getRoleNames() as $rol) {
            if (! is_string($rol) || RolesQueSeSuman::esUno($rol)) {
                continue;
            }

            if (! in_array($rol, $areas, true)) {
                return null;
            }

            $suyas[] = $rol;
        }

        return $suyas === [] ? null : array_values(array_unique($suyas));
    }

    public static function puedeManejar(Item $item, ?User $usuario = null): bool
    {
        $suyas = self::areasDe($usuario);

        return $suyas === null || array_intersect($suyas, $item->areasQueManejan()) !== [];
    }

    /**
     * Acota una consulta de ítems a lo que maneja el área de ese usuario.
     * En la consulta y no después: el `limit` del buscador corta antes.
     *
     * @template TModelo of Item
     *
     * @param Builder<TModelo> $consulta
     */
    public static function filtrar(Builder $consulta, ?User $usuario = null): void
    {
        $suyas = self::areasDe($usuario);

        if ($suyas === null) {
            return;
        }

        $columna = $consulta->qualifyColumn('manejan_inventario');

        $consulta->where(function (Builder $sub) use ($suyas, $columna): void {
            foreach ($suyas as $area) {
                $sub->orWhereJsonContains($columna, $area);
            }
        });
    }

    public static function puedeRecibir(Item $item, ?User $usuario = null): bool
    {
        return self::puedeManejar($item, $usuario);
    }

    /**
     * Al recibir, del lado del servicio: el id del producto llega del
     * navegador.
     *
     * @throws RecepcionException
     */
    public static function exigirQuePuedaRecibir(Item $item): void
    {
        if (self::puedeManejar($item)) {
            return;
        }

        throw RecepcionException::noEsDeSuArea($item->etiqueta(), self::quienesLoManejan($item));
    }

    /**
     * Al mover, contar o ajustar. Va en el servicio y no solo en la
     * pantalla: un comando o un import llaman directo (§9.L5).
     *
     * @throws AjusteException
     */
    public static function exigirQuePuedaManejar(Item $item): void
    {
        if (self::puedeManejar($item)) {
            return;
        }

        throw AjusteException::noLoManejaSuArea($item->etiqueta(), self::quienesLoManejan($item));
    }

    /**
     * Las áreas con su nombre para la pantalla: clave = rol.
     *
     * @return array<string, string>
     */
    public static function nombres(): array
    {
        $areas = config('sihla.inventario.areas_de_inventario', []);

        if (! is_array($areas)) {
            return [];
        }

        $nombres = [];

        foreach ($areas as $clave => $nombre) {
            if (is_string($clave) && is_string($nombre)) {
                $nombres[$clave] = $nombre;
            }
        }

        return $nombres;
    }

    /**
     * «FARMACIA Y BODEGA», «LABORATORIO».
     */
    public static function quienesLoManejan(Item $item): string
    {
        $nombres = self::nombres();
        $quienes = array_map(
            static fn (string $area): string => mb_strtoupper($nombres[$area] ?? $area),
            $item->areasQueManejan(),
        );

        if (count($quienes) <= 1) {
            return implode('', $quienes);
        }

        $ultimo = array_pop($quienes);

        return implode(', ', $quienes).' Y '.$ultimo;
    }

    private static function usuario(): ?User
    {
        $usuario = Auth::user();

        return $usuario instanceof User ? $usuario : null;
    }
}
