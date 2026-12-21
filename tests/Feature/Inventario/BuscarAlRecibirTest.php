<?php

declare(strict_types=1);

use App\Models\Item;
use App\Models\User;
use App\Services\SugerenciasParaRecibir;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| Buscar por nombre al recibir mercadería (21-dic-2026)
|--------------------------------------------------------------------------
|
| Mauricio: «acá no funciona al buscar por nombre, mejorémoslo más
| profesional». La lista sale mientras se escribe; esto prueba lo que le
| devuelve el servidor.
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

/**
 * @return array<string, mixed>
 */
function loQueSugiereAlRecibir(string $texto): array
{
    return app(SugerenciasParaRecibir::class)->buscar($texto);
}

/**
 * @param list<string> $areas
 */
function unProductoParaRecibir(string $nombre, array $areas = ['laboratorio']): Item
{
    $item = unMedicamentoDeStockInfinito(false);
    $item->nombre = $nombre;
    $item->manejan_inventario = $areas;
    $item->save();

    return $item->fresh() ?? $item;
}

it('🔴 con parte del nombre trae todos los que se llaman así, para elegir', function (): void {
    actingAsAdmin();

    $porta = unProductoParaRecibir('LAMINA PORTA OBJETOS');
    $cubre = unProductoParaRecibir('LAMINA CUBRE OBJETOS');

    $respuesta = loQueSugiereAlRecibir('lamin');

    /** @var list<array{id: int, codigo: string, hay: string}> $resultados */
    $resultados = $respuesta['resultados'];

    expect(array_column($resultados, 'id'))->toContain($porta->id, $cubre->id)
        ->and($respuesta['directo'])->toBeFalse()
        ->and(array_column($resultados, 'codigo'))->toContain($porta->codigo)
        ->and($resultados[0]['hay'])->toBe('Sin existencia');
})->note('Antes, «LAMIN» y esperar no mostraba nada, y con Enter y un solo resultado se agregaba sin preguntar.');

it('un código exacto va directo al escaneo, que sabe de qué envase es', function (): void {
    actingAsAdmin();

    $porta = unProductoParaRecibir('LAMINA PORTA OBJETOS');

    expect(loQueSugiereAlRecibir($porta->codigo)['directo'])->toBeTrue()
        ->and(loQueSugiereAlRecibir('LAMINA')['directo'])->toBeFalse();
});

it('con menos de dos letras no busca', function (): void {
    actingAsAdmin();

    unProductoParaRecibir('LAMINA PORTA OBJETOS');

    expect(loQueSugiereAlRecibir('L')['resultados'])->toBe([]);
});

it('🔴 laboratorio no ve lo que maneja farmacia, pero se le dice quién lo maneja', function (): void {
    /** @var User $laboratorista */
    $laboratorista = User::factory()->create(['is_active' => true]);
    $laboratorista->assignRole(Role::findOrCreate('laboratorio', 'web'));
    test()->actingAs($laboratorista->fresh() ?? $laboratorista);

    unProductoParaRecibir('ZETAJARABE DE FARMACIA', ['farmacia']);

    $respuesta = loQueSugiereAlRecibir('zetajarabe');

    expect($respuesta['resultados'])->toBe([])
        ->and($respuesta['de_otra_area'])->toContain('FARMACIA');
})->note('Sin el aviso, «no está» mandaría a crearlo otra vez en el catálogo.');
