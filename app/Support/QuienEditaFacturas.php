<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils as ShieldUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * Quién edita facturas de seguro (Mauricio, 24-dic-2026): el super
 * administrador y el usuario con el rol `editor_facturas`. Nadie más, ni
 * dirección.
 *
 * ─────────────────────────────────────────────────────────────────────
 * POR QUÉ NO ALCANZA CON EL PERMISO
 * ─────────────────────────────────────────────────────────────────────
 *
 * Dirección entra a la pantalla de roles y a la de usuarios. Con solo el
 * permiso, marcar una casilla en un rol —o ponerle el rol a alguien—
 * volvía a abrir la edición. Por eso se pide el permiso Y el rol, y esos
 * dos roles los asigna solo el super administrador (`UserForm`).
 *
 * Al usuario que edita lo ve en la lista solo el super administrador. Lo
 * que haga SÍ queda a su nombre en el registro de actividad y en la copia
 * que se guarda de cada factura antes de cambiarla.
 */
final class QuienEditaFacturas
{
    public const string ROL = 'editor_facturas';

    public const string PERMISO = 'Editar:Factura';

    public static function puede(mixed $usuario): bool
    {
        return $usuario instanceof User
            && $usuario->hasAnyRole([self::ROL, ShieldUtils::getSuperAdminName()])
            && $usuario->can(self::PERMISO);
    }

    /**
     * Los roles que solo pone el super administrador.
     *
     * @return list<string>
     */
    public static function rolesReservados(): array
    {
        return [ShieldUtils::getSuperAdminName(), self::ROL];
    }

    public static function esSuperAdmin(mixed $usuario): bool
    {
        return $usuario instanceof User && $usuario->hasRole(ShieldUtils::getSuperAdminName());
    }

    /**
     * Para los selectores de roles: quien no es super administrador no ve
     * los reservados, así que tampoco los puede poner ni quitar.
     *
     * @template TModelo of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<TModelo> $roles
     *
     * @return Builder<TModelo>
     */
    public static function losQuePuedeAsignar(Builder $roles): Builder
    {
        return self::esSuperAdmin(Auth::user())
            ? $roles
            : $roles->whereNotIn($roles->qualifyColumn('name'), self::rolesReservados());
    }
}
