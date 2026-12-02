<?php

declare(strict_types=1);

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\MagnitudDeMedida;
use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\CargoException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\FlujoPorHoras;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Domain\ValueObjects\LineaRecibida;
use App\Domain\ValueObjects\RenglonDeCuenta;
use App\Models\Almacen;
use App\Models\Cargo;
use App\Models\Cuenta;
use App\Models\Item;
use App\Models\Tarifario;
use App\Models\Unidad;
use App\Services\AnuladorDeCargo;
use App\Services\RegistradorDeCargo;
use App\Services\RegistradorDeRecepcion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| El oxígeno se cobra por flujo × horas (2-dic-2026)
|--------------------------------------------------------------------------
|
| Mauricio: «hay 10 tanques… a un paciente se le ingresa 1 litro por hora
| y a otro 10 litros por hora, así que se cobra en base a la cantidad de
| litros que usa». Y aclaró que es por HORA, no por minuto, y que los
| tanques se compran en esa misma medida.
|
| Lo que se despacha en LITRO pide flujo y horas; la cantidad es su
| producto y el renglón se lee «1 L/h × 24 h». El cargo guarda los dos
| números (`cargos.flujo`, `cargos.horas`), con CHECK y dentro de la tupla
| inmutable del trigger.
*/

function elOxigenoMedicinal(bool $infinito = true): Item
{
    $litro = Unidad::query()->firstOrCreate(
        ['codigo' => Unidad::LITRO],
        [
            'nombre'           => 'LITRO',
            'simbolo'          => 'L',
            'magnitud'         => MagnitudDeMedida::Volumen,
            'permite_fraccion' => true,
            'contiene_envases' => false,
        ],
    );

    $item = Item::factory()
        ->de(TipoItem::Insumo, CategoriaLegalDeDescuento::SinDescuentoLegal)
        ->create([
            'nombre'                 => 'OXIGENO MEDICINAL',
            'se_almacena'            => true,
            'stock_infinito'         => $infinito,
            'unidad_dispensacion_id' => $litro->id,
        ]);

    Tarifario::factory()->delItem($item)->a('10.0000')->create();

    return $item;
}

/**
 * @param numeric-string $flujo
 * @param numeric-string $horas
 */
function ponerleOxigeno(Cuenta $cuenta, Item $oxigeno, string $flujo, string $horas): Cargo
{
    $medido = new FlujoPorHoras(Decimal::de($flujo), Decimal::de($horas));

    return app(RegistradorDeCargo::class)->registrar($cuenta, new LineaDeCargo(
        item: $oxigeno,
        cantidad: $medido->cantidad(),
        claveIdempotencia: (string) Str::uuid(),
        porFlujo: $medido,
    ))->firstOrFail()->refresh();
}

it('🔴 se cobra flujo × horas y el cargo recuerda cómo se midió', function (): void {
    $cuenta = unaCuentaDeStockInfinito();
    $oxigeno = elOxigenoMedicinal();

    $cargo = ponerleOxigeno($cuenta, $oxigeno, '1', '24');

    expect($cargo->cantidad)->toBe('24.0000')
        ->and($cargo->flujo)->toBe('1.0000')
        ->and($cargo->horas)->toBe('24.0000')
        ->and($cargo->total)->toBe('240.00')
        ->and($cargo->movimiento_id)->toBeNull()
        ->and($cargo->comoSeMidio()?->comoSeLee())->toBe('1 L/h × 24 h');
})->note('La cantidad son los litros que se cobran y que suma el reporte de consumo; el flujo y las horas son el porqué de ese número.');

it('se cobra por flujo lo que se despacha en litro, y nada más', function (): void {
    expect(elOxigenoMedicinal()->seCobraPorFlujo())->toBeTrue()
        ->and(unMedicamentoDeStockInfinito()->seCobraPorFlujo())->toBeFalse()
        ->and(unServicioDe('100.0000')->seCobraPorFlujo())->toBeFalse();
})->note('La regla sale de la ficha («Se dispensa en: LITRO»), no de una lista de productos (§1.1).');

