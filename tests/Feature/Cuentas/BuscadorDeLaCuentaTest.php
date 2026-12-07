<?php

declare(strict_types=1);

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\PoliticaCargo;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoItem;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\Monto;
use App\Filament\Pages\CuentasAbiertas;
use App\Models\ConsumoDeServicio;
use App\Models\Item;
use App\Models\Medico;
use App\Models\Tarifario;
use App\Models\Unidad;
use App\Services\FormasDeCobro;

/*
|--------------------------------------------------------------------------
| El buscador de «Agregar a la cuenta», en tarjetas (2-dic-2026)
|--------------------------------------------------------------------------
|
| Mauricio: «mejoremos el diseño al agregar las cosas… que sea más estético,
| funcional y atractivo a la vista». El aspecto lo mira él en el navegador;
| acá se prueba lo que las tarjetas DICEN: en qué orden salen, qué queda
| afuera, cuántos más hay, y la cuenta de lo que se va a cobrar antes de
| apretar Agregar.
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

function laPantallaDelBuscador(): CuentasAbiertas
{
    return app(CuentasAbiertas::class);
}

function enElBuscador(CuentasAbiertas $pantalla, string $metodo, mixed ...$argumentos): mixed
{
    return (new ReflectionMethod(CuentasAbiertas::class, $metodo))->invoke($pantalla, ...$argumentos);
}

function elTanqueDelBuscador(): Item
{
    return Item::factory()
        ->de(TipoItem::Insumo, CategoriaLegalDeDescuento::SinDescuentoLegal)
        ->create([
            'nombre'         => 'OXIGENO MEDICO',
            'se_almacena'    => true,
            'stock_infinito' => true,
            'politica_cargo' => PoliticaCargo::GastoDelServicio,
        ]);
}

/**
 * @param numeric-string $litros
 * @param numeric-string $precio
 */
function unFlujoDelBuscador(string $nombre, Item $tanque, string $litros, string $precio = '90.0000'): Item
{
    $hora = Unidad::query()->where('nombre', 'HORA')->first()
        ?? Unidad::factory()->create(['nombre' => 'HORA']);

    $servicio = Item::factory()->create([
        'tipo'                      => TipoItem::Servicio,
        'regimen_isv'               => RegimenIsv::Exento,
        'categoria_legal_descuento' => CategoriaLegalDeDescuento::SinDescuentoLegal,
        'se_almacena'               => false,
        'nombre'                    => $nombre,
        'unidad_dispensacion_id'    => $hora->id,
    ]);

    Tarifario::factory()->delItem($servicio)->a($precio)->create();

    ConsumoDeServicio::query()->create(['item_id' => $servicio->id, 'insumo_id' => $tanque->id, 'cantidad' => $litros]);

    return $servicio;
}

it('🔴 el tanque y los kits no salen en el buscador de la cuenta, y en recepción sí', function (): void {
    $tanque = elTanqueDelBuscador();
    $flujo = unFlujoDelBuscador('OXIGENO A 3 LITROS POR HORA', $tanque, '180');

    $enLaCuenta = Item::buscar('oxigeno', soloLoQueSeCobra: true)->pluck('id')->all();

    expect($enLaCuenta)->toContain($flujo->id)
        ->and(in_array($tanque->id, $enLaCuenta, true))->toBeFalse()
        ->and(Item::buscar('oxigeno')->pluck('id')->all())->toContain($tanque->id)
        ->and(Item::contarBusqueda('oxigeno', soloLoQueSeCobra: true))->toBe(1)
        ->and(Item::contarBusqueda('oxigeno'))->toBe(2);
});

it('los flujos salen en orden natural: 1, 3, 10 y no 1, 10, 3', function (): void {
    $tanque = elTanqueDelBuscador();
    unFlujoDelBuscador('OXIGENO A 10 LITROS POR HORA', $tanque, '600');
    unFlujoDelBuscador('OXIGENO A 1 LITRO POR HORA', $tanque, '60');
    unFlujoDelBuscador('OXIGENO A 3 LITROS POR HORA', $tanque, '180');

    /** @var array<int, string> $encontrados */
    $encontrados = enElBuscador(laPantallaDelBuscador(), 'buscarEnElCatalogo', 'oxigeno');

    expect(array_values($encontrados))->toBe([
        'OXIGENO A 1 LITRO POR HORA',
        'OXIGENO A 3 LITROS POR HORA',
        'OXIGENO A 10 LITROS POR HORA',
    ]);
});

