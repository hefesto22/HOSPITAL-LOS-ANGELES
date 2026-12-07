<?php

declare(strict_types=1);

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\RangoEdad;
use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\MargenNoFijableException;
use App\Domain\ValueObjects\Decimal;
use App\Jobs\AjustarPreciosAlDescuentoPorEdad;
use App\Models\Almacen;
use App\Models\CategoriaItem;
use App\Models\Item;
use App\Models\MargenObjetivo;
use App\Models\Tarifario;
use App\Models\Unidad;
use App\Services\FijadorDeMargenObjetivo;
use App\Services\PoliticaDeDescuentoComercial;
use App\Services\ReajustadorDePrecios;
use App\Services\RedondeoDePrecio;
use App\Services\RegistradorDeProducto;
use App\Services\ResumenDePrecios;
use Carbon\CarbonInterface;
use Database\Seeders\CategoriasDelCatalogoSeeder;
use Database\Seeders\DescuentosLegalesSeeder;
use Database\Seeders\UnidadesSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| El descuento de ley dentro del precio (2-dic-2026)
|--------------------------------------------------------------------------
|
| La doctora: «descuento real para la tercera y la cuarta edad».
| Mauricio: «que se configure: si es 0, son precios y descuentos reales;
| si es otro número, ahí cambian los precios, y los descuentos de farmacia
| cambian en consecuencia».
|
| Golden de la hoja: JERINGA 5CC, L 8.00 la unidad y L 297.00 la caja de
| 100. Medicamentos y material: tercera edad 25 %, cuarta 40 %.
|
|   cubre            suelta   cuarta paga   caja      cuarta paga
|   todo el de ley   13.50       8.10       495.00      297.00
|   20 %             10.00       6.00       372.00      223.20
|   0 %               8.00       4.80       297.00      178.20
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

    Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['nombre' => 'FARMACIA']);

    config(['sihla.inventario.stock_infinito_al_crear' => true]);
});

function margenDelCubre(?string $cubre, TipoItem $tipo = TipoItem::Insumo): void
{
    MargenObjetivo::factory()->para($tipo)->cubriendo($cubre)->create();
}

function jeringaDelCubre(string $nombre = 'JERINGA 5CC', string $suelta = '8.00', string $caja = '297.00'): Item
{
    $unidad = fn (string $codigo): Unidad => Unidad::query()->where('codigo', $codigo)->firstOrFail();

    return app(RegistradorDeProducto::class)->registrar(
        atributos: [
            'nombre'                 => $nombre,
            'tipo'                   => TipoItem::Insumo,
            'categoria_id'           => CategoriaItem::query()->where('codigo', 'DES')->firstOrFail()->id,
            'unidad_dispensacion_id' => $unidad('UND')->id,
            'stock_infinito'         => true,
        ],
        formas: [[
            'unidad_id'                 => $unidad('CAJA')->id,
            'unidades_por_presentacion' => '100',
            'principal'                 => false,
            'minimo'                    => Decimal::de($caja),
        ]],
        sueltaPrincipal: false,
        minimoSuelto: Decimal::de($suelta),
        lugares: null,
        motivo: 'PRECIO DEL ALTA DEL PRODUCTO',
    )['producto'];
}

/**
 * «suelta» y «caja»: la lista y lo que paga cada edad con descuento de
 * ley, en el orden tercera, cuarta.
 *
 * Claves con letras y no «1» y «100»: PHP convierte una clave numérica
 * en entero, y el analizador ya no la encuentra en un `array<string, …>`.
 *
 * @return array<string, array{lista: string, porEdad: list<string>}>
 */
function preciosDelCubre(Item $item, ?CarbonInterface $dia = null): array
{
    $precios = [];

    foreach (app(ResumenDePrecios::class)->de($item, null, $dia ?? now())['formas'] as $forma) {
        $precios[$forma['contenido'] === null ? 'suelta' : 'caja'] = [
            'lista'   => $forma['lista']->valor(),
            'porEdad' => array_map(fn (array $edad): string => $edad['paga']->valor(), $forma['porEdad']),
        ];
    }

    return $precios;
}

// ── El precio ───────────────────────────────────────────────────────────

