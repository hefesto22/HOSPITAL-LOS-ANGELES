<?php

declare(strict_types=1);

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\CargoException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Domain\ValueObjects\LineaRecibida;
use App\Models\Almacen;
use App\Models\Cargo;
use App\Models\ConsumoDeCargo;
use App\Models\ConsumoDeServicio;
use App\Models\Cuenta;
use App\Models\Item;
use App\Models\Tarifario;
use App\Services\AnuladorDeCargo;
use App\Services\GastosDelServicio;
use App\Services\RegistradorDeCargo;
use App\Services\RegistradorDeRecepcion;
use App\Services\UbicadorDeProducto;
use Database\Seeders\CategoriasDelCatalogoSeeder;
use Database\Seeders\OxigenoSeeder;
use Database\Seeders\UnidadesSeeder;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| El oxígeno: una hora por flujo que se resta del tanque (2-dic-2026)
|--------------------------------------------------------------------------
|
| Mauricio: el oxígeno se cobra por HORA según el flujo, como en su sistema
| viejo, y «cada flujo se resta del mismo producto, los tanques». Cada flujo
| es un servicio que en «Qué gasta» dice cuántos litros saca del tanque por
| hora; sale del almacén donde está el oxígeno, no del laboratorio.
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

function elTanqueDeOxigeno(bool $infinito = true): Item
{
    return Item::factory()
        ->de(TipoItem::Insumo, CategoriaLegalDeDescuento::SinDescuentoLegal)
        ->create(['nombre' => 'OXIGENO MEDICO', 'se_almacena' => true, 'stock_infinito' => $infinito]);
}

function laHoraDeOxigenoA3(Item $tanque): Item
{
    $servicio = Item::factory()->create([
        'tipo'                      => TipoItem::Servicio,
        'regimen_isv'               => RegimenIsv::Exento,
        'categoria_legal_descuento' => CategoriaLegalDeDescuento::SinDescuentoLegal,
        'se_almacena'               => false,
        'nombre'                    => 'OXIGENO A 3 LITROS POR HORA',
    ]);

    Tarifario::factory()->delItem($servicio)->a('90.0000')->create();

    ConsumoDeServicio::query()->create(['item_id' => $servicio->id, 'insumo_id' => $tanque->id, 'cantidad' => '180']);

    return $servicio;
}

function cobrarHorasDeOxigeno(Cuenta $cuenta, Item $servicio, string $horas): Cargo
{
    $cargo = app(RegistradorDeCargo::class)->registrar($cuenta, new LineaDeCargo(
        item: $servicio,
        cantidad: Decimal::de($horas),
        claveIdempotencia: (string) Str::uuid(),
    ))->first();

    expect($cargo)->toBeInstanceOf(Cargo::class);

    /** @var Cargo $cargo */
    return $cargo->refresh();
}

function loQueGastoElCargo(Cargo $cargo): ?ConsumoDeCargo
{
    $gasto = ConsumoDeCargo::query()->deTodasLasSedes()->where('cargo_id', $cargo->id)->first();

    return $gasto instanceof ConsumoDeCargo ? $gasto : null;
}

it('🔴 la hora de oxígeno se resta del tanque, en el almacén donde está, y anularla deja de contar', function (): void {
    $cuenta = unaCuentaDeStockInfinito();
    $tanque = elTanqueDeOxigeno();

    Almacen::factory()->de(TipoAlmacen::BodegaCentral)->create(['sede_id' => $cuenta->sede_id, 'nombre' => 'BODEGA']);
    $farmacia = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['sede_id' => $cuenta->sede_id, 'nombre' => 'FARMACIA']);
    app(UbicadorDeProducto::class)->ubicar($tanque, $farmacia);

    $cargo = cobrarHorasDeOxigeno($cuenta, laHoraDeOxigenoA3($tanque), '2');
    $gasto = loQueGastoElCargo($cargo);

    expect($cargo->total)->toBe('180.00')
        ->and($gasto?->cantidad)->toBe('360.0000')
        ->and($gasto?->almacen_id)->toBe($farmacia->id)
        ->and($gasto?->sin_existencia)->toBeTrue()
        ->and($gasto?->movimiento_id)->toBeNull();

    app(AnuladorDeCargo::class)->anular($cargo, 'SE CARGO AL PACIENTE EQUIVOCADO');

    expect(loQueGastoElCargo($cargo)?->revertido_en)->not->toBeNull();
})->note('Dos horas a 3 L/min son 360 litros. En stock infinito solo se anotan: es lo que dice cuánto oxígeno se usó mientras no se cuenta. Sale de FARMACIA, donde está, aunque BODEGA sea el primer almacén de la sede.');