it('cada tarjeta dice el código, en qué se cobra y lo que falta', function (): void {
    $flujo = unFlujoDelBuscador('OXIGENO A 3 LITROS POR HORA', elTanqueDelBuscador(), '180');

    $sinNada = Item::factory()->medicamento()->create([
        'nombre'      => 'OXIGENO KIT SIN EXISTENCIA',
        'se_almacena' => true,
    ]);
    $infinito = Item::factory()->medicamento()->create([
        'nombre'         => 'OXIGENO KIT INFINITO',
        'se_almacena'    => true,
        'stock_infinito' => true,
    ]);

    $pantalla = laPantallaDelBuscador();
    enElBuscador($pantalla, 'buscarEnElCatalogo', 'oxigeno');

    /** @var array<int, array{tipo: string, icono: string, detalle: string, falta: bool}> $fichas */
    $fichas = (new ReflectionProperty(CuentasAbiertas::class, 'fichasDelBuscador'))->getValue($pantalla);

    expect($fichas[$flujo->id]['tipo'])->toBe('servicio')
        ->and($fichas[$flujo->id]['detalle'])->toContain($flujo->codigo)->toContain('por hora')
        ->and($fichas[$flujo->id]['falta'])->toBeFalse()
        ->and($fichas[$sinNada->id]['detalle'])->toContain('sin existencia')
        ->and($fichas[$sinNada->id]['falta'])->toBeTrue()
        ->and($fichas[$infinito->id]['detalle'])->toContain('stock infinito')
        ->and($fichas[$infinito->id]['falta'])->toBeFalse();
});

it('con la lista llena, la última tarjeta dice cuántos más hay', function (): void {
    config(['sihla.facturacion.resultados_de_busqueda' => 3]);

    foreach (range(1, 5) as $numero) {
        Item::factory()->create(['nombre' => 'ZETAPRUEBA '.$numero]);
    }

    $pantalla = laPantallaDelBuscador();
    $pantalla->busquedaEscrita = 'zetaprueba';

    expect(enElBuscador($pantalla, 'cuantosMasHay'))->toBe(2);

    config(['sihla.facturacion.resultados_de_busqueda' => 12]);

    $conLugar = laPantallaDelBuscador();
    $conLugar->busquedaEscrita = 'zetaprueba';

    expect(enElBuscador($conLugar, 'cuantosMasHay'))->toBe(0);
});

it('🔴 al elegir, dice cuánto se va a cobrar con el precio de este pagador', function (): void {
    $cuenta = unaCuentaDeStockInfinito();
    $flujo = unFlujoDelBuscador('OXIGENO A 3 LITROS POR HORA', elTanqueDelBuscador(), '180');

    $pantalla = laPantallaDelBuscador();
    $pantalla->cuentaDelFormulario = $cuenta->id;

    $hora = Monto::de('90.00')->formateado();
    $dos = Monto::de('180.00')->formateado();

    expect(enElBuscador($pantalla, 'cuantoSeCobra', $flujo, FormasDeCobro::SUELTA, '2', null))
        ->toBe($hora.' por hora × 2 = <strong>'.$dos.'</strong>')
        ->and(enElBuscador($pantalla, 'cuantoSeCobra', $flujo, FormasDeCobro::SUELTA, '1', null))
        ->toBe('<strong>'.$hora.'</strong> por hora')
        ->and(enElBuscador($pantalla, 'cuantoSeCobra', $flujo, FormasDeCobro::SUELTA, '0', null))
        ->toBeNull();
});

it('sin precio para el pagador, lo dice antes de que falle al agregar', function (): void {
    $cuenta = unaCuentaDeStockInfinito();
    $sinPrecio = Item::factory()->create(['nombre' => 'SERVICIO SIN TARIFA']);

    $pantalla = laPantallaDelBuscador();
    $pantalla->cuentaDelFormulario = $cuenta->id;

    expect(enElBuscador($pantalla, 'cuantoSeCobra', $sinPrecio, FormasDeCobro::SUELTA, '1', null))
        ->toContain('sin precio para')
        ->toContain('no se va a poder cargar');
});

it('dice lo que gasta del tanque, con separador de miles', function (): void {
    $tanque = elTanqueDelBuscador();
    $flujo = unFlujoDelBuscador('OXIGENO A 3 LITROS POR HORA', $tanque, '180');
    $litro = $tanque->unidadDispensacion->codigo;

    expect(enElBuscador(laPantallaDelBuscador(), 'loQueGasta', $flujo, Decimal::de('2')))
        ->toBe('gasta 360 '.$litro.' de OXIGENO MEDICO')
        ->and(enElBuscador(laPantallaDelBuscador(), 'loQueGasta', $flujo, Decimal::de('20')))
        ->toBe('gasta 3,600 '.$litro.' de OXIGENO MEDICO');
});

it('🔴 el nombre o el codigo exacto muestra solo ese, no los parecidos', function (): void {
    $general = Item::factory()->create(['nombre' => 'CONSULTA EXTERNA MEDICINA GENERAL']);
    $inhabil = Item::factory()->create(['nombre' => 'CONSULTA EXTERNA MEDICINA GENERAL HORA INHABIL']);
    Item::factory()->create(['nombre' => 'CONSULTA EXTERNA MEDICINA INTERNA']);

    /** @var array<int, string> $exacto */
    $exacto = enElBuscador(laPantallaDelBuscador(), 'buscarEnElCatalogo', 'consulta externa medicina general hora inhabil');
    /** @var array<int, string> $porCodigo */
    $porCodigo = enElBuscador(laPantallaDelBuscador(), 'buscarEnElCatalogo', $general->codigo);
    /** @var array<int, string> $parcial */
    $parcial = enElBuscador(laPantallaDelBuscador(), 'buscarEnElCatalogo', 'consulta externa medicina');

    expect(array_keys($exacto))->toBe([$inhabil->id])
        ->and(array_keys($porCodigo))->toBe([$general->id])
        ->and($parcial)->toHaveCount(3);
})->note('Mauricio, 5-dic-2026: «si se coloca un nombre exacto, ¿por qué me muestra otros también?».');

