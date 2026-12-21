<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Exceptions\RecepcionException;
use App\Models\Item;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Qué productos le aparecen a cada rol en el inventario (21-dic-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * AL LABORATORIO SOLO LE SALE LO DE LABORATORIO
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «al usuario de laboratorio solo le debe de salir lo de
 * laboratorio», y «habrá productos como tubos y otros que se manejará el
 * stock desde laboratorio». El estante ya lo tenía (`AlmacenesDelUsuario`),
 * pero al recibir mercadería el buscador ofrecía el catálogo entero.
 *
 * Lo de laboratorio es lo que tiene marcado `lo_maneja_laboratorio` en la
 * ficha: los kits y los tubos son de categorías distintas, así que la
 * categoría no alcanza. Los roles restringidos están en
 * `sihla.inventario.solo_lo_que_maneja_laboratorio`; gana el permiso más
 * amplio, igual que en los otros mapas. Sin usuario no se filtra.
 */
final class ProductosDelRol
{
    public static function soloLoDelLaboratorio(?User $usuario = null): bool
    {
        $usuario ??= self::usuario();

        if (! $usuario instanceof User) {
            return false;
        }

        $roles = config('sihla.inventario.solo_lo_que_maneja_laboratorio', []);

        if (! is_array($roles) || $roles === []) {
            return false;
        }

        $restringido = false;

        foreach ($usuario->getRoleNames() as $rol) {
            if (! is_string($rol) || RolesQueSeSuman::esUno($rol)) {
                continue;
            }

            if (! in_array($rol, $roles, true)) {
                return false;
            }

            $restringido = true;
        }

        return $restringido;
    }

    /**
     * Acota una consulta de ítems a lo que ese usuario ve. En la consulta
     * y no después: el `limit` del buscador corta antes.
     *
     * @template TModelo of Item
     *
     * @param Builder<TModelo> $consulta
     */
    public static function filtrar(Builder $consulta, ?User $usuario = null): void
    {
        if (self::soloLoDelLaboratorio($usuario)) {
            $consulta->where($consulta->qualifyColumn('lo_maneja_laboratorio'), true);
        }
    }

    public static function puedeRecibir(Item $item, ?User $usuario = null): bool
    {
        return ! self::soloLoDelLaboratorio($usuario) || $item->lo_maneja_laboratorio;
    }

    /**
     * Lo mismo, del lado del servicio: el id del producto llega del
     * navegador, y lo que entra al estante se decide donde se escribe.
     *
     * @throws RecepcionException
     */
    public static function exigirQuePuedaRecibir(Item $item): void
    {
        if (self::puedeRecibir($item)) {
            return;
        }

        throw RecepcionException::noEsDeSuArea($item->etiqueta());
    }

    private static function usuario(): ?User
    {
        $usuario = Auth::user();

        return $usuario instanceof User ? $usuario : null;
    }
}