it('vacío es todo el de ley: la cuarta edad paga lo escrito, como siempre', function (): void {
    margenDelCubre(null);

    $precios = preciosDelCubre(jeringaDelCubre());

    expect($precios['suelta']['lista'])->toBe('13.50')
        ->and($precios['suelta']['porEdad'][1])->toBe('8.10')
        ->and($precios['caja']['lista'])->toBe('495.00')
        ->and($precios['caja']['porEdad'][1])->toBe('297.00');
})->note('Es lo que había antes del 2-dic-2026, y lo que reciben las filas que ya existían: la migración no cambia ningún precio.');

it('🔴 con 0 % lo escrito es el precio de todos y el descuento de ley es real', function (): void {
    margenDelCubre('0.0000');

    $precios = preciosDelCubre(jeringaDelCubre());

    expect($precios['suelta'])->toBe(['lista' => '8.00', 'porEdad' => ['6.00', '4.80']])
        ->and($precios['caja'])->toBe(['lista' => '297.00', 'porEdad' => ['222.75', '178.20']]);
})->note('La doctora: «descuento real para la tercera y la cuarta edad». L 8.00 − 25 % = 6.00; − 40 % = 4.80.');

it('con 20 % el precio sube lo justo para esa parte, y el resto es descuento real', function (): void {
    margenDelCubre('0.2000');

    $precios = preciosDelCubre(jeringaDelCubre());

    expect($precios['suelta'])->toBe(['lista' => '10.00', 'porEdad' => ['7.50', '6.00']])
        ->and($precios['caja'])->toBe(['lista' => '372.00', 'porEdad' => ['279.00', '223.20']]);
})->note('8.00 ÷ 0.80 = 10.00. La caja: 297 ÷ 0.80 = 371.25, que de L 100 para arriba sube al lempira: 372.');

it('🔴 con 0 % lo escrito sale exacto, sin el centavo de más del recargo guardado con cuatro decimales', function (): void {
    margenDelCubre('0.0000');

    $precios = preciosDelCubre(jeringaDelCubre('AGUJA 18G ROSADA', '4.00', '121.00'));

    expect($precios['suelta']['lista'])->toBe('4.00')
        ->and($precios['caja']['lista'])->toBe('121.00');
})->note('La hoja: L 4.00 la unidad y L 121.00 la caja de 100. El recargo de la suelta se guarda como 3.3058 y 1.21 × 3.3058 = 4.000018: hacia arriba eso era L 4.05. Se lleva al centavo antes de redondear.');

it('🔴 con 0 % los centavos se respetan: no se redondea un precio que escribió el hospital', function (): void {
    margenDelCubre('0.0000');

    $precios = preciosDelCubre(jeringaDelCubre('AGUJA PARA ANESTESIA 18 SPINOCAN', '269.50', '3482.42'));

    expect($precios['suelta']['lista'])->toBe('269.50')
        ->and($precios['caja']['lista'])->toBe('3482.42');
})->note('Mauricio (3-dic-2026): «precio exacto». Con los escalones, L 269.50 subía a L 270 y L 3,482.42 a L 3,483.');

it('los escalones siguen para la lista calculada; con 0 % solo se lleva al centavo', function (): void {
    $redondeo = app(RedondeoDePrecio::class);

    expect($redondeo->listaDesde(Decimal::de('13.93'), Decimal::de('1'))->redondeado(2))->toBe('13.93')
        ->and($redondeo->listaDesde(Decimal::de('3482.42'), Decimal::de('1'))->redondeado(2))->toBe('3482.42')
        ->and($redondeo->listaDesde(Decimal::de('13.93'), Decimal::de('0.6'))->redondeado(2))->toBe('23.50')
        ->and($redondeo->listaDesde(Decimal::de('297'), Decimal::de('0.8'))->redondeado(2))->toBe('372.00');
})->note('13.93 ÷ 0.60 = 23.22, que debajo de L 100 sube al siguiente L 0.50. 297 ÷ 0.80 = 371.25, que sube al lempira.');

// ── Cambiarlo recalcula ─────────────────────────────────────────────────

it('🔴 pasar de todo el de ley a 0 % recalcula los precios que ya existen, y dice por qué', function (): void {
    Queue::fake();
    margenDelCubre(null);
    $jeringa = jeringaDelCubre();

    app(FijadorDeMargenObjetivo::class)->fijar(
        tipo: TipoItem::Insumo,
        fraccion: Decimal::de('1.2'),
        motivo: 'DESCUENTO REAL PARA LA TERCERA Y CUARTA EDAD',
        desde: now(),
        cubreDescuento: Decimal::cero(),
    );

    Queue::assertPushed(AjustarPreciosAlDescuentoPorEdad::class);

    expect(app(ReajustadorDePrecios::class)->alDescuentoPorEdad(now()))->toBe(1);

    $precios = preciosDelCubre($jeringa);

    expect($precios['suelta']['lista'])->toBe('8.00')
        ->and($precios['caja']['lista'])->toBe('297.00')
        ->and(app(ResumenDePrecios::class)->de($jeringa, null, now())['porQue'])
        ->toContain('TODO EL DE LEY → 0 %');
})->note('Lo que se conserva es lo escrito: L 8.00 y L 297.00. El historial dice que el precio bajó porque cambió el descuento dentro del precio.');

