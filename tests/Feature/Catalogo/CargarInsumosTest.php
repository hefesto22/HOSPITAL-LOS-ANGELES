<?php

declare(strict_types=1);

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoItem;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\MargenObjetivo;
use App\Models\Tarifario;
use App\Models\UbicacionDeProducto;
use App\Models\Unidad;
use App\Services\ResumenDePrecios;
use Database\Seeders\CategoriasDelCatalogoSeeder;
use Database\Seeders\DescuentosLegalesSeeder;
use Database\Seeders\UnidadesSeeder;

/*
|--------------------------------------------------------------------------
| Los insumos de la lista del hospital (2-dic-2026)
|--------------------------------------------------------------------------
|
| Mauricio: «revisá la tabla, ya está todo con sus categorías,
| presentaciones y precios, y agreguémoslas al sistema».
|
| El precio de la hoja es el MÍNIMO —lo que paga la cuarta edad— y la
| lista sale de `mínimo ÷ 0.60` redondeada hacia arriba (L 0.05 debajo de
| L 10, L 0.50 debajo de L 100, L 1 de ahí para arriba). Los golden de
| abajo están sacados a mano de la hoja con esa regla.
|
| El comando se corre en producción, donde el hospital ya creó productos a
| mano: se prueba que `--revisar` no escriba, que lo que ya existe no se
| toque, que correrlo dos veces no duplique y que lo que está mal en la
| hoja se diga en vez de entrar a medias.
|
| ⚠️ Los ayudantes tienen nombres propios: con `--parallel` dos iguales en
| archivos distintos chocan (§9.M5).
*/

beforeEach(function (): void {
    test()->seed([
        CategoriasDelCatalogoSeeder::class,
        UnidadesSeeder::class,
        DescuentosLegalesSeeder::class,
    ]);

    MargenObjetivo::factory()->para(TipoItem::Insumo)->create([
        'recargo_envase' => '0.1000',
        'recargo_suelta' => '0.2500',
    ]);

    Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['nombre' => 'FARMACIA']);

    config(['sihla.inventario.stock_infinito_al_crear' => true]);
});

/**
 * Una lista chica con el mismo formato que la del hospital.
 */
function listaChicaDeInsumos(string ...$renglones): string
{
    $ruta = sys_get_temp_dir().'/lista-de-insumos-'.bin2hex(random_bytes(6)).'.txt';

    file_put_contents(
        $ruta,
        "# Producto|Se dispensa en|Precio por unidad|Envase 1|Trae|Precio|Envase 2|Trae|Precio|Envase 3|Trae|Precio|Categoría\n"
        .implode("\n", $renglones)."\n",
    );

    return $ruta;
}

function insumoDeLaLista(string $nombre): Item
{
    $item = Item::query()->vigentesEn(now())->where('nombre', $nombre)->first();

    expect($item)->toBeInstanceOf(Item::class, "No se creó {$nombre}");

    assert($item instanceof Item);

    return $item;
}

/**
 * La lista de hoy de cada forma, por lo que trae: «1» es la suelta.
 *
 * @return array<string, string>
 */
function listasDelInsumo(string $nombre): array
{
    $listas = [];

    foreach (app(ResumenDePrecios::class)->de(insumoDeLaLista($nombre), null, now())['formas'] as $forma) {
        $listas[ItemPresentacion::sinCerosDeMas($forma['contenido'] ?? '1')] = $forma['lista']->valor();
    }

    return $listas;
}

function seDespachaEn(string $nombre): ?string
{
    $unidad = insumoDeLaLista($nombre)->unidadDispensacion;

    return $unidad instanceof Unidad ? $unidad->codigo : null;
}