it('🔴 con existencia real descuenta del almacén donde hay, y si no alcanza no se carga', function (): void {
    $cuenta = unaCuentaDeStockInfinito();
    $tanque = elTanqueDeOxigeno(infinito: false);
    $farmacia = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['sede_id' => $cuenta->sede_id, 'nombre' => 'FARMACIA']);

    app(RegistradorDeRecepcion::class)->registrar(
        almacen: $farmacia,
        lineas: [new LineaRecibida(
            item: $tanque,
            presentacion: null,
            cantidadPresentacion: Decimal::de('500'),
            unidadesPorPresentacion: Decimal::de('1'),
            costoPorPresentacion: Decimal::de('1'),
            numeroLote: 'T-1',
            vencimiento: now()->addYear(),
        )],
    );

    $servicio = laHoraDeOxigenoA3($tanque->refresh());
    $gasto = loQueGastoElCargo(cobrarHorasDeOxigeno($cuenta, $servicio, '2'));

    expect($gasto?->movimiento_id)->not->toBeNull()
        ->and($gasto?->sin_existencia)->toBeFalse()
        ->and($gasto?->almacen_id)->toBe($farmacia->id)
        ->and(elSaldoDe($tanque, $farmacia))->toBe('140.0000')
        ->and(fn () => cobrarHorasDeOxigeno($cuenta, $servicio, '1'))->toThrow(CargoException::class, 'No alcanza')
        ->and(app(GastosDelServicio::class)->sinPruebasEntre([(int) $servicio->id], $cuenta->sede_id))
        ->toBe([(int) $servicio->id => 'No queda «OXIGENO MEDICO» en FARMACIA.']);
})->note('500 − 360 = 140 litros: una hora más (180) ya no alcanza. Es el mismo bloqueo que el examen sin pruebas; mientras el tanque esté en stock infinito no pasa.');

it('el seeder carga el tanque, los nueve flujos y el alto flujo, y se puede correr dos veces', function (): void {
    $this->seed([UnidadesSeeder::class, CategoriasDelCatalogoSeeder::class]);
    $this->seed(OxigenoSeeder::class);
    $this->seed(OxigenoSeeder::class);

    $tanque = Item::query()->where('nombre', 'OXIGENO MEDICO')->firstOrFail();
    $tres = Item::query()->where('nombre', 'OXIGENO A 3 LITROS POR HORA')->firstOrFail();
    $sesenta = Item::query()->where('nombre', 'OXIGENO A 60 LITROS POR HORA')->firstOrFail();
    $tanqueX5900 = $tanque->presentaciones()->first();

    expect(Item::query()->where('nombre', 'like', 'OXIGENO A %')->count())->toBe(9)
        ->and(Item::query()->where('nombre', 'USO DE OXIGENOTERAPIA DE ALTO FLUJO')->count())->toBe(1)
        ->and($tanque->tieneStockInfinito())->toBeTrue()
        ->and($tanqueX5900 === null ? null : Decimal::de($tanqueX5900->unidades_por_presentacion)->redondeado(0))->toBe('5900')
        ->and($tres->tipo)->toBe(TipoItem::Servicio)
        ->and((int) $tres->gasta()->value('insumo_id'))->toBe($tanque->id)
        ->and(Decimal::de((string) $tres->gasta()->value('cantidad'))->redondeado(0))->toBe('180')
        ->and(Decimal::de((string) $sesenta->gasta()->value('cantidad'))->redondeado(0))->toBe('3600')
        ->and(Tarifario::query()->where('item_id', $tres->id)->whereNull('convenio_id')->value('precio'))->toBe('90.0000');
})->note('El flujo × 60: el dial del flujómetro marca litros por minuto. Correrlo de nuevo no duplica nada ni pisa precios.');