it('fijar un margen sin decir lo que cubre conserva lo que ya tenía, y no recalcula nada', function (): void {
    Queue::fake();
    margenDelCubre('0.0000');

    $nuevo = app(FijadorDeMargenObjetivo::class)->fijar(
        tipo: TipoItem::Insumo,
        fraccion: Decimal::de('1.3'),
        motivo: 'SOLO CAMBIA EL MARGEN',
        desde: now(),
    );

    expect($nuevo->cubreDescuento()?->paraBase(4))->toBe('0.0000');

    Queue::assertNotPushed(AjustarPreciosAlDescuentoPorEdad::class);
})->note('Igual que los recargos: cambiar el margen no puede borrar en silencio lo que se decidió del descuento.');

it('se puede volver a todo el de ley', function (): void {
    margenDelCubre('0.0000');

    $nuevo = app(FijadorDeMargenObjetivo::class)->fijar(
        tipo: TipoItem::Insumo,
        fraccion: Decimal::de('1.2'),
        motivo: 'VOLVEMOS A CUBRIR TODO EL DESCUENTO',
        desde: now(),
        cubreDescuento: null,
    );

    expect($nuevo->cubreDescuento())->toBeNull();
});

it('100 % no se puede: el divisor sería cero', function (): void {
    app(FijadorDeMargenObjetivo::class)->fijar(
        tipo: TipoItem::Insumo,
        fraccion: Decimal::de('1.2'),
        motivo: 'UN NUMERO QUE NO SIRVE',
        desde: now(),
        cubreDescuento: Decimal::de('1'),
    );
})->throws(MargenNoFijableException::class, 'tiene que ir de 0 % a menos de 100 %');

it('🔴 la base rechaza un porcentaje fuera de rango aunque no pase por el fijador', function (string $cubre): void {
    DB::table('margenes_objetivo')->insert([
        'tipo_item'       => TipoItem::Medicamento->value,
        'porcentaje'      => '1.2000',
        'recargo_envase'  => '0.1000',
        'recargo_suelta'  => '0.2500',
        'cubre_descuento' => $cubre,
        'motivo'          => 'ESCRITO A MANO',
        'vigencia_desde'  => '2026-01-01',
        'created_at'      => now(),
        'updated_at'      => now(),
    ]);
})->with(['uno' => '1.0000', 'negativo' => '-0.1000'])
    ->throws(QueryException::class, 'margenes_objetivo_cubre_descuento_en_rango');

it('🔴 «Cambiar» es uno para medicamentos y materiales: toca solo el porcentaje, en su lugar, y recalcula con el porqué', function (): void {
    $cola = Queue::fake();
    margenDelCubre(null, TipoItem::Medicamento);
    margenDelCubre(null);
    $jeringa = jeringaDelCubre();

    app(FijadorDeMargenObjetivo::class)->cambiarLoQueCubreEnFarmacia(Decimal::cero());

    $margenes = MargenObjetivo::query()->orderBy('id')->get();

    expect($margenes)->toHaveCount(2);

    foreach ($margenes as $margen) {
        expect($margen->cubreDescuento()?->paraBase(4))->toBe('0.0000')
            ->and($margen->fraccion()->paraBase(4))->toBe('1.2000')
            ->and($margen->recargoEnvase()->paraBase(4))->toBe('0.1000')
            ->and($margen->recargoSuelta()->paraBase(4))->toBe('0.2500')
            ->and($margen->motivo)->toBe('Default de la instalación para esta prueba');
    }

    $trabajos = $cola->pushed(AjustarPreciosAlDescuentoPorEdad::class);
    $trabajo = $trabajos->first();

    expect($trabajos)->toHaveCount(1)
        ->and($trabajo)->toBeInstanceOf(AjustarPreciosAlDescuentoPorEdad::class);
    assert($trabajo instanceof AjustarPreciosAlDescuentoPorEdad);

    expect($trabajo->tipo)->toBeNull();

    $trabajo->handle(app(ReajustadorDePrecios::class));

    expect(preciosDelCubre($jeringa)['suelta']['lista'])->toBe('8.00')
        ->and(app(ResumenDePrecios::class)->de($jeringa, null, now())['porQue'])
        ->toContain('TODO EL DE LEY → 0 %');
})->note('Mauricio: «medicamento o material es el mismo descuento, así que en vez de dos solo uno», «no debe crearse uno nuevo» y «el resto no se ve afectado». Un solo trabajo recalcula toda la farmacia.');