it('🔴 carga la lista entera: 301 insumos exentos, con sus formas de venta y el precio que pide la hoja', function (): void {
    test()->artisan('catalogo:insumos')
        ->expectsOutputToContain('301 insumo(s) creados')
        ->assertSuccessful();

    $insumos = Item::query()->where('tipo', TipoItem::Insumo->value)->get();

    expect($insumos)->toHaveCount(301)
        ->and($insumos->every(fn (Item $item): bool => $item->regimen_isv === RegimenIsv::Exento))->toBeTrue()
        ->and($insumos->every(
            fn (Item $item): bool => $item->categoria_legal_descuento === CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico,
        ))->toBeTrue()
        ->and($insumos->every(fn (Item $item): bool => $item->tieneStockInfinito()))->toBeTrue()
        ->and(UbicacionDeProducto::query()->abiertas()->count())->toBe(301);

    // Suelta con recargo y caja: cada forma, lo de la hoja ÷ 0.60.
    expect(listasDelInsumo('JERINGA 5CC'))->toEqual(['1' => '13.50', '100' => '495.00'])
        ->and(listasDelInsumo('HOJA DE BISTURI 10'))->toEqual(['1' => '6.70', '100' => '624.00'])
        ->and(listasDelInsumo('CATETER INTROCAN 14'))->toEqual(['1' => '84.50', '50' => '4217.00'])
        ->and(listasDelInsumo('SONDA FOLEY #6 DOBLE VIA'))->toEqual(['1' => '167.00']);

    // La suelta a L 3.34 cuando el paquete sale a L 3.344: recargo cero, y la lista igual da L 5.60.
    expect(listasDelInsumo('GANCHO UMBILICAL'))->toEqual(['1' => '5.60', '30' => '168.00']);

    // La única aguja que vino en MEDICAMENTOS va con las demás.
    $aguja = insumoDeLaLista('AGUJA 18G ROSADA');

    expect(listasDelInsumo('AGUJA 18G ROSADA'))->toEqual(['1' => '6.70', '100' => '202.00'])
        ->and($aguja->categoria?->nombre)->toBe('DESCARTABLES')
        ->and($aguja->codigo)->toStartWith('DES-');

    // Las medidas se dan vuelta: se despacha el centímetro y la yarda.
    expect(seDespachaEn('ESPARADRAPO DE TELA'))->toBe('CM')
        ->and(listasDelInsumo('ESPARADRAPO DE TELA'))->toEqual(['1' => '2.50', '1000' => '257.00', '4000' => '1027.00'])
        ->and(seDespachaEn('PAPEL MIXTO PARA ESTERILIZAR 15CMX200YDS'))->toBe('YARDA')
        ->and(listasDelInsumo('PAPEL MIXTO PARA ESTERILIZAR 15CMX200YDS'))->toEqual(['1' => '23.50', '200' => '4694.00']);

    /*
     * El algodón y la gasa: UN producto cada uno, despachado por unidad,
     * con el rollo de principal y cada forma a su precio de la hoja
     * (Mauricio, 2-dic-2026: «ambas son algodón, solo que tiene dos
     * presentaciones»). Lo que trae el rollo es el número acordado, no uno
     * medido.
     */
    expect(seDespachaEn('ALGODON'))->toBe('UND')
        ->and(listasDelInsumo('ALGODON'))->toEqual(['1' => '1.70', '286' => '477.00'])
        ->and(seDespachaEn('GASA HOSPITALARIA'))->toBe('UND')
        ->and(listasDelInsumo('GASA HOSPITALARIA'))->toEqual(['1' => '7.50', '10' => '75.00', '289' => '2164.00'])
        ->and(Item::query()->where('nombre', 'like', 'ALGODON EN %')->exists())->toBeFalse()
        ->and(Item::query()->where('nombre', 'like', 'GASA HOSPITALARIA EN %')->exists())->toBeFalse();

    // El cotonoide que venía a L 2.20 va a L 440 como sus vecinos: lista L 734, la cuarta edad paga L 440.40.
    expect(listasDelInsumo('COTONOIDE 1/2 X 1 1/2'))->toEqual(['1' => '734.00']);

    // Nombres corregidos.
    expect(Item::query()->where('nombre', 'AGUJA PARA ANESTESIA 27 SPINOCAN')->exists())->toBeTrue()
        ->and(Item::query()->where('nombre', 'AJUGA PARA ANESTESIA 27 SPINOCAN')->exists())->toBeFalse()
        ->and(Item::query()->where('nombre', 'CATETER CENTRAL ADULTO')->exists())->toBeTrue()
        ->and(Item::query()->where('nombre', 'STOCKINETTE DE 2 PULGADAS')->exists())->toBeTrue();
})->note('Los 301 renglones de la hoja son 301 productos: el algodón y la gasa son uno cada uno, con sus formas. Los precios están verificados a mano contra la hoja.');

