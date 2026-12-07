<?php

declare(strict_types=1);

use App\Domain\Enums\RubroDeDescuento;
use App\Filament\Pages\CuentasAbiertas;
use App\Models\Cuenta;
use App\Models\User;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| Los honorarios, bloqueados para caja (7-dic-2026)
|--------------------------------------------------------------------------
|
| La dirección: «que honorarios salga bloqueado para caja». Rebajar el
| honorario es rebajarle al médico. La cajera sigue rebajando farmacia y
| servicios; los honorarios los rebaja dirección.
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    test()->seed(RoleSeeder::class);

    foreach (['Cuenta', 'Cargo'] as $sujeto) {
        foreach (MatrizDePermisosSeeder::ACCIONES as $accion) {
            Permission::findOrCreate("{$accion}:{$sujeto}", 'web');
        }
    }

    test()->seed(MatrizDePermisosSeeder::class);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function quienRebajaHonorarios(string $rol): User
{
    /** @var User $usuario */
    $usuario = User::factory()->create(['is_active' => true]);
    $usuario->assignRole($rol);

    $usuario = $usuario->fresh() ?? $usuario;

    test()->actingAs($usuario);

    return $usuario;
}

it('🔴 caja rebaja la cuenta, pero los honorarios le salen bloqueados', function (): void {
    $cuenta = Cuenta::factory()->create();
    quienRebajaHonorarios('caja');

    $honorarios = app(CuentasAbiertas::class)->datosDelDescuento($cuenta, RubroDeDescuento::Honorarios);
    $servicios = app(CuentasAbiertas::class)->datosDelDescuento($cuenta, RubroDeDescuento::Servicios);

    expect(Gate::allows('update', $cuenta))->toBeTrue()
        ->and(Gate::allows('descontarHonorarios', $cuenta))->toBeFalse()
        ->and($honorarios['puede'])->toBeFalse()
        ->and($honorarios['ayuda'])->toContain('solo dirección')
        ->and($servicios['puede'])->toBeTrue();
})->note('Dirección, por Mauricio (7-dic-2026): «honorarios salga bloqueado para caja».');

it('direccion si rebaja los honorarios', function (): void {
    $cuenta = Cuenta::factory()->create();
    quienRebajaHonorarios('direccion');

    expect(Gate::allows('descontarHonorarios', $cuenta))->toBeTrue()
        ->and(app(CuentasAbiertas::class)->datosDelDescuento($cuenta, RubroDeDescuento::Honorarios)['puede'])->toBeTrue();
});
