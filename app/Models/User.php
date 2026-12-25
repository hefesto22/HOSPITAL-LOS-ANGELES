<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\QuienEditaFacturas;
use App\Traits\HasAuditFields;
use BezhanSalleh\FilamentShield\Support\Utils as ShieldUtils;
use BezhanSalleh\FilamentShield\Traits\HasPanelShield;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;
use stdClass;

/**
 * ⚠️ Sin estas anotaciones, `getKey()` y `$user->id` llegan como `mixed`
 * y cualquier `expect($algo)->toBe($user->getKey())` en un test rompe con
 * «Unable to resolve the template type TValue» — un error que parece de
 * Pest y es de acá.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string|null $turno
 */
class User extends Authenticatable implements FilamentUser
{
    use HasAuditFields;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasPanelShield;
    use HasRoles;
    use LogsActivity;
    use Notifiable;
    use SoftDeletes;

    /** @var list<string> */
    protected $fillable = [
        // Nullable a propósito: super_admin y direccion cruzan sedes y no
        // pertenecen a una sola (§9.L5). Los roles operativos sí la exigen,
        // y eso se valida en el formulario, no con un NOT NULL que dejaría
        // al sistema sin poder crear al primer administrador.
        'sede_id',
        'turno',
        'name',
        'email',
        'password',
        'phone',
        'avatar_url',
        'is_active',
        'last_login_at',
        'last_login_ip',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'is_active'         => 'boolean',
            'last_login_at'     => 'datetime',
        ];
    }

    /**
     * Bloquea el acceso al panel para usuarios inactivos o sin rol.
     *
     * ⚠️ Esto CAMBIÓ respecto de la plantilla Olympo, y el cambio importa.
     *
     * Antes exigía el rol `super_admin` o `panel_user`. En SIHLA eso deja
     * afuera a los once roles reales del §1.4: un `medico` o una `caja`
     * quedaban sin poder entrar, y el síntoma —pantalla de acceso denegado
     * después de un login correcto— parece un problema de permisos de
     * Filament y no lo es.
     *
     * SIHLA no tiene frontend público: es 100 % panel. Todo usuario con un
     * rol asignado pertenece al panel. La restricción real no es la puerta
     * de entrada, es lo que cada rol ve una vez adentro (§9.L5).
     *
     * Sin rol NO entra: un usuario recién creado al que nadie le asignó
     * función no debe ver nada, y eso sí sigue igual.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->hasRole(ShieldUtils::getSuperAdminName())) {
            return true;
        }

        return $this->roles()->exists();
    }

    /**
     * Configuración de Activity Log — solo cambios significativos.
     *
     * activitylog 5 renombró `dontSubmitEmptyLogs()` a `dontLogEmptyChanges()`.
     * La semántica es idéntica: no escribir una fila cuando se rastrean
     * atributos específicos y ninguno de ellos cambió realmente.
     */
    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'email', 'phone', 'is_active'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => "Usuario {$eventName}");
    }

    /**
     * Registra el último login exitoso.
     */
    public function recordLogin(string $ip): void
    {
        $this->update([
            'last_login_at' => now(),
            'last_login_ip' => $ip,
        ]);
    }

    // ─── Relaciones jerárquicas ───────────────────────────────

    /**
     * Usuarios creados directamente por este usuario.
     *
     * @return HasMany<User, $this>
     */
    public function createdUsers(): HasMany
    {
        return $this->hasMany(self::class, 'created_by');
    }

    /**
     * IDs de toda la rama descendente (hijos, nietos, bisnietos…).
     *
     * Implementado con CTE recursivo de PostgreSQL — UNA sola query
     * sin importar la profundidad del árbol. Reemplaza la versión
     * recursiva PHP que generaba N+1 (un query por cada usuario).
     *
     * Para árboles típicos de empresa (5-10 niveles, 100-1000 usuarios)
     * pasa de ~1000ms a ~5ms.
     *
     * @return array<int, int>
     */
    public function getDescendantIds(): array
    {
        $sql = <<<'SQL'
            WITH RECURSIVE descendientes AS (
                SELECT id
                FROM users
                WHERE created_by = ?
                  AND deleted_at IS NULL

                UNION ALL

                SELECT u.id
                FROM users u
                INNER JOIN descendientes d ON u.created_by = d.id
                WHERE u.deleted_at IS NULL
            )
            SELECT id FROM descendientes
        SQL;

        return array_map(
            static fn (stdClass $row): int => (int) $row->id, // @phpstan-ignore-line property.notFound
            DB::select($sql, [$this->id])
        );
    }

    /**
     * IDs visibles para este usuario: él mismo + descendientes.
     *
     * @return array<int, int>
     */
    public function getVisibleUserIds(): array
    {
        $rama = $this->getDescendantIds();

        if ($rama !== [] && ! QuienEditaFacturas::esSuperAdmin($this)) {
            $rama = array_values(array_diff($rama, self::idsDeLosReservados()));
        }

        return array_merge([$this->id], $rama);
    }

    /**
     * Los que solo ve el super administrador: el de soporte y el que
     * corrige facturas (24-dic-2026). Aunque alguien los tenga en su rama.
     *
     * @return list<int>
     */
    private static function idsDeLosReservados(): array
    {
        return array_values(self::query()
            ->withTrashed()
            ->whereHas('roles', fn (Builder $roles): Builder => $roles->whereIn('name', QuienEditaFacturas::rolesReservados()))
            ->pluck('id')
            ->all());
    }

    // ─── Scopes ───────────────────────────────────────────────

    /**
     * @param Builder<User> $query
     *
     * @return Builder<User>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * @param Builder<User> $query
     *
     * @return Builder<User>
     */
    public function scopeInactive(Builder $query): Builder
    {
        return $query->where('is_active', false);
    }

    /**
     * Filtra usuarios visibles según jerarquía.
     * Super admin ve todos; el resto solo su rama descendente.
     *
     * @param Builder<User> $query
     *
     * @return Builder<User>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->hasRole(ShieldUtils::getSuperAdminName())) {
            return $query;
        }

        return $query->whereIn('id', $user->getVisibleUserIds());
    }
}