it('🔴 con --revisar dice qué crearía y no escribe nada', function (): void {
    $ruta = listaChicaDeInsumos('JERINGA 5CC|UNIDAD|L 8.00|CAJA|100|L 297.00|||||||DESCARTABLES');

    $items = Item::query()->count();
    $tarifas = Tarifario::query()->count();

    test()->artisan('catalogo:insumos', ['--revisar' => true, '--archivo' => $ruta])
        ->expectsOutputToContain('1 insumo(s) se crearían')
        ->expectsOutputToContain('495.00')
        ->assertSuccessful();

    expect(Item::query()->count())->toBe($items)
        ->and(Tarifario::query()->count())->toBe($tarifas);
})->note('En producción se corre primero así: código, nombre y precios tal como quedarían.');

it('🔴 lo que ya existe con ese nombre no se toca, y correrlo otra vez no duplica', function (): void {
    $yaEstaba = Item::factory()
        ->de(TipoItem::Insumo, CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico)
        ->create(['codigo' => 'DES-0900', 'nombre' => 'JERINGA 5CC', 'se_almacena' => true]);

    Tarifario::factory()->delItem($yaEstaba)->a('20.0000')->create([
        'motivo'         => 'PRECIO PUESTO A MANO POR EL HOSPITAL.',
        'vigencia_desde' => now()->subDays(10)->toDateString(),
    ]);

    $ruta = listaChicaDeInsumos(
        'JERINGA 5CC|UNIDAD|L 8.00|CAJA|100|L 297.00|||||||DESCARTABLES',
        'SONDA FOLEY #6 DOBLE VIA|UNIDAD|L 100.00||||||||||DESCARTABLES',
    );

    test()->artisan('catalogo:insumos', ['--archivo' => $ruta])
        ->expectsOutputToContain('1 insumo(s) creados')
        ->expectsOutputToContain('DES-0900 JERINGA 5CC')
        ->assertSuccessful();

    expect(Tarifario::query()->where('item_id', $yaEstaba->id)->count())->toBe(1)
        ->and(ItemPresentacion::query()->where('item_id', $yaEstaba->id)->count())->toBe(0)
        ->and(listasDelInsumo('SONDA FOLEY #6 DOBLE VIA'))->toEqual(['1' => '167.00']);

    $items = Item::query()->count();
    $tarifas = Tarifario::query()->count();

    test()->artisan('catalogo:insumos', ['--archivo' => $ruta])
        ->expectsOutputToContain('0 insumo(s) creados')
        ->assertSuccessful();

    expect(Item::query()->count())->toBe($items)
        ->and(Tarifario::query()->count())->toBe($tarifas);
})->note('Busca por el nombre exacto. Lo que no entró la primera vez entra la segunda; lo que entró, no se repite.');

it('avisa lo que se parece a algo del catálogo, y lo crea igual', function (): void {
    Item::factory()
        ->de(TipoItem::Insumo, CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico)
        ->create(['codigo' => 'DES-0901', 'nombre' => 'JERINGA DE 5CC', 'se_almacena' => true]);

    $ruta = listaChicaDeInsumos('JERINGA 5CC|UNIDAD|L 8.00|CAJA|100|L 297.00|||||||DESCARTABLES');

    test()->artisan('catalogo:insumos', ['--archivo' => $ruta])
        ->expectsOutputToContain('1 insumo(s) creados')
        ->expectsOutputToContain('se parecen a algo que ya está en el catálogo')
        ->expectsOutputToContain('DES-0901 JERINGA DE 5CC')
        ->assertSuccessful();

    expect(Item::query()->where('nombre', 'JERINGA 5CC')->exists())->toBeTrue();
})->note('El duplicado con otra grafía solo lo reconoce una persona: por eso se avisa y no se decide solo.');

