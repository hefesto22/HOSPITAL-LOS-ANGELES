<?php

declare(strict_types=1);

namespace App\Policies;

use App\Domain\Enums\EstadoTurnoDeCaja;
use App\Domain\Enums\RevisionDelCierre;
use App\Models\TurnoDeCaja;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils as ShieldUtils;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Autorización del turno de caja.
 *
 * `create` es abrir el turno y `update` es cerrarlo con su arqueo. EN
 * QUÉ turno trabaja cada quien no lo decide el permiso: lo deciden
 * `AbridorDeTurnoDeCaja::puedeAbrir()` y `puedeOperar()` —quien es de
 * ese turno y la administración; quien lo abrió, por haberlo abierto,
 * ya no (31-oct-2026)—.
 *
 * 🔴 `php artisan shield:generate --all --option=permissions`. Nunca
 * `--all` a secas.
 */
class TurnoDeCajaPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:TurnoDeCaja');
    }

    public function view(AuthUser $authUser, TurnoDeCaja $turnoDeCaja): bool
    {
        return $authUser->can('View:TurnoDeCaja');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:TurnoDeCaja');
    }

    public function update(AuthUser $authUser, TurnoDeCaja $turnoDeCaja): bool
    {
        return $authUser->can('Update:TurnoDeCaja');
    }

    /**
     * Corregir el fondo con que se abrió (4-dic-2026): solo el super
     * administrador, que es quien Mauricio pidió que lo haga. En este
     * proyecto Shield no intercepta con `Gate::before`
     * (`define_via_gate => false`), así que se pregunta acá.
     */
    public function corregirFondo(AuthUser $authUser, TurnoDeCaja $turnoDeCaja): bool
    {
        /** @var User $authUser */
        return $authUser->hasRole(ShieldUtils::getSuperAdminName());
    }

    /**
     * Revisar los cortes y descargarlos en Excel (2-ene-2027): los roles
     * de `sihla.caja.revisan_cierres` y el super administrador.
     */
    public function revisar(AuthUser $authUser): bool
    {
        $roles = config('sihla.caja.revisan_cierres', []);
        $roles = is_array($roles) ? array_values(array_filter($roles, 'is_string')) : [];

        /** @var User $authUser */
        return $authUser->can('ViewAny:TurnoDeCaja')
            && $authUser->hasAnyRole([...$roles, ShieldUtils::getSuperAdminName()]);
    }

    /**
     * Corregir un corte que la administración marcó mal: quien lo cerró,
     * que es quien contó la plata. El super administrador también, para
     * cuando esa persona ya no está.
     */
    public function corregirCierre(AuthUser $authUser, TurnoDeCaja $turnoDeCaja): bool
    {
        if ($turnoDeCaja->estado !== EstadoTurnoDeCaja::Cerrado || $turnoDeCaja->revision !== RevisionDelCierre::Mal) {
            return false;
        }

        /** @var User $authUser */
        return $turnoDeCaja->cerrado_por === $authUser->id
            || $authUser->hasRole(ShieldUtils::getSuperAdminName());
    }

    /**
     * 🔴 Un arqueo no se borra. Es el papel que dice cuánto había en la
     * gaveta y quién lo contó.
     */
    public function delete(AuthUser $authUser, TurnoDeCaja $turnoDeCaja): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, TurnoDeCaja $turnoDeCaja): bool
    {
        return false;
    }

    public function forceDelete(AuthUser $authUser, TurnoDeCaja $turnoDeCaja): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function replicate(AuthUser $authUser, TurnoDeCaja $turnoDeCaja): bool
    {
        return false;
    }

    public function reorder(AuthUser $authUser): bool
    {
        return false;
    }
}