it('«Cambiar» con el mismo porcentaje no recalcula nada', function (): void {
    Queue::fake();
    margenDelCubre('0.0000', TipoItem::Medicamento);
    margenDelCubre('0.0000');

    app(FijadorDeMargenObjetivo::class)->cambiarLoQueCubreEnFarmacia(Decimal::cero());

    Queue::assertNotPushed(AjustarPreciosAlDescuentoPorEdad::class);
});

it('el tipo de farmacia que todavía no tenía margen toma lo que cubre el resto', function (): void {
    margenDelCubre('0.0000');

    $nuevo = app(FijadorDeMargenObjetivo::class)->fijar(
        tipo: TipoItem::Medicamento,
        fraccion: Decimal::de('1.2'),
        motivo: 'FALTABA EL DE MEDICAMENTOS',
        desde: now(),
    );

    expect($nuevo->cubreDescuento()?->paraBase(4))->toBe('0.0000');
})->note('Es uno para toda la farmacia: sin esto, el que llega último quedaba en «todo el de ley» sin que nadie lo decidiera.');

it('🔴 volver al porcentaje de antes el mismo día deshace el precio que había quedado para mañana', function (): void {
    Queue::fake();
    margenDelCubre(null);
    $jeringa = jeringaDelCubre();

    /*
     * `refresh()`: la política de cobro la pone el default de la base, y
     * los defaults de PostgreSQL no llegan al modelo en memoria (§9.C6).
     */
    cargarConStockInfinito(unaCuentaDeStockInfinito(), $jeringa->refresh(), '1');

    $fijador = app(FijadorDeMargenObjetivo::class);
    $reajustador = app(ReajustadorDePrecios::class);

    $fijador->cambiarLoQueCubreEnFarmacia(Decimal::cero());
    $reajustador->alDescuentoPorEdad(now());

    expect(preciosDelCubre($jeringa)['suelta']['lista'])->toBe('13.50')
        ->and(preciosDelCubre($jeringa, now()->addDay())['suelta']['lista'])->toBe('8.00')
        ->and($reajustador->alDescuentoPorEdad(now()))->toBe(0);

    $fijador->cambiarLoQueCubreEnFarmacia(null);

    expect($reajustador->alDescuentoPorEdad(now()))->toBe(1)
        ->and(preciosDelCubre($jeringa)['suelta']['lista'])->toBe('13.50')
        ->and(preciosDelCubre($jeringa, now()->addDay()))->toBe(preciosDelCubre($jeringa))
        ->and(Tarifario::query()->where('item_id', $jeringa->id)->whereDate('vigencia_desde', '>', now()->toDateString())->count())->toBe(0);
})->note('El algodón de pruebas: cobrado hoy a L 1.70, el 0 % le dejó L 1.00 para mañana, y al volver a 40 % ese L 1.00 se quedaba. Lo que programó un ajuste y nadie usó es un cálculo viejo: se descarta y el de hoy sigue.');

it('«Cambiar» sin tocar lo que cubre no recalcula nada', function (): void {
    Queue::fake();
    margenDelCubre('0.0000');

    app(FijadorDeMargenObjetivo::class)->cambiar(
        margen: MargenObjetivo::query()->firstOrFail(),
        fraccion: Decimal::de('1.2'),
        recargoEnvase: Decimal::de('0.12'),
        recargoSuelta: Decimal::de('0.25'),
        cubreDescuento: Decimal::cero(),
        motivo: 'SOLO EL BLISTER',
    );

    Queue::assertNotPushed(AjustarPreciosAlDescuentoPorEdad::class);
})->note('Los recargos van con cada precio al fijarlo: cambiarlos acá no reescribe los precios que ya existen.');

// ── Los descuentos del hospital en farmacia ─────────────────────────────

