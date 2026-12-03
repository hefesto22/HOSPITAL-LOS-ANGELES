<?php

declare(strict_types=1);

use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoItem;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\MargenObjetivo;
use App\Models\Unidad;
use App\Services\ResumenDePrecios;
use Database\Seeders\CategoriasDelCatalogoSeeder;
use Database\Seeders\DescuentosLegalesSeeder;
use Database\Seeders\UnidadesSeeder;

/*
|--------------------------------------------------------------------------
| La pestaña «Productos» de la hoja del hospital (3-dic-2026)
|--------------------------------------------------------------------------
|
| `catalogo:medicamentos` carga las pestañas «Productos» y «Productos 2» por
| la misma puerta que los insumos (`CargaDeLaListaDeFarmacia`). Con 0 % en «Márgenes y recargos» el
| precio de la hoja es el de todos, al centavo (Mauricio: «precio exacto»),
| y el fentanilo de 0.05 MG/ML sale como dos productos: el frasco que se
| cobra por mililitro y la ampolla que solo se vende completa.
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

beforeEach(function (): void {
    test()->seed([
        CategoriasDelCatalogoSeeder::class,
        UnidadesSeeder::class,
        DescuentosLegalesSeeder::class,
    ]);

    MargenObjetivo::factory()->para(TipoItem::Medicamento)->cubriendo('0.0000')->create();

    Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['nombre' => 'FARMACIA']);

    config(['sihla.inventario.stock_infinito_al_crear' => true]);
});

function listaChicaDeMedicamentos(string ...$renglones): string
{
    $ruta = sys_get_temp_dir().'/lista-de-medicamentos-'.bin2hex(random_bytes(6)).'.txt';

    file_put_contents(
        $ruta,
        "# Producto|Se dispensa en|Precio por unidad|Envase 1|Trae|Precio|Envase 2|Trae|Precio|Envase 3|Trae|Precio|Categoría\n"
        .implode("\n", $renglones)."\n",
    );

    return $ruta;
}

function medicamentoDeLaLista(string $nombre): Item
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
function listasDelMedicamento(string $nombre): array
{
    $listas = [];

    foreach (app(ResumenDePrecios::class)->de(medicamentoDeLaLista($nombre), null, now())['formas'] as $forma) {
        $listas[ItemPresentacion::sinCerosDeMas($forma['contenido'] ?? '1')] = $forma['lista']->valor();
    }

    return $listas;
}

function seDespachaElMedicamentoEn(string $nombre): ?string
{
    $unidad = medicamentoDeLaLista($nombre)->unidadDispensacion;

    return $unidad instanceof Unidad ? $unidad->codigo : null;
}

it('🔴 carga las dos pestañas: 176 medicamentos exentos, con el precio exacto de la hoja', function (): void {
    test()->artisan('catalogo:medicamentos')
        ->expectsOutputToContain('176 medicamento(s) creados')
        ->expectsOutputToContain('AMIKACINA: trae los mismos números que AERO OM 40MG')
        ->assertSuccessful();

    $medicamentos = Item::query()->where('tipo', TipoItem::Medicamento->value)->get();

    expect($medicamentos)->toHaveCount(176)
        ->and($medicamentos->every(fn (Item $item): bool => $item->regimen_isv === RegimenIsv::Exento))->toBeTrue()
        ->and($medicamentos->every(fn (Item $item): bool => $item->tieneStockInfinito()))->toBeTrue()
        ->and($medicamentos->every(fn (Item $item): bool => str_starts_with($item->codigo, 'MED-')))->toBeTrue();

    // Con centavos y sin redondear: la tableta, el blíster y la caja como los escribió el hospital.
    expect(listasDelMedicamento('AERO OM 40MG'))->toEqual(['1' => '13.93', '10' => '139.30', '250' => '3482.42'])
        ->and(listasDelMedicamento('FUROSEMIDA-FS 40MG'))->toEqual(['1' => '9.00', '10' => '87.14', '30' => '261.43'])
        ->and(listasDelMedicamento('LACTULOSA 240ML'))->toEqual(['1' => '1422.15'])
        ->and(listasDelMedicamento('ALCOHOL CLINICO'))->toEqual(['1' => '1.50', '3785' => '516.52']);

    // El fentanilo: el frasco por mililitro, y la ampolla aparte, entera.
    expect(seDespachaElMedicamentoEn('FENTANILO 0.05MG/ML'))->toBe('ML')
        ->and(listasDelMedicamento('FENTANILO 0.05MG/ML'))->toEqual(['1' => '106.70', '10' => '1067.00'])
        ->and(seDespachaElMedicamentoEn('FENTANILO 0.05MG/ML AMPOLLA 10ML'))->toBe('AMP')
        ->and(listasDelMedicamento('FENTANILO 0.05MG/ML AMPOLLA 10ML'))->toEqual(['1' => '1980.00']);

    // «Productos 2»: la jeringa de enoxaparina y su caja de 2, al centavo.
    expect(listasDelMedicamento('ENOXAPARINA 40MG'))->toEqual(['1' => '806.61', '2' => '1613.22'])
        ->and(listasDelMedicamento('BADYKET 3500 U.I'))->toEqual(['1' => '1606.28', '2' => '3212.55'])
        ->and(listasDelMedicamento('YODO POVIDONE'))->toEqual(['1' => '1.50', '240' => '242.00']);

    // La AMIKACINA con los números del AERO OM 40MG se aparta; la de 500 MG entra.
    expect(Item::query()->where('nombre', 'AMIKACINA')->exists())->toBeFalse()
        ->and(listasDelMedicamento('AMIKACINA 500MG'))->toEqual(['1' => '99.00']);

    // Nombres corregidos.
    expect(Item::query()->where('nombre', 'ATORVASTATINA 40MG')->exists())->toBeTrue()
        ->and(Item::query()->where('nombre', 'PULMICORT 2ML')->exists())->toBeTrue()
        ->and(Item::query()->where('nombre', 'CLORHIDRATO DE LABETALOL 5MG/ML')->exists())->toBeTrue()
        ->and(Item::query()->where('nombre', 'ATORVASTAINA 40MG')->exists())->toBeFalse()
        ->and(Item::query()->where('nombre', 'ONDANSETRON 8MG')->exists())->toBeTrue()
        ->and(Item::query()->where('nombre', 'ENGERIX-B 10 PEDIATRICA')->exists())->toBeTrue();
})->note('89 + 87 renglones son 176 productos: el fentanilo de 0.05 MG/ML se separa en frasco y ampolla, y la AMIKACINA se aparta.');

it('🔴 si el renglón del fentanilo ya no trae la ampolla, no entra a medias', function (): void {
    $ruta = listaChicaDeMedicamentos(
        'FENTANILO 0.05MG/ML|MILILITRO|L 106.70|FRASCO|10|L 1,067.00|||||||MEDICAMENTOS',
        'PARACETAMOL|FRASCO|L 600.00||||||||||MEDICAMENTOS',
    );

    test()->artisan('catalogo:medicamentos', ['--archivo' => $ruta])
        ->expectsOutputToContain('1 medicamento(s) creados')
        ->expectsOutputToContain('la hoja ya no trae el envase AMPOLLA que se separa en FENTANILO 0.05MG/ML AMPOLLA 10ML')
        ->assertFailed();

    expect(Item::query()->where('nombre', 'like', 'FENTANILO%')->exists())->toBeFalse()
        ->and(listasDelMedicamento('PARACETAMOL'))->toEqual(['1' => '600.00']);
});

it('con --revisar dice qué crearía y no escribe nada', function (): void {
    $ruta = listaChicaDeMedicamentos('PARACETAMOL|FRASCO|L 600.00||||||||||MEDICAMENTOS');

    test()->artisan('catalogo:medicamentos', ['--archivo' => $ruta, '--revisar' => true])
        ->expectsOutputToContain('1 medicamento(s) se crearían')
        ->assertSuccessful();

    expect(Item::query()->where('nombre', 'PARACETAMOL')->exists())->toBeFalse();
});
