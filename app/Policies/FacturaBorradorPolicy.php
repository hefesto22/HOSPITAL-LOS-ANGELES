<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Factura;
use App\Models\FacturaBorrador;
use App\Models\User;
use App\Support\PlazoDeBorradores;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Quién trabaja con borradores de factura, y hasta cuándo (ADR-0010).
 *
 * Todo pasa por `Editar:Factura` Y por el plazo: vencido, ningún rol
 * entra, tampoco por la URL.
 */
class FacturaBorradorPolicy
{
    use HandlesAuthorization;

    /**
     * El plazo no es un permiso: `EmisorDeBorrador` lo exige otra vez,
     * para la pestaña que quedó abierta desde antes de que venciera.
     */
    private function puede(AuthUser $authUser): bool
    {
        return PlazoDeBorradores::abierto() && $authUser->can('Editar:Factura');
    }

    public function viewAny(AuthUser $authUser): bool
    {
        return $this->puede($authUser);
    }

    public function view(AuthUser $authUser, FacturaBorrador $borrador): bool
    {
        return $this->puede($authUser);
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->puede($authUser);
    }

    public function update(AuthUser $authUser, FacturaBorrador $borrador): bool
    {
        return $this->puede($authUser);
    }

    /**
     * Emitir pide además lo de siempre: poder facturar —con su turno— y,
     * si hay una factura que anular, poder anularla.
     */
    public function emitir(User $authUser, FacturaBorrador $borrador): bool
    {
        $factura = $borrador->factura_id === null ? null : $borrador->factura;

        return $this->puede($authUser)
            && $authUser->can('create', Factura::class)
            && (! $factura instanceof Factura || ! $factura->estaViva() || $authUser->can('update', $factura));
    }

    public function delete(AuthUser $authUser, FacturaBorrador $borrador): bool
    {
        return $this->puede($authUser);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