it('🔴 el descuento del hospital en farmacia se achica en la misma proporción', function (?string $cubre, string $joven, string $tercera, string $cuarta): void {
    margenDelCubre($cubre);
    $politica = app(PoliticaDeDescuentoComercial::class);
    $farmacia = CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico;

    expect($politica->topeDeLaCategoria(null, $farmacia, now(), TipoItem::Insumo)->paraBase(4))->toBe($joven)
        ->and($politica->topeDeLaCategoria(RangoEdad::Tercera, $farmacia, now(), TipoItem::Insumo)->paraBase(4))->toBe($tercera)
        ->and($politica->topeDeLaCategoria(RangoEdad::Cuarta, $farmacia, now(), TipoItem::Insumo)->paraBase(4))->toBe($cuarta);
})->with([
    'todo el de ley' => [null, '0.3000', '0.1000', '0.0000'],
    'cubre 40 %'     => ['0.4000', '0.3000', '0.1000', '0.0000'],
    'cubre 20 %'     => ['0.2000', '0.1500', '0.0500', '0.0000'],
    'cubre 0 %'      => ['0.0000', '0.3000', '0.1000', '0.0000'],
])->note('Mauricio: «que los descuentos de farmacia cambien en consecuencia». Con 20 % de 40 % queda la mitad del espacio: 15 % al joven, +5 % a la tercera edad. Con 0 % el precio es el real y rige el descuento entero (7-dic-2026).');

it('🔴 con el precio real se puede dar hasta 30 %, y apagado no hay descuento del hospital', function (): void {
    margenDelCubre('0.0000');
    $politica = app(PoliticaDeDescuentoComercial::class);
    $farmacia = CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico;

    $encendido = $politica->topeDeLaCategoria(null, $farmacia, now(), TipoItem::Insumo)->paraBase(4);
    $conEspacio = $politica->farmaciaSinEspacio(now(), TipoItem::Insumo);

    config(['sihla.facturacion.descuento_en_farmacia_con_precio_real' => false]);

    expect($encendido)->toBe('0.3000')
        ->and($conEspacio)->toBeFalse()
        ->and($politica->topeDeLaCategoria(null, $farmacia, now(), TipoItem::Insumo)->paraBase(4))->toBe('0.0000')
        ->and($politica->farmaciaSinEspacio(now(), TipoItem::Insumo))->toBeTrue();
})->note('Angela, por Mauricio (7-dic-2026): «farmacia, cuando sea 0 en márgenes objetivo, que se pueda dar hasta 30 % de descuento».');

it('sin tipo, la banda de la cuenta usa el que cubre menos de medicamentos e insumos', function (): void {
    margenDelCubre('0.2000');

    $tope = app(PoliticaDeDescuentoComercial::class)
        ->topeDeLaCategoria(null, CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico, now());

    expect($tope->paraBase(4))->toBe('0.1500');
})->note('Medicamentos no tiene margen en esta prueba —todo el de ley, factor 1—; insumos cubre 20 %. La pantalla nunca ofrece más de lo que el cargo después acepta.');

it('lo que la ley no le dio a un adulto mayor se le sigue sumando entero', function (): void {
    margenDelCubre('0.0000');

    $tope = app(PoliticaDeDescuentoComercial::class)->topeParaLaLinea(
        RangoEdad::Tercera,
        Decimal::de('0.25'),
        Decimal::cero(),
        CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico,
        now(),
        TipoItem::Insumo,
    );

    expect($tope->paraBase(4))->toBe('0.3500');
})->note('Un seguro que no aplica el Art. 30: el 25 % que le tocaba por ley se lo puede dar el hospital, más el +10 % de la tercera edad, aunque el precio no cubra nada.');

it('los servicios y la cafetería no se mueven con lo que cubre farmacia', function (): void {
    $politica = app(PoliticaDeDescuentoComercial::class);
    $consulta = $politica->topeDeLaCategoria(null, CategoriaLegalDeDescuento::ConsultaGeneral, now())->paraBase(4);
    $cafeteria = $politica->topeDeLaCategoria(null, CategoriaLegalDeDescuento::SinDescuentoLegal, now())->paraBase(4);

    margenDelCubre('0.0000');

    expect($politica->topeDeLaCategoria(null, CategoriaLegalDeDescuento::ConsultaGeneral, now())->paraBase(4))->toBe($consulta)
        ->and($politica->topeDeLaCategoria(null, CategoriaLegalDeDescuento::SinDescuentoLegal, now())->paraBase(4))->toBe($cafeteria)
        ->and($cafeteria)->toBe('0.3000');
});