it('🔴 en la cuenta de un seguro, antes de agregar dice lo que el seguro no cubre', function (): void {
    $seguro = unSeguroQueCubre('0.8000');
    $seguro->forceFill(['cubre_por_defecto' => false])->save();
    $cuenta = unaCuentaCon($seguro);

    $pactado = unServicioDe('300.0000');
    Tarifario::factory()->delItem($pactado)->paraElConvenio($seguro)->a('250.0000')->create();
    $fuera = unServicioDe('100.0000');

    $pantalla = laPantallaDelBuscador();
    $pantalla->cuentaDelFormulario = $cuenta->id;

    expect(enElBuscador($pantalla, 'cuantoSeCobra', $fuera, FormasDeCobro::SUELTA, '1', null))
        ->toContain('NO LO CUBRE '.$seguro->nombre)
        ->and(enElBuscador($pantalla, 'cuantoSeCobra', $pactado, FormasDeCobro::SUELTA, '1', null))
        ->not->toContain('NO LO CUBRE');
})->note('Mauricio, 5-dic-2026: «cuando algo no esté en el catálogo de un paciente de seguro, que diga que no lo cubre el seguro». Lo decide la misma CalculadoraDeCobertura del cargo.');

it('en una cuenta de contado no dice nada de seguros', function (): void {
    $pantalla = laPantallaDelBuscador();
    $pantalla->cuentaDelFormulario = unaCuentaDeStockInfinito()->id;

    expect(enElBuscador($pantalla, 'cuantoSeCobra', unServicioDe('100.0000'), FormasDeCobro::SUELTA, '1', null))
        ->not->toContain('NO LO CUBRE');
});

/*
|--------------------------------------------------------------------------
| Con dos letras ya busca (6-dic-2026)
|--------------------------------------------------------------------------
|
| Mauricio: «si coloco solo te no muestra nada, debo de colocar un punto o
| algo». Eran tres letras; ahora dos, y con dos se buscan las palabras que
| EMPIEZAN así.
*/

it('🔴 con dos letras ya busca, y con una no', function (): void {
    expect(Item::alcanzaParaBuscar('te'))->toBeTrue()
        ->and(Item::alcanzaParaBuscar('t'))->toBeFalse()
        ->and(Item::alcanzaParaBuscar(' t '))->toBeFalse();
})->note('Mauricio, 6-dic-2026: «si coloco solo te no muestra nada».');

it('con dos letras trae lo que empieza así, no lo que solo las lleva adentro', function (): void {
    $tegaderm = Item::factory()->create(['nombre' => 'TEGADERM GRANDE CON APOSITO']);
    $tela = Item::factory()->create(['nombre' => 'ESPARADRAPO DE TELA']);
    $cateter = Item::factory()->create(['nombre' => 'CATETER URINARIO']);

    /** @var array<int, string> $encontrados */
    $encontrados = enElBuscador(laPantallaDelBuscador(), 'buscarEnElCatalogo', 'te');

    expect($encontrados)->toHaveKey($tegaderm->id)
        ->toHaveKey($tela->id)
        ->and($encontrados)->not->toHaveKey($cateter->id);
});

it('con dos letras no trae todo lo que tiene ese prefijo en el código', function (): void {
    $gasa = Item::factory()->create(['codigo' => 'DES-0999', 'nombre' => 'GASA ESTERIL']);

    /** @var array<int, string> $encontrados */
    $encontrados = enElBuscador(laPantallaDelBuscador(), 'buscarEnElCatalogo', 'de');
    /** @var array<int, string> $porCodigo */
    $porCodigo = enElBuscador(laPantallaDelBuscador(), 'buscarEnElCatalogo', 'des-0999');

    expect($encontrados)->not->toHaveKey($gasa->id)
        ->and($porCodigo)->toHaveKey($gasa->id);
})->note('«de» traía todos los DES- y «me» todos los MED-: por el código, no por el nombre.');

it('con dos letras el médico sale por el principio de su nombre; desde tres, por adentro', function (): void {
    $teresa = Medico::factory()->create(['nombre' => 'TERESA LOPEZ']);
    $benitez = Medico::factory()->create(['nombre' => 'JUAN BENITEZ']);
    $tellez = Medico::factory()->create(['nombre' => 'ANA TÉLLEZ']);

    $conDos = Medico::query()->conNombre('te')->pluck('id')->all();
    $conTres = Medico::query()->conNombre('tez')->pluck('id')->all();

    expect($conDos)->toContain($teresa->id)
        ->toContain($tellez->id)
        ->and($conDos)->not->toContain($benitez->id)
        ->and($conTres)->toContain($benitez->id);
});
