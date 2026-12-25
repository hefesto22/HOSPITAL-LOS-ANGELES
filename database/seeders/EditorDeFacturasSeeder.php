<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Sede;
use App\Models\User;
use App\Support\QuienEditaFacturas;
use BezhanSalleh\FilamentShield\Support\Utils as ShieldUtils;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * El usuario que edita facturas de seguro (Mauricio, 24-dic-2026): el
 * único además del super administrador, y el único que lo ve en la lista
 * de usuarios es él.
 *
 * Aplica primero los roles y la matriz —de ahí sale que dirección ya no
 * edite— y después crea el usuario:
 *
 *     EDITOR_FACTURAS_PASSWORD=… php artisan db:seed --class=EditorDeFacturasSeeder --force
 *
 * La contraseña va en el comando y no acá: este archivo está en el repo.
 * Se escribe SOLO al crearlo; si después se cambia en Usuarios, correr
 * esto de nuevo no la pisa. Para reponerla:
 * `EDITOR_FACTURAS_FORZAR_PASSWORD=true`.
 *
 * NO está en `DatabaseSeeder`: se corre a mano.
 */
class EditorDeFacturasSeeder extends Seeder
{
    public const string CORREO = 'facturas@hospilosangeles.com';

    public const string NOMBRE = 'EDICION DE FACTURAS';

    public function run(): void
    {
        $this->call([RoleSeeder::class, MatrizDePermisosSeeder::class]);

        $usuario = User::withTrashed()->firstWhere('email', self::CORREO) ?? new User;
        $esNuevo = ! $usuario->exists;
        $contrasena = (string) env('EDITOR_FACTURAS_PASSWORD', '');

        if ($esNuevo && $contrasena === '') {
            throw new RuntimeException('Falta la contraseña: poné EDITOR_FACTURAS_PASSWORD=… delante del comando.');
        }

        $usuario->fill([
            'name'      => self::NOMBRE,
            'email'     => self::CORREO,
            'sede_id'   => Sede::query()->orderBy('id')->value('id'),
            'is_active' => true,

            /* De soporte: así no cae en la rama de nadie del hospital. */
            'created_by' => User::query()
                ->whereHas('roles', fn ($roles) => $roles->where('name', ShieldUtils::getSuperAdminName()))
                ->orderBy('id')
                ->value('id'),
        ]);

        // Fuera del `fill`: no están en `$fillable`.
        $usuario->setAttribute('email_verified_at', $usuario->getAttribute('email_verified_at') ?? now());
        $usuario->setAttribute('deleted_at', null);

        if ($contrasena !== '' && ($esNuevo || (bool) env('EDITOR_FACTURAS_FORZAR_PASSWORD', false))) {
            $usuario->setAttribute('password', Hash::make($contrasena));
        }

        $usuario->save();
        $usuario->syncRoles([QuienEditaFacturas::ROL]);

        $this->command?->info(($esNuevo ? '✓ Creado ' : '✓ Al día ').self::NOMBRE.' <'.self::CORREO.'>');
    }
}