it('la cuenta del flujo se hace en un solo lugar y se lee sin ceros de más', function (): void {
    $medido = new FlujoPorHoras(Decimal::de('1.5'), Decimal::de('2.25'));

    expect($medido->cantidad()->redondeado(4))->toBe('3.3750')
        ->and($medido->comoSeLee())->toBe('1.5 L/h × 2.25 h');
});

it('cero litros por hora o cero horas no es un cargo, y una línea no pide horas negativas', function (): void {
    $oxigeno = elOxigenoMedicinal();

    expect(fn () => new FlujoPorHoras(Decimal::de('0'), Decimal::de('8')))->toThrow(CargoException::class)
        ->and(fn () => new FlujoPorHoras(Decimal::de('2'), Decimal::de('0.00001')))->toThrow(CargoException::class)
        ->and(fn () => new LineaDeCargo(
            item: $oxigeno,
            cantidad: Decimal::de('16'),
            claveIdempotencia: (string) Str::uuid(),
            porFlujo: new FlujoPorHoras(Decimal::de('2'), Decimal::de('-8')),
        ))->toThrow(CargoException::class);
})->note('0.00001 h pasa un «> 0» a escala 12 y se guardaría como cero: se mide a los cuatro decimales de la columna.');

it('🔴 el mismo flujo suma las horas en un renglón; otro flujo abre otro', function (): void {
    $cuenta = unaCuentaDeStockInfinito();
    $oxigeno = elOxigenoMedicinal();

    ponerleOxigeno($cuenta, $oxigeno, '2', '8');
    ponerleOxigeno($cuenta, $oxigeno, '10', '2');
    ponerleOxigeno($cuenta, $oxigeno, '2', '8');

    $renglones = $cuenta->renglonesVivos()
        ->keyBy(fn (RenglonDeCuenta $renglon): string => (string) $renglon->comoSeMidio);

    expect($renglones)->toHaveCount(2)
        ->and($renglones->get('2 L/h × 16 h')?->cantidad->redondeado(0))->toBe('32')
        ->and($renglones->get('2 L/h × 16 h')?->cuantasEntregas())->toBe(2)
        ->and($renglones->get('10 L/h × 2 h')?->cantidad->redondeado(0))->toBe('20');
})->note('Ocho horas a 2 L/h y dos a 10 L/h en un solo renglón de 52 litros no se podrían explicar al paciente.');

it('🔴 quitarlo niega las horas y deja el flujo: el par suma cero', function (): void {
    $cuenta = unaCuentaDeStockInfinito();
    $cargo = ponerleOxigeno($cuenta, elOxigenoMedicinal(), '2', '8');

    $reversa = app(AnuladorDeCargo::class)->anular($cargo, 'SE CARGO AL PACIENTE EQUIVOCADO')->refresh();

    expect($reversa->flujo)->toBe('2.0000')
        ->and($reversa->horas)->toBe('-8.0000')
        ->and($reversa->cantidad)->toBe('-16.0000')
        ->and($cuenta->refresh()->renglonesVivos())->toBeEmpty();
})->note('Igual que los envases: sin las horas, la reversa traería el flujo solo y el CHECK `cargos_flujo_completo` la rechazaría en la cara de quien cobra.');

