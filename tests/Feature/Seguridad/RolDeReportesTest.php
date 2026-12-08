<?php

declare(strict_types=1);

use App\Filament\Pages\ConsumoDeProductos;
use App\Filament\Pages\HonorariosPorMedico;
use App\Filament\Pages\ReporteDelMes;
use App\Models\User;
use App\Support\AlmacenesDelUsuario;
use App\Support\CatalogoDelRol;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| El rol «reportes»: se suma encima de otro (7-dic-2026)
|--------------------------------------------------------------------------
|
| La doctora pidió que Ruth Cruz, de caja, vea los reportes porque le
| ayuda con el cierre y las planillas. Las otras cajeras no. Se le suma el
| rol «reportes» a la persona, desde Usuarios.
|
| Lo que se prueba: que con el rol vea los tres reportes y sin él no; que
| el rol solo lea; y que sumarlo no le abra a nadie más catálogo ni más
| estantes de los que su rol de trabajo le da (`RolesQueSeSuman`).
|
| ⚠️ Los ayudantes tienen nombres propios: con `--parallel` dos iguales en
| archivos distintos chocan (§9.M5).
*/

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    test()->seed(RoleSeeder::class);

    /*
     * Los de los Resources los crea `shield:generate`, que en las pruebas
     * no corre: sin estos, la matriz no tiene qué darle a «reportes».
     */
    foreach (['ViewAny:Almacen', 'View:Almacen', 'ViewAny:Cargo', 'Create:Cargo'] as $permiso) {
        Permission::findOrCreate($permiso, 'web');
    }

    test()->seed(MatrizDePermisosSeeder::class);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

/**
 * @param list<string> $roles
 */
function conLosRolesDeReportes(array $roles): User
{
    /** @var User $usuario */
    $usuario = User::factory()->create(['is_active' => true]);
    $usuario->assignRole($roles);

    $usuario = $usuario->fresh() ?? $usuario;

    test()->actingAs($usuario);

    return $usuario;
}

it('🔴 la cajera con «reportes» ve los tres reportes; la cajera sola, ninguno', function (): void {
    conLosRolesDeReportes(['caja']);

    expect(ReporteDelMes::canAccess())->toBeFalse()
        ->and(HonorariosPorMedico::canAccess())->toBeFalse()
        ->and(ConsumoDeProductos::canAccess())->toBeFalse();

    conLosRolesDeReportes(['caja', 'reportes']);

    expect(ReporteDelMes::canAccess())->toBeTrue()
        ->and(HonorariosPorMedico::canAccess())->toBeTrue()
        ->and(ConsumoDeProductos::canAccess())->toBeTrue();
})->note('Mauricio, 7-dic-2026: la doctora pidió los reportes para Ruth Cruz, que le ayuda en caja y con el cierre de planillas. Las demás cajeras siguen sin verlos.');

it('«reportes» solo lee: ni carga, ni cobra, ni factura', function (): void {
    $rol = Role::query()->where('name', 'reportes')->where('guard_name', 'web')->firstOrFail();

    expect($rol->permissions()->pluck('name')->sort()->values()->all())->toBe([
        'View:HonorariosPorMedico',
        'View:ReporteDelMes',
        'ViewAny:Almacen',
        'ViewAny:Cargo',
    ]);
});

it('🔴 sumar «reportes» no le abre a laboratorio el catálogo ni los estantes', function (): void {
    $solo = conLosRolesDeReportes(['laboratorio']);
    $conReportes = conLosRolesDeReportes(['laboratorio', 'reportes']);

    expect(CatalogoDelRol::tiposQuePuedeCargar($conReportes))->toBe(CatalogoDelRol::tiposQuePuedeCargar($solo))
        ->and(CatalogoDelRol::tiposQuePuedeCargar($conReportes))->not->toBeNull()
        ->and(AlmacenesDelUsuario::tiposPermitidos($conReportes))->toBe(AlmacenesDelUsuario::tiposPermitidos($solo))
        ->and(AlmacenesDelUsuario::tiposPermitidos($conReportes))->not->toBeNull()
        ->and(AlmacenesDelUsuario::idsQueVe($conReportes))->toBe(AlmacenesDelUsuario::idsQueVe($solo))
        ->and(AlmacenesDelUsuario::idsQueVe($conReportes))->not->toBeNull();
})->note('«Gana el permiso más amplio»: un rol que no está en los mapas es un rol sin restricción. «reportes» no está porque no carga ni trabaja en un estante, y sin `RolesQueSeSuman` le dejaba al laboratorista cargar cualquier cosa.');
