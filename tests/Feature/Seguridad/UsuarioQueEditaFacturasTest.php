<?php

declare(strict_types=1);

use App\Filament\Resources\Facturas\FacturaResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Sede;
use App\Models\User;
use App\Services\AbridorDeTurnoDeCaja;
use App\Support\QuienEditaFacturas;
use Database\Seeders\EditorDeFacturasSeeder;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| EL USUARIO QUE EDITA FACTURAS (Mauricio, 24-dic-2026)
|--------------------------------------------------------------------------
|
| «Será el único, además de yo super admin, que pueda editar, y solo yo
| podré ver ese usuario en la lista de usuarios.»
|
| ⚠️ Ayudantes con nombre propio (§9.M5).
*/

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach (['Factura', 'User', 'Role', 'Cuenta'] as $sujeto) {
        foreach (MatrizDePermisosSeeder::ACCIONES as $accion) {
            Permission::findOrCreate("{$accion}:{$sujeto}", 'web');
        }
    }

    $this->seed(RoleSeeder::class);
    Sede::factory()->create();
    unUsuarioDeRol('super_admin');
    putenv('EDITOR_FACTURAS_PASSWORD=clave-de-la-prueba');
    $this->seed(EditorDeFacturasSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

afterEach(function (): void {
    putenv('EDITOR_FACTURAS_PASSWORD');
});

function unUsuarioDeRol(string $rol): User
{
    $usuario = User::factory()->create(['is_active' => true]);
    $usuario->assignRole($rol);

    return $usuario;
}

function elQueEditaFacturas(): User
{
    return User::query()->where('email', EditorDeFacturasSeeder::CORREO)->sole();
}

function elDeSoporteDelSistema(): User
{
    return User::query()->whereHas('roles', fn (Builder $roles): Builder => $roles->where('name', 'super_admin'))->sole();
}

it('se crea con su clave, su sede y solo ese rol, y correrlo otra vez no le pisa la clave', function (): void {
    expect(Hash::check('clave-de-la-prueba', elQueEditaFacturas()->password))->toBeTrue()
        ->and(elQueEditaFacturas()->getRoleNames()->all())->toBe([QuienEditaFacturas::ROL])
        ->and(elQueEditaFacturas()->getAttribute('sede_id'))->not->toBeNull()
        ->and(elQueEditaFacturas()->canAccessPanel(Filament::getPanel('admin')))->toBeTrue();

    elQueEditaFacturas()->update(['password' => 'la-que-puso-despues']);
    putenv('EDITOR_FACTURAS_PASSWORD=otra');
    $this->seed(EditorDeFacturasSeeder::class);

    expect(Hash::check('la-que-puso-despues', elQueEditaFacturas()->password))->toBeTrue()
        ->and(User::query()->where('email', EditorDeFacturasSeeder::CORREO)->count())->toBe(1);
});

it('sin clave no se crea', function (): void {
    elQueEditaFacturas()->forceDelete();
    putenv('EDITOR_FACTURAS_PASSWORD');

    expect(function (): void {
        test()->seed(EditorDeFacturasSeeder::class);
    })->toThrow(RuntimeException::class, 'Falta la contraseña');
});

it('🔴 editan solo el super admin y ese usuario, en todos los roles', function (): void {
    foreach (array_keys(RoleSeeder::ROLES) as $rol) {
        expect(QuienEditaFacturas::puede(unUsuarioDeRol($rol)))->toBe($rol === QuienEditaFacturas::ROL, $rol);
    }

    expect(QuienEditaFacturas::puede(elDeSoporteDelSistema()))->toBeTrue();
});

it('🔴 marcarle el permiso a dirección desde la pantalla de roles no le abre la edición', function (): void {
    Role::findByName('direccion', 'web')->givePermissionTo(QuienEditaFacturas::PERMISO);

    expect(QuienEditaFacturas::puede(unUsuarioDeRol('direccion')->refresh()))->toBeFalse();
});

it('ve las facturas y nada de usuarios, y no emite ni anula', function (): void {
    $this->actingAs(elQueEditaFacturas());

    expect(FacturaResource::canAccess())->toBeTrue()
        ->and(UserResource::canAccess())->toBeFalse()
        ->and(elQueEditaFacturas()->can('Create:Factura'))->toBeFalse()
        ->and(elQueEditaFacturas()->can('Update:Factura'))->toBeFalse()
        /* La diferencia que quede se cobra en la gaveta abierta; abrirla o cerrarla, no. */
        ->and(app(AbridorDeTurnoDeCaja::class)->operaCualquierTurno(elQueEditaFacturas()))->toBeTrue()
        ->and(elQueEditaFacturas()->can('Create:TurnoDeCaja'))->toBeFalse();
});

it('🔴 en la lista de usuarios lo ve solo el super admin, aunque esté en la rama de otro', function (): void {
    $angela = unUsuarioDeRol('direccion');
    $cajera = User::factory()->create(['created_by' => $angela->id]);
    elQueEditaFacturas()->forceFill(['created_by' => $angela->id])->save();

    $this->actingAs(elDeSoporteDelSistema());
    Livewire::test(ListUsers::class)->loadTable()->assertCanSeeTableRecords([elQueEditaFacturas(), $cajera]);

    $this->actingAs($angela);
    Livewire::test(ListUsers::class)
        ->loadTable()
        ->assertCanSeeTableRecords([$cajera])
        ->assertCanNotSeeTableRecords([elQueEditaFacturas()])
        ->filterTable('trashed', true)
        ->assertCanNotSeeTableRecords([elQueEditaFacturas()]);

    expect(UserResource::canView(elQueEditaFacturas()))->toBeFalse()
        ->and(UserResource::canEdit(elQueEditaFacturas()))->toBeFalse();
    $this->get(UserResource::getUrl('edit', ['record' => elQueEditaFacturas()]))->assertNotFound();
});

it('🔴 dirección no puede dar esos roles, ni a otro ni a ella misma', function (string $rol): void {
    $angela = unUsuarioDeRol('direccion');
    $this->actingAs($angela);
    $id = Role::findByName($rol, 'web')->getKey();

    Livewire::test(CreateUser::class)
        ->fillForm(['name' => 'OTRO', 'email' => 'otro@hospital.test', 'password' => 'Clave-larga-99', 'roles' => [$id]])
        ->call('create')
        ->assertHasFormErrors(['roles.0']);

    Livewire::test(EditUser::class, ['record' => $angela->getKey()])
        ->fillForm(['roles' => [$id]])
        ->call('save')
        ->assertHasFormErrors(['roles.0']);

    expect(User::query()->where('email', 'otro@hospital.test')->exists())->toBeFalse()
        ->and($angela->refresh()->getRoleNames()->all())->toBe(['direccion']);
})->with(['super_admin', 'editor_facturas']);

it('dirección sigue poniendo los roles del hospital', function (): void {
    $this->actingAs(unUsuarioDeRol('direccion'));

    Livewire::test(CreateUser::class)
        ->fillForm(['name' => 'CAJERA NUEVA', 'email' => 'nueva@hospital.test', 'password' => 'Clave-larga-99', 'roles' => [Role::findByName('caja', 'web')->getKey()]])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::query()->where('email', 'nueva@hospital.test')->sole()->getRoleNames()->all())->toBe(['caja']);
});