it('🔴 si sale de dos lotes, cada fila lleva su parte de las horas y suman lo que se dijo', function (): void {
    $cuenta = unaCuentaDeStockInfinito();
    $oxigeno = elOxigenoMedicinal(infinito: false);
    $estante = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create();

    app(RegistradorDeRecepcion::class)->registrar(
        almacen: $estante,
        lineas: [
            new LineaRecibida(
                item: $oxigeno,
                presentacion: null,
                cantidadPresentacion: Decimal::de('10'),
                unidadesPorPresentacion: Decimal::de('1'),
                costoPorPresentacion: Decimal::de('5'),
                numeroLote: 'T-1',
                vencimiento: now()->addMonth(),
            ),
            new LineaRecibida(
                item: $oxigeno,
                presentacion: null,
                cantidadPresentacion: Decimal::de('10'),
                unidadesPorPresentacion: Decimal::de('1'),
                costoPorPresentacion: Decimal::de('5'),
                numeroLote: 'T-2',
                vencimiento: now()->addYear(),
            ),
        ],
    );

    /* 15 litros: 10 del lote que vence antes y 5 del otro. */
    $medido = new FlujoPorHoras(Decimal::de('3'), Decimal::de('5'));

    $cargos = app(RegistradorDeCargo::class)->registrar($cuenta, new LineaDeCargo(
        item: $oxigeno->refresh(),
        cantidad: $medido->cantidad(),
        claveIdempotencia: (string) Str::uuid(),
        almacen: $estante,
        porFlujo: $medido,
    ))->map(fn (Cargo $cargo): Cargo => $cargo->refresh());

    expect($cargos)->toHaveCount(2)
        ->and($cargos->pluck('flujo')->all())->toBe(['3.0000', '3.0000'])
        ->and($cargos->pluck('horas')->all())->toBe(['3.3333', '1.6667'])
        ->and($cargos->pluck('cantidad')->all())->toBe(['10.0000', '5.0000']);
})->note('El residuo del redondeo va a la última fila, como los envases: 3.3333 + 1.6667 = 5 horas exactas.');

it('🔴 la factura dice cómo se midió', function (): void {
    $cuenta = unaCuentaDeStockInfinito();
    ponerleOxigeno($cuenta, elOxigenoMedicinal(), '1', '24');

    /*
     * `refresh()`: el ayudante abona `$cuenta->total`, y el objeto en
     * memoria sigue con el total de antes del cargo (L 0.00).
     */
    $linea = facturarLaCuentaDeHonorarios($cuenta->refresh())->detalle()->firstOrFail();

    expect($linea->descripcion)->toBe('OXIGENO MEDICINAL · 1 L/h × 24 h')
        ->and(Decimal::de($linea->cantidad)->redondeado(0))->toBe('24')
        ->and(Decimal::de($linea->precio_unitario)->redondeado(2))->toBe('10.00');
})->note('24 × L 10 = L 240: la multiplicación del papel se puede rehacer a mano con lo que el papel dice.');

it('🔴 el flujo de un cargo asentado no se edita', function (): void {
    $cargo = ponerleOxigeno(unaCuentaDeStockInfinito(), elOxigenoMedicinal(), '2', '8');

    expect(fn () => DB::table('cargos')->where('id', $cargo->id)->update(['flujo' => '3.0000']))
        ->toThrow(QueryException::class, 'ya está asentado');
})->note('El flujo y las horas están en la tupla del trigger `cargos_append_only`: cómo se midió es parte del snapshot (§9.0.3).');

it('🔴 la base rechaza un flujo a medias o en cero', function (?string $flujo, ?string $horas, string $restriccion): void {
    $cargo = ponerleOxigeno(unaCuentaDeStockInfinito(), elOxigenoMedicinal(), '2', '8');

    /** @var array<string, mixed> $fila */
    $fila = (array) DB::table('cargos')->where('id', $cargo->id)->first();
    unset($fila['id']);

    expect(fn () => DB::table('cargos')->insert(array_merge($fila, [
        'flujo'              => $flujo,
        'horas'              => $horas,
        'clave_idempotencia' => (string) Str::uuid(),
    ])))->toThrow(QueryException::class, $restriccion);
})->with([
    'flujo sin horas' => ['2.0000', null, 'cargos_flujo_completo'],
    'flujo en cero'   => ['0.0000', '8.0000', 'cargos_flujo_positivo'],
    'horas en cero'   => ['2.0000', '0.0000', 'cargos_horas_no_cero'],
])->note('§9.C4: los CHECK se prueban con `DB::table()`, sin pasar por el modelo.');