it('uno retirado con el mismo nombre no lo frena: se crea el nuevo y se avisa como parecido', function (): void {
    $retirado = Item::factory()
        ->de(TipoItem::Insumo, CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico)
        ->vigenteEntre(now()->subYear()->toDateString(), now()->subDay()->toDateString())
        ->create(['codigo' => 'DES-0902', 'nombre' => 'JERINGA 5CC', 'se_almacena' => true]);

    $ruta = listaChicaDeInsumos('JERINGA 5CC|UNIDAD|L 8.00|CAJA|100|L 297.00|||||||DESCARTABLES');

    test()->artisan('catalogo:insumos', ['--archivo' => $ruta])
        ->expectsOutputToContain('1 insumo(s) creados')
        ->expectsOutputToContain('DES-0902 JERINGA 5CC')
        ->assertSuccessful();

    expect(Item::query()->where('nombre', 'JERINGA 5CC')->count())->toBe(2)
        ->and($retirado->fresh()?->vigencia_hasta?->toDateString())->toBe(now()->subDay()->toDateString())
        ->and(listasDelInsumo('JERINGA 5CC'))->toEqual(['1' => '13.50', '100' => '495.00']);
})->note('Retirado quiere decir que ya no se ofrece, y la lista dice que sí: el viejo se queda explicando su historial.');

it('🔴 lo que la hoja trae mal no entra y se dice por qué; lo demás sí', function (): void {
    $ruta = listaChicaDeInsumos(
        'GASA DE PRUEBA|ROLLO|L 100.00|UNIDAD|1|L 4.50|||||||DESCARTABLES',
        'TIJERA DE PRUEBA|UNIDAD|L 50.00||||||||||CATEGORIA QUE NO EXISTE',
        'GUANTE DE PRUEBA|PAR|L 10.00|PAQUETE|10|L 80.00|BOLSA|50|L 300.00|CAJA|100|L 500.00|DESCARTABLES',
        'RENGLON|CORTO',
        'SONDA FOLEY #6 DOBLE VIA|UNIDAD|L 100.00||||||||||DESCARTABLES',
    );

    test()->artisan('catalogo:insumos', ['--archivo' => $ruta])
        ->expectsOutputToContain('1 insumo(s) creados')
        ->expectsOutputToContain('4 no se cargaron')
        ->expectsOutputToContain('GASA DE PRUEBA: el envase UNIDAD dice que trae «1»')
        ->expectsOutputToContain('«CATEGORIA QUE NO EXISTE» no está entre las de farmacia')
        ->expectsOutputToContain('GUANTE DE PRUEBA: Los envases chicos no guardan la misma proporción')
        ->expectsOutputToContain('trae 2 columnas y deberían ser 13')
        ->assertFailed();

    expect(Item::query()->where('nombre', 'SONDA FOLEY #6 DOBLE VIA')->exists())->toBeTrue()
        ->and(Item::query()->whereIn('nombre', ['GASA DE PRUEBA', 'TIJERA DE PRUEBA', 'GUANTE DE PRUEBA'])->exists())->toBeFalse();
})->note('El guante: el paquete sale a L 8 el par y la bolsa a L 6 contra L 5 de la caja, y la ficha lleva un solo recargo de envase.');

it('🔴 el algodón entra como UN producto con su rollo; un renglón al que le falta una forma no entra a medias', function (): void {
    $ruta = listaChicaDeInsumos(
        'ALGODON EN ROLLO|UNIDAD|L 1.00|ROLLO|1|L 286.00|||||||DESCARTABLES',
        'GASA HOSPITALARIA|ROLLO|L 1,298.00|UNIDAD|1|L 4.50|||||||DESCARTABLES',
    );

    test()->artisan('catalogo:insumos', ['--archivo' => $ruta])
        ->expectsOutputToContain('1 insumo(s) creados')
        ->expectsOutputToContain('GASA HOSPITALARIA: la hoja no trae PAQUETE en el renglón de GASA HOSPITALARIA.')
        ->assertFailed();

    $algodon = insumoDeLaLista('ALGODON');
    $rollo = ItemPresentacion::query()->where('item_id', $algodon->id)->sole();

    expect(listasDelInsumo('ALGODON'))->toEqual(['1' => '1.70', '286' => '477.00'])
        ->and($rollo->es_predeterminada)->toBeTrue()
        ->and(Item::query()->where('nombre', 'GASA HOSPITALARIA')->exists())->toBeFalse();
})->note('Mauricio, 2-dic-2026: «ambas son algodón, solo que tiene dos presentaciones, rollo y bolita». El rollo trae 286 bolitas por acuerdo: lo que vale en bolitas de L 1.');
