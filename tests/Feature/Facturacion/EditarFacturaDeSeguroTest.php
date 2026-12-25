<?php

declare(strict_types=1);

use App\Domain\Enums\BaseDelDescuentoLegal;
use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\EstadoCargo;
use App\Domain\Enums\EstadoCuenta;
use App\Domain\Enums\EstadoFactura;
use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoIdentificador;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\FacturaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\ResultadoDeCorreccion;
use App\Filament\Resources\Facturas\Pages\ListFacturas;
use App\Livewire\ModalDeFactura;
use App\Models\Abono;
use App\Models\Almacen;
use App\Models\Cargo;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\FacturaCopia;
use App\Models\Item;
use App\Models\RangoCai;
use App\Models\Tarifario;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Services\EditorDeFactura;
use App\Services\EmisorDeFactura;
use App\Services\RegistradorDeAutorizacion;
use App\Services\RegistradorDeCargo;
use App\Support\FormularioDeCorreccion;
use App\Support\PlazoDeEdicion;
use Database\Seeders\DescuentosLegalesSeeder;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
 * EDITAR UNA FACTURA DE SEGURO (ADR-0010, Mauricio, 22-dic-2026).
 *
 * Lo que este archivo cuida:
 *
 *   · es la MISMA factura: número, CAI, correlativo y fechas no cambian;
 *   · la factura, los cargos, la cuenta y el estante dicen lo mismo;
 *   · si algo falla no queda nada a medias;
 *   · solo las de seguro, y solo hasta el 31 de diciembre de 2026.
 *
 * ⚠️ Con la fecha fija: después del plazo estas pruebas tienen que seguir
 * corriendo.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-21 10:00:00');
});

/**
 * Una factura de esos servicios, que el seguro cubre entera si no se dice.
 *
 * @param list<numeric-string> $precios
 *
 * @return array{factura: Factura, cuenta: Cuenta, quien: User}
 */
function unaFacturaDeSeguro(array $precios = ['500.0000', '300.0000'], ?Convenio $convenio = null): array
{
    $cuenta = unaCuentaCon($convenio ?? unSeguroQueCubre('1.0000'));

    foreach ($precios as $precio) {
        conUnServicioDe($cuenta, $precio);
    }

    return emitirParaEditar($cuenta);
}

/**
 * @return array{factura: Factura, cuenta: Cuenta, quien: User}
 */
function emitirParaEditar(Cuenta $cuenta): array
{
    $quien = User::factory()->create(['is_active' => true, 'sede_id' => $cuenta->sede_id]);
    test()->actingAs($quien);

    $cuenta->refresh();

    /* Con su turno abierto: la diferencia del paciente también cae en una gaveta. */
    $turno = TurnoDeCaja::factory()->deLaCajera($quien)->create(['sede_id' => $cuenta->sede_id]);

    if (Decimal::de($cuenta->total_paciente)->mayorQue('0')) {
        Abono::factory()->create([
            'sede_id'   => $cuenta->sede_id,
            'cuenta_id' => $cuenta->id,
            'turno_id'  => $turno->id,
            'total'     => $cuenta->total_paciente,
        ]);
    }

    RangoCai::factory()->create(['sede_id' => $cuenta->sede_id]);

    $factura = app(EmisorDeFactura::class)->emitir(
        cuenta: $cuenta->refresh(),
        cliente: new ClienteDeFactura('HOSPITAL MILITAR', '08019001234567', TipoIdentificador::Rtn),
        quien: $quien->id,
    );

    return ['factura' => $factura->refresh(), 'cuenta' => $cuenta->refresh(), 'quien' => $quien];
}

/**
 * Lo que manda la pantalla: la factura como se ve, con lo que se cambie.
 *
 * @param array<string, mixed> $cambios
 */
function editarLaFactura(Factura $factura, User $quien, array $cambios, ?FormaDePago $cobrarCon = null): ResultadoDeCorreccion
{
    return app(EditorDeFactura::class)->editar(
        $factura,
        array_merge(FormularioDeCorreccion::llenar($factura->refresh()), $cambios),
        $quien,
        $cobrarCon,
    );
}

/**
 * Los renglones de la factura, con el del precio dado cambiado.
 *
 * @param array<string, mixed> $cambio
 *
 * @return list<array<string, mixed>>
 */
function renglonesDeLaEdicion(Factura $factura, string $precio, array $cambio): array
{
    /** @var list<array<string, mixed>> $renglones */
    $renglones = FormularioDeCorreccion::llenar($factura)['renglones'];

    return array_map(
        static fn (array $fila): array => $fila['precio'] === $precio ? array_merge($fila, $cambio) : $fila,
        $renglones,
    );
}

/** @return array<string, mixed> la factura y sus renglones, enteros */
function comoEstaEscrita(Factura $factura): array
{
    return [
        'cabecera'  => (array) DB::table('facturas')->where('id', $factura->id)->first(),
        'renglones' => DB::table('factura_lineas')->where('factura_id', $factura->id)->orderBy('id')->get()
            ->map(static fn (object $fila): array => (array) $fila)->all(),
    ];
}

/** Factura, renglones, cargos y cuenta dicen el mismo total, y todo quedó cerrado. */
function quedaCuadrada(Factura $factura): void
{
    $factura->refresh();
    $cuenta = Cuenta::query()->findOrFail($factura->cuenta_id);
    $cargos = Cargo::query()->whereIn('id', $factura->detalle()->pluck('cargo_id'))->get();

    expect(Decimal::de((string) $factura->detalle()->sum('total'))->redondeado(2))->toBe($factura->total)
        ->and($cuenta->total)->toBe($factura->total)
        ->and($cuenta->recalcular()['total'])->toBe($factura->total)
        ->and($cuenta->estado)->toBe(EstadoCuenta::Cerrada)
        ->and($cargos->every(fn (Cargo $cargo): bool => $cargo->estado === EstadoCargo::Facturado))->toBeTrue()
        ->and($cuenta->cargos()->where('estado', EstadoCargo::Pendiente->value)->count())->toBe(0)
        ->and($factura->lineas)->toBe($factura->detalle()->where('encabezado', false)->count());
}

// ── La misma factura ──────────────────────────────────────────────────

it('🔴 cambia los datos y conserva numero, CAI, correlativo y fechas', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaDeSeguro();
    $antes = comoEstaEscrita($factura)['cabecera'];
    $siguiente = RangoCai::query()->findOrFail($factura->rango_cai_id)->siguiente;
    $cerrada = $cuenta->cerrada_en;

    $this->travelTo('2026-12-28 16:40:00');

    editarLaFactura($factura, $quien, [
        'cliente_nombre' => 'Hospital Militar de Honduras',
        'nota'           => 'orden 45',
        'renglones'      => renglonesDeLaEdicion($factura, '500.00', ['cantidad' => '2', 'precio' => '200']),
    ]);

    $despues = comoEstaEscrita($factura)['cabecera'];

    foreach ([
        'id', 'numero', 'correlativo', 'cai', 'rango_cai_id', 'fecha_limite_emision', 'emitida_en', 'fecha_operacion',
        'vence_el', 'terminos', 'estado', 'anulada_en', 'paciente_nombre', 'cliente_codigo', 'created_by',
    ] as $columna) {
        expect($despues[$columna])->toBe($antes[$columna], $columna);
    }

    $factura->refresh();

    expect(Factura::query()->count())->toBe(1)
        ->and(RangoCai::query()->findOrFail($factura->rango_cai_id)->siguiente)->toBe($siguiente)
        ->and($factura->total)->toBe('700.00')
        ->and($factura->a_cargo_del_seguro)->toBe('700.00')
        ->and($factura->cliente_nombre)->toBe('HOSPITAL MILITAR DE HONDURAS')
        ->and($factura->nota)->toBe('ORDEN 45')
        ->and($cuenta->refresh()->cerrada_en?->equalTo($cerrada))->toBeTrue();
    quedaCuadrada($factura);
});

it('🔴 la factura impresa y la lista salen con lo nuevo y con la fecha de siempre', function (): void {
    conLosRolesParaEditar();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();
    $quien->assignRole('direccion');

    $this->travelTo('2026-12-28 16:40:00');
    editarLaFactura($factura, $quien, ['renglones' => renglonesDeLaEdicion($factura, '500.00', ['precio' => '450'])]);

    $this->get(route('facturas.imprimir', $factura))
        ->assertOk()
        ->assertSee([$factura->numero, $factura->cai, '21/12/2026', '750.00'])
        ->assertDontSee('28/12/2026')
        ->assertDontSee('800.00');

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Livewire::test(ListFacturas::class)->assertSee('L 750.00')->assertDontSee('L 800.00');
});

it('🔴 se edita las veces que haga falta, y la segunda parte de lo ultimo', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();

    editarLaFactura($factura, $quien, ['renglones' => renglonesDeLaEdicion($factura, '500.00', ['precio' => '450'])]);
    editarLaFactura($factura, $quien, ['renglones' => renglonesDeLaEdicion($factura->refresh(), '450.00', ['precio' => '460'])]);

    expect($factura->refresh()->total)->toBe('760.00');
    quedaCuadrada($factura);
});

it('🔴 quita un renglon y agrega otro, y el impuesto es el del producto', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();
    $gravado = unServicioDe('100.0000');
    $gravado->update(['regimen_isv' => RegimenIsv::Gravado15]);

    editarLaFactura($factura, $quien, [
        'renglones' => array_values(array_filter(
            renglonesDeLaEdicion($factura, '-', []),
            static fn (array $fila): bool => $fila['precio'] !== '300.00',
        )),
        'nuevos' => [['item_id' => $gravado->id, 'cantidad' => '1', 'precio' => null]],
    ]);

    expect($factura->refresh()->total)->toBe('615.00')
        ->and($factura->isv)->toBe('15.00')
        ->and($factura->gravado)->toBe('100.00')
        ->and($factura->exento)->toBe('500.00');
    quedaCuadrada($factura);
});

it('🔴 la existencia sigue a la factura', function (): void {
    $cuenta = unaCuentaCon(unSeguroQueCubre('1.0000'));
    $almacen = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['sede_id' => $cuenta->sede_id]);
    $item = unMedicamentoDeStockInfinito(infinito: false);
    recibirParaElStockInfinito($item, $almacen, '20');
    cargarConStockInfinito($cuenta, $item, '5', $almacen);
    conUnServicioDe($cuenta, '500.0000');
    ['factura' => $factura, 'quien' => $quien] = emitirParaEditar($cuenta);

    editarLaFactura($factura, $quien, ['renglones' => renglonesDeLaEdicion($factura, '10.00', ['cantidad' => '2'])]);

    expect(elSaldoDe($item, $almacen))->toBe('18.0000')->and($factura->refresh()->total)->toBe('520.00');
    quedaCuadrada($factura);
});

// ── Lo del seguro y lo del paciente ───────────────────────────────────

it('🔴 si al paciente le toca algo se cobra ahi, y sin forma de pago no cambia nada', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaDeSeguro(['1000.0000'], unSeguroQueCubre('0.5000'));
    $escrita = comoEstaEscrita($factura);
    $subir = ['renglones' => renglonesDeLaEdicion($factura, '1000.00', ['precio' => '1200'])];

    expect(fn () => editarLaFactura($factura, $quien, $subir))->toThrow(FacturaException::class, 'L 100.00')
        ->and(comoEstaEscrita($factura))->toEqual($escrita)
        ->and($cuenta->cargos()->count())->toBe(1)
        ->and(FacturaCopia::query()->count())->toBe(0);
    quedaCuadrada($factura);

    editarLaFactura($factura, $quien, $subir, FormaDePago::Efectivo);

    expect($factura->refresh()->total)->toBe('1200.00')
        ->and($factura->a_cargo_del_seguro)->toBe('600.00')
        ->and(Abono::query()->where('cuenta_id', $cuenta->id)->latest('id')->firstOrFail()->total)->toBe('100.00')
        ->and($cuenta->refresh()->saldoPendienteDelPaciente()->redondeado(2))->toBe('0.00');
    quedaCuadrada($factura);
});

it('🔴 cambia cuanto pone el seguro, y el RTN sigue siendo el suyo', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro(['1000.0000'], unSeguroQueCubre('0.5000'));

    $resultado = editarLaFactura($factura, $quien, ['cliente_documento' => '0801199099999', 'cubre_el_seguro' => '700']);

    expect($factura->refresh()->a_cargo_del_seguro)->toBe('700.00')
        ->and($factura->cliente_documento)->toBe('08019001234567')
        ->and($factura->comentarios)->toContain('REEMBOLSO: L 700.00')
        ->and($resultado->hayQueDevolver()?->redondeado(2))->toBe('200.00');
});

it('🔴 el seguro que habia autorizado todo sigue cubriendo todo, suba o baje', function (string $precio, string $total): void {
    $cuenta = unaCuentaCon(unSeguroQueCubre('0.5000'));
    conUnServicioDe($cuenta, '500.0000');
    app(RegistradorDeAutorizacion::class)->registrar($cuenta->refresh(), null, Monto::de('500'), null);
    ['factura' => $factura, 'quien' => $quien] = emitirParaEditar($cuenta);

    editarLaFactura($factura, $quien, ['renglones' => renglonesDeLaEdicion($factura, '500.00', ['precio' => $precio])]);

    expect($factura->refresh()->total)->toBe($total)->and($factura->a_cargo_del_seguro)->toBe($total);
    quedaCuadrada($factura);
})->with([['650', '650.00'], ['420', '420.00']]);

/**
 * Un servicio que la póliza de ese convenio excluye.
 *
 * @param numeric-string $precio
 */
function loQueNoCubre(Convenio $convenio, string $precio): Item
{
    $item = unServicioDe($precio);
    Tarifario::factory()->delItem($item)->a($precio)->create(['convenio_id' => $convenio->id, 'elegible' => false]);

    return $item;
}

it('🔴 lo que el seguro no cubre lo paga el paciente, autorice como autorice', function (string $como): void {
    conLosRolesParaEditar();
    $convenio = unSeguroQueCubre($como === 'el convenio' ? '1.0000' : '0.5000');
    $excluido = loQueNoCubre($convenio, '200.0000');
    $cuenta = unaCuentaCon($convenio);
    conUnServicioDe($cuenta, '500.0000');

    match ($como) {
        'un monto'      => app(RegistradorDeAutorizacion::class)->registrar($cuenta->refresh(), null, Monto::de('500'), null),
        'un porcentaje' => app(RegistradorDeAutorizacion::class)->registrar($cuenta->refresh(), Decimal::de('1'), null, null),
        default         => null,
    };

    $emitida = emitirParaEditar($cuenta);
    $factura = $emitida['factura'];
    expect($factura->a_cargo_del_seguro)->toBe('500.00');

    $modal = abrirLaFactura($emitida)
        ->call('agregar', $excluido->id)
        ->assertSet('calculo.total', '700.00')
        ->assertSet('calculo.seguro', '500.00')
        ->assertSet('calculo.no_cubre', '200.00')
        ->assertSee(['No lo cubre el seguro', 'Copago por lo que no cubre', 'Cobrar L. 200.00 y guardar']);

    /* El servicio no deja que ponga lo que no cubre: para eso el renglón tiene que decir «Seguro». */
    $modal->set('datos.cubre_el_seguro', '700')
        ->assertSet('calculo.seguro', '500.00')
        ->assertSet('calculo.saldo', '200.00')
        ->assertSee('Puede poner hasta')
        ->call('guardar')
        ->assertDispatched('factura-guardada');

    expect($factura->refresh()->total)->toBe('700.00')
        ->and($factura->a_cargo_del_seguro)->toBe('500.00')
        ->and($factura->comentarios)->toContain('COPAGO: L 200.00')
        ->and($emitida['cuenta']->refresh()->saldoPendienteDelPaciente()->redondeado(2))->toBe('0.00');
    quedaCuadrada($factura);

    /* Con algo que no cubre adentro, lo suyo lo sigue cubriendo entero si le suben un renglón… */
    $otra = abrirLaFactura($emitida)->assertSet('calculo.ya_pago', '200.00');
    $otra->set('datos.renglones.'.filaDelPrecio($otra, '500.00').'.precio', '650')
        ->assertSet('calculo.seguro', '650.00')
        ->assertSet('calculo.saldo', '0.00')
        ->call('guardar')
        ->assertDispatched('factura-guardada');
    expect($factura->refresh()->a_cargo_del_seguro)->toBe('650.00');

    /* …y si lo que no cubre se quita, al paciente le queda a favor lo que había pagado. */
    $ultima = abrirLaFactura($emitida);
    $ultima->call('quitar', 'renglones', filaDelPrecio($ultima, '200.00'))
        ->assertSet('calculo.total', '650.00')
        ->assertSet('calculo.seguro', '650.00')
        ->assertSet('calculo.no_cubre', '0.00')
        ->assertSet('calculo.devolver', '200.00')
        ->assertSee('Al paciente le quedan a favor')
        ->call('guardar');
    quedaCuadrada($factura);
})->with(['un monto', 'un porcentaje', 'el convenio']);

it('🔴 lo que pone el seguro se escribe y se borra: el numero manda sobre los renglones', function (): void {
    conLosRolesParaEditar();
    $convenio = unSeguroQueCubre('1.0000');
    $cuenta = unaCuentaCon($convenio);
    conUnServicioDe($cuenta, '300.0000');

    foreach (['HILO A' => '528.0000', 'HILO B' => '115.0000', 'RADIOGRAFIA' => '800.0000'] as $nombre => $precio) {
        $item = loQueNoCubre($convenio, $precio);
        $item->update(['nombre' => $nombre]);
        app(RegistradorDeCargo::class)->registrar($cuenta, new LineaDeCargo($item->refresh(), Decimal::de('1'), (string) Str::uuid()));
    }

    $emitida = emitirParaEditar($cuenta);
    $factura = $emitida['factura'];
    expect($factura->a_cargo_del_seguro)->toBe('300.00');

    $modal = abrirLaFactura($emitida)
        /* Trae el número de verdad, no uno de fondo. */
        ->assertSet('seguro', '300.00')
        /* Menos: la diferencia es del paciente. */
        ->set('seguro', '250')
        ->assertSet('calculo.seguro', '250.00')
        ->assertSet('calculo.saldo', '50.00')
        /* Borrado, vuelve a lo que cubre. */
        ->set('seguro', '')
        ->assertSet('seguro', '300.00')
        ->assertSet('calculo.saldo', '0.00');

    /* Más de lo que cubría: pasan al seguro los que hagan falta, en orden. */
    $modal->set('seguro', '900')
        ->assertSet('seguro', '900.00')
        ->assertSet('calculo.recortado', false)
        ->assertSet('calculo.no_cubre', '800.00')
        ->assertSet('calculo.devolver', '600.00');

    /* Todo, y ni un centavo más que la factura. */
    $modal->set('seguro', '5000')
        ->assertSet('seguro', '1743.00')
        ->assertSet('calculo.no_cubre', '0.00')
        ->assertSee('Puede poner hasta')
        ->set('seguro', '1,743.00')
        ->assertSet('seguro', '1743.00')
        ->assertDontSee('Puede poner hasta')
        ->call('guardar')
        ->assertDispatched('factura-guardada');

    expect($factura->refresh()->a_cargo_del_seguro)->toBe('1743.00');
    quedaCuadrada($factura);

    /* Y devolver un renglón al paciente se lo baja al seguro. */
    $otra = abrirLaFactura($emitida)->assertSet('seguro', '1743.00');
    $otra->call('quienLoPaga', 'renglones', filaDelPrecio($otra, '800.00'), false)
        ->assertSet('seguro', '943.00')
        ->assertSet('calculo.no_cubre', '800.00');
});

it('🔴 pasar un renglon al seguro sube lo que pone, aunque hubiera autorizado solo una parte', function (): void {
    conLosRolesParaEditar();
    $convenio = unSeguroQueCubre('1.0000');
    $excluido = loQueNoCubre($convenio, '200.0000');
    $cuenta = unaCuentaCon($convenio);
    conUnServicioDe($cuenta, '500.0000');
    app(RegistradorDeAutorizacion::class)->registrar($cuenta->refresh(), null, Monto::de('400'), null);

    abrirLaFactura(emitirParaEditar($cuenta))
        ->assertSet('seguro', '400.00')
        ->call('agregar', $excluido->id)
        ->assertSet('seguro', '400.00')
        ->call('quienLoPaga', 'nuevos', 0, true)
        ->assertSet('seguro', '600.00')
        ->assertSet('calculo.saldo', '0.00')
        /* Ida y vuelta: queda como estaba. */
        ->call('quienLoPaga', 'nuevos', 0, false)
        ->assertSet('seguro', '400.00');
});

it('🔴 el seguro cubre lo de su lista: lo demas lo dice el buscador y entra como copago', function (): void {
    conLosRolesParaEditar();
    $convenio = unSeguroQueCubre('1.0000');
    $emitida = unaFacturaDeSeguro(convenio: $convenio);
    $convenio->update(['cubre_por_defecto' => false]);

    $enLista = unServicioDe('300.0000');
    $enLista->update(['nombre' => 'ZAFIRO EN LISTA']);
    Tarifario::factory()->delItem($enLista)->a('250.0000')->create(['convenio_id' => $convenio->id]);
    $fuera = unServicioDe('80.0000');
    $fuera->update(['nombre' => 'ZAFIRO FUERA DE LISTA']);

    $modal = abrirLaFactura($emitida)->set('buscador.escaneo', 'ZAFIRO');

    expect($modal->viewData('encontrados'))->toHaveCount(2)
        ->and($modal->viewData('noCubre'))->toBe([$fuera->id]);

    $modal->call('agregar', $enLista->id)
        ->call('agregar', $fuera->id)
        ->assertSet('calculo.renglones.n0.nocubre', false)
        ->assertSet('calculo.renglones.n1.nocubre', true)
        ->assertSet('calculo.no_cubre', '80.00')
        ->assertSet('calculo.saldo', '80.00');
});

it('🔴 quien paga se cambia por renglon: lo que no cubre lo puede poner el seguro', function (): void {
    conLosRolesParaEditar();
    $convenio = unSeguroQueCubre('0.5000');
    $excluido = loQueNoCubre($convenio, '200.0000');
    $cuenta = unaCuentaCon($convenio);
    conUnServicioDe($cuenta, '500.0000');
    app(RegistradorDeAutorizacion::class)->registrar($cuenta->refresh(), null, Monto::de('500'), null);
    $emitida = emitirParaEditar($cuenta);
    $factura = $emitida['factura'];

    /* Nace del paciente; con un toque lo pone el seguro, entero. */
    abrirLaFactura($emitida)
        ->call('agregar', $excluido->id)
        ->assertSet('calculo.renglones.n0.nocubre', true)
        ->assertSet('calculo.saldo', '200.00')
        ->call('quienLoPaga', 'nuevos', 0, true)
        ->assertSet('calculo.renglones.n0.nocubre', false)
        ->assertSet('calculo.seguro', '700.00')
        ->assertSet('calculo.saldo', '0.00')
        ->call('guardar')
        ->assertDispatched('factura-guardada');

    expect($factura->refresh()->a_cargo_del_seguro)->toBe('700.00');
    quedaCuadrada($factura);

    /* Un descuento rehace los renglones, y no cambia quién los paga. */
    $modal = abrirLaFactura($emitida)
        ->set('datos.descuentos.servicios.motivo', 'cliente frecuente')
        ->set('datos.descuentos.servicios.valor', '10')
        ->assertSet('calculo.total', '630.00')
        ->assertSet('calculo.seguro', '630.00');

    /* Y al revés: uno que sí cubre se le puede dejar al paciente. */
    $modal->call('quienLoPaga', 'renglones', filaDelPrecio($modal, '500.00'), false)
        ->assertSet('calculo.seguro', '180.00')
        ->assertSet('calculo.saldo', '450.00')
        ->assertSet('calculo.no_cubre', '450.00')
        ->call('guardar')
        ->assertDispatched('factura-guardada');

    expect($factura->refresh()->total)->toBe('630.00')
        ->and($factura->a_cargo_del_seguro)->toBe('180.00')
        ->and($factura->comentarios)->toContain('COPAGO: L 450.00');
    quedaCuadrada($factura);
});

it('🔴 si el seguro habia autorizado menos, lo que se agrega no se le carga solo', function (): void {
    $cuenta = unaCuentaCon(unSeguroQueCubre('1.0000'));
    conUnServicioDe($cuenta, '500.0000');
    app(RegistradorDeAutorizacion::class)->registrar($cuenta->refresh(), null, Monto::de('400'), null);
    ['factura' => $factura, 'quien' => $quien] = emitirParaEditar($cuenta);

    editarLaFactura($factura, $quien, [
        'nuevos' => [['item_id' => unServicioDe('100.0000')->id, 'cantidad' => '1', 'precio' => null]],
    ], FormaDePago::Efectivo);

    expect($factura->refresh()->total)->toBe('600.00')
        ->and($factura->a_cargo_del_seguro)->toBe('400.00');
    quedaCuadrada($factura);
});

// ── Lo que no se puede ────────────────────────────────────────────────

it('🔴 solo las de seguro: ni contado ni reembolso', function (string $estado): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro(convenio: match ($estado) {
        'contado' => Convenio::factory()->contado()->create(),
        default   => Convenio::factory()->reembolso()->create(['rtn' => '08019001234567']),
    });
    $escrita = comoEstaEscrita($factura);
    Permission::findOrCreate('Editar:Factura', 'web');
    $quien->givePermissionTo('Editar:Factura');

    expect(fn () => editarLaFactura($factura, $quien, ['nota' => 'X']))->toThrow(FacturaException::class, 'paga un seguro')
        ->and(Gate::forUser($quien->refresh())->allows('editar', $factura))->toBeFalse()
        ->and(comoEstaEscrita($factura))->toEqual($escrita);
})->with(['contado', 'reembolso']);

it('🔴 declarada o anulada no se edita', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();

    config(['sihla.facturacion.edicion_hasta' => '2027-12-31']);
    $this->travelTo('2027-01-10 08:00:00');
    expect(fn () => editarLaFactura($factura, $quien, ['nota' => 'X']))->toThrow(FacturaException::class, 'declar');

    $this->travelTo('2026-12-22 08:00:00');
    app(EmisorDeFactura::class)->anular($factura, 'Salió mal impresa', $quien->id);
    expect(fn () => editarLaFactura($factura, $quien, ['nota' => 'X']))->toThrow(FacturaException::class, 'anulada');
});

it('exonerado pide la constancia, sin renglones no se guarda y un numero raro tampoco', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();
    $exonerado = unServicioDe('120.0000');
    $exonerado->update(['regimen_isv' => RegimenIsv::Exonerado]);
    $escrita = comoEstaEscrita($factura);

    foreach ([
        'constancia'               => ['nuevos' => [['item_id' => $exonerado->id, 'cantidad' => '1', 'precio' => null]]],
        'sin renglones'            => ['renglones' => [], 'nuevos' => []],
        'No se entiende el precio' => ['renglones' => renglonesDeLaEdicion($factura, '500.00', ['precio' => 'quinientos'])],
    ] as $mensaje => $cambios) {
        expect(fn () => editarLaFactura($factura, $quien, $cambios))->toThrow(FacturaException::class, $mensaje);
    }

    expect(comoEstaEscrita($factura))->toEqual($escrita);
});

it('🔴 no acepta un cargo de otra cuenta', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();

    auth()->forgetUser();
    $otra = unaCuentaCon(unSeguroQueCubre('0.5000'));
    conUnServicioDe($otra, '999.0000');
    $this->actingAs($quien);
    $ajeno = DB::table('cargos')->where('cuenta_id', $otra->id)->value('id');

    expect(fn () => editarLaFactura($factura, $quien, [
        'renglones' => renglonesDeLaEdicion($factura, '500.00', ['cargo_id' => $ajeno]),
    ]))->toThrow(FacturaException::class, 'no es de esta cuenta');
});

it('🔴 dos personas a la vez: la segunda no pisa a ciegas', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();
    $loQueVeiaLaOtra = FormularioDeCorreccion::llenar($factura);

    editarLaFactura($factura, $quien, ['renglones' => renglonesDeLaEdicion($factura, '500.00', ['precio' => '450'])]);

    expect(fn () => app(EditorDeFactura::class)->editar($factura, $loQueVeiaLaOtra, $quien))
        ->toThrow(FacturaException::class, 'mientras la editabas')
        ->and($factura->refresh()->total)->toBe('750.00');
});

// ── La base se defiende sola ──────────────────────────────────────────

it('🔴 por fuera del sistema la base sigue sin dejar tocarla', function (string $sql): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();
    editarLaFactura($factura, $quien, ['nota' => 'ya se editó una vez']);

    expect(fn () => DB::transaction(fn () => DB::statement(str_replace(':id', (string) $factura->id, $sql))))
        ->toThrow(QueryException::class, 'no se');
})->with([
    'el cliente'        => "UPDATE facturas SET cliente_nombre = 'OTRO CLIENTE' WHERE id = :id",
    'el total'          => 'UPDATE facturas SET total = total + 1, exento = exento + 1, bruto = bruto + 1 WHERE id = :id',
    'un renglón'        => "UPDATE factura_lineas SET descripcion = 'OTRA COSA' WHERE factura_id = :id",
    'borrar un renglón' => 'DELETE FROM factura_lineas WHERE factura_id = :id',
    'agregar uno más'   => "INSERT INTO factura_lineas (factura_id, descripcion, cantidad, precio_unitario, bruto, regimen_isv, exento, total)
                            VALUES (:id, 'DE MAS', 1, 10, 10, 'exento', 10, 10)",
    'borrar la copia' => 'DELETE FROM factura_copias WHERE factura_id = :id',
]);

it('🔴 ni editandola cambian el numero, el CAI o la fecha', function (string $cambio): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();
    editarLaFactura($factura, $quien, ['nota' => 'x']);
    $copia = FacturaCopia::query()->firstOrFail();

    expect(fn () => DB::transaction(function () use ($factura, $copia, $cambio): void {
        DB::select("SELECT set_config('sihla.edicion_factura', ?, true)", [(string) $copia->id]);
        DB::statement("UPDATE facturas SET {$cambio} WHERE id = {$factura->id}");
    }))->toThrow(QueryException::class, 'no cambian');
})->with(["numero = '000-001-01-00009999'", "cai = 'OTRO-CAI'", "emitida_en = '2020-01-01 10:00:00'", "fecha_operacion = '2020-01-01'"]);

it('🔴 antes de cambiarla queda guardado como estaba', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();

    editarLaFactura($factura, $quien, ['renglones' => renglonesDeLaEdicion($factura, '500.00', ['precio' => '450'])]);

    $copia = FacturaCopia::query()->sole();

    expect($copia->factura_id)->toBe($factura->id)
        ->and($copia->factura['total'])->toBe('800.00')
        ->and($copia->guardada_por)->toBe($quien->id)
        ->and(array_column($copia->renglones, 'total'))->toEqualCanonicalizing(['500.00', '300.00']);
});

// ── El plazo ──────────────────────────────────────────────────────────

it('🔴 vale hasta el ultimo segundo del 31 de diciembre, hora de Honduras', function (string $cuando, bool $abierto): void {
    $this->travelTo($cuando);

    expect(PlazoDeEdicion::abierto())->toBe($abierto);
})->with([
    ['2026-12-31T23:59:59-06:00', true],
    ['2027-01-01T00:00:00-06:00', false],
    'ya es 1 de enero en UTC, pero no acá' => ['2027-01-01T03:00:00+00:00', true],
]);

// ── Quién puede, y el modal ───────────────────────────────────────────

function conLosRolesParaEditar(): void
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->seed(RoleSeeder::class);

    foreach (['Factura', 'Cuenta', 'Cargo', 'Abono'] as $sujeto) {
        foreach (MatrizDePermisosSeeder::ACCIONES as $accion) {
            Permission::findOrCreate("{$accion}:{$sujeto}", 'web');
        }
    }

    test()->seed(MatrizDePermisosSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

/**
 * @param array{factura: Factura, quien: User} $emitida
 *
 * @return Testable<ModalDeFactura>
 */
function abrirLaFactura(array $emitida): Testable
{
    $emitida['quien']->assignRole('direccion');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return Livewire::test(ModalDeFactura::class, ['factura' => $emitida['factura']->id]);
}

/**
 * En qué fila quedó el renglón de ese precio.
 *
 * @param Testable<ModalDeFactura> $modal
 */
function filaDelPrecio(Testable $modal, string $precio): int
{
    return (int) collect((array) $modal->get('datos.renglones'))
        ->search(static fn (mixed $fila): bool => is_array($fila) && $fila['precio'] === $precio);
}

it('🔴 es de direccion; caja y auditoria no', function (string $rol, bool $puede): void {
    conLosRolesParaEditar();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();
    $quien->assignRole($rol);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    expect(Gate::forUser($quien)->allows('editar', $factura))->toBe($puede);

    $modal = Livewire::test(ModalDeFactura::class, ['factura' => $factura->id]);
    $puede ? $modal->assertOk() : $modal->assertForbidden();
})->with([['direccion', true], ['caja', false], ['auditoria', false]]);

it('🔴 si le quitan el permiso con el modal abierto, el servidor ya no le hace caso', function (): void {
    conLosRolesParaEditar();
    $emitida = unaFacturaDeSeguro();
    $modal = abrirLaFactura($emitida);

    $emitida['quien']->syncRoles(['caja']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($emitida['quien']->fresh());

    $modal->call('guardar')->assertForbidden();
});

it('🔴 el lapiz abre la factura, se cambia y se guarda la misma', function (): void {
    conLosRolesParaEditar();
    $emitida = unaFacturaDeSeguro();
    ['factura' => $factura, 'cuenta' => $cuenta] = $emitida;
    $modal = abrirLaFactura($emitida);

    Livewire::test(ListFacturas::class)
        ->mountTableAction('editar', $factura)
        ->assertMountedActionModalSee($cuenta->numero)
        ->assertSeeLivewire(ModalDeFactura::class);

    $fila = filaDelPrecio($modal, '500.00');

    $modal->assertSee(['Factura '.$factura->numero, '21/12/2026 · 10:00'])
        ->assertDontSee(['orrador', 'mitir', 'Anular', 'Exento', 'ISV'])
        ->set("datos.renglones.{$fila}.precio", '600')
        ->assertSet('sucio', true)
        ->assertSet('calculo.total', '900.00');

    /* Hasta «Guardar» no cambia nada. */
    expect($factura->refresh()->total)->toBe('800.00');

    $modal->call('guardar')
        ->assertNotified('Factura '.$factura->numero.' guardada')
        ->assertDispatched('factura-guardada');

    expect($factura->refresh()->total)->toBe('900.00')->and(Factura::query()->count())->toBe(1);
    quedaCuadrada($factura);
});

it('🔴 si al paciente le queda algo, el boton dice que lo cobra', function (): void {
    conLosRolesParaEditar();
    $emitida = unaFacturaDeSeguro(['1000.0000'], unSeguroQueCubre('0.5000'));
    $factura = $emitida['factura'];
    $modal = abrirLaFactura($emitida);

    $modal->set('datos.renglones.0.precio', '1200')
        ->assertSee(['Paga el paciente', 'Cobrar L. 100.00 y guardar'])
        ->assertSet('cierre.cobrar_con', FormaDePago::Efectivo->value)
        ->assertDontSee('¿A qué banco?');

    /* Transferencia pide el banco ahí mismo, y sin decirlo no cobra nada. */
    $modal->set('cierre.cobrar_con', FormaDePago::Transferencia->value)
        ->assertSee('¿A qué banco?')
        ->call('guardar')
        ->assertNotified('No se guardó');
    expect($factura->refresh()->total)->toBe('1000.00');

    $modal->set('cierre.cobrar_con', FormaDePago::Efectivo->value)->call('guardar')->assertDispatched('factura-guardada');
    expect($factura->refresh()->total)->toBe('1200.00');
    quedaCuadrada($factura);
});

it('🔴 el buscador agrega, suma lo repetido, y − + y ✕ mueven el total de una vez', function (): void {
    conLosRolesParaEditar();
    $emitida = unaFacturaDeSeguro();
    $nuevo = unServicioDe('120.0000');
    $modal = abrirLaFactura($emitida);

    $modal->call('entrar', $nuevo->codigo)
        ->assertSet('datos.nuevos.0.item_id', $nuevo->id)
        ->assertSet('buscador.escaneo', null)
        ->assertSet('calculo.total', '920.00')
        ->call('entrar', $nuevo->codigo)
        ->assertSet('datos.nuevos.0.cantidad', '2')
        ->assertCount('datos.nuevos', 1)
        ->assertSet('calculo.total', '1040.00')
        ->call('restarUno', 'nuevos', 0)
        ->assertSet('calculo.total', '920.00')
        /* El último no se resta: para eso está la ✕. */
        ->call('restarUno', 'nuevos', 0)
        ->assertSet('datos.nuevos.0.cantidad', '1')
        ->call('quitar', 'nuevos', 0)
        ->assertCount('datos.nuevos', 0)
        ->assertSet('calculo.total', '800.00')
        ->call('entrar', 'NO EXISTE ESTO')
        ->assertSee('No hay nada con');
});

it('🔴 los descuentos son los tres de la cuenta: se ponen, se cambian y se quitan', function (): void {
    conLosRolesParaEditar();
    $emitida = unaFacturaDeSeguro();
    $factura = $emitida['factura'];
    $modal = abrirLaFactura($emitida);
    $fila = filaDelPrecio($modal, '500.00');

    /* Sin decir por qué todavía no rebaja, y no deja guardar. */
    $modal->assertSee('Poner un descuento')
        ->set('datos.descuentos.servicios.valor', '10')
        ->assertSet('calculo.total', '800.00')
        ->assertSee('Falta decir por qué')
        ->call('guardar')
        ->assertNotified('No se guardó')
        ->set('datos.descuentos.servicios.motivo', 'lo autorizó la doctora')
        ->assertSet('calculo.total', '720.00')
        ->assertSet('calculo.descuentos', '80.00')
        ->assertSet('calculo.aplicados.servicios', '10 %')
        ->assertSee('− 50.00');

    /* Como en la cuenta: lo que cambia o entra después también lo lleva. */
    $modal->set("datos.renglones.{$fila}.cantidad", '2')
        ->assertSet('calculo.total', '1170.00')
        ->call('agregar', unServicioDe('100.0000')->id)
        ->assertSet('calculo.total', '1260.00')
        ->call('quitar', 'nuevos', 0)
        ->set("datos.renglones.{$fila}.cantidad", '1');

    /* De % a L: vacía, espera el número y lo reparte. */
    $modal->call('cambiarModoDelDescuento', 'servicios', 'monto')
        ->assertSet('calculo.total', '800.00')
        ->assertSet('calculo.maximos.servicios', '800.00')
        ->set('datos.descuentos.servicios.valor', '80.01')
        ->assertSet('calculo.total', '719.99')
        ->call('guardar')
        ->assertDispatched('factura-guardada');

    $cuenta = $emitida['cuenta']->refresh();

    expect($factura->refresh()->total)->toBe('719.99')
        ->and($factura->descuento_comercial)->toBe('80.01')
        ->and($cuenta->descuento_servicios_monto)->toBe('80.01')
        ->and($cuenta->motivo_descuento_servicios)->toBe('LO AUTORIZÓ LA DOCTORA');
    quedaCuadrada($factura);

    /* Al volver a abrirla trae puesto el que tenía. */
    abrirLaFactura(['factura' => $factura, 'quien' => $emitida['quien']])
        ->assertSet('datos.descuentos.servicios.valor', '80.01')
        ->assertSet('datos.descuentos.servicios.modo', 'monto')
        ->assertSet('calculo.total', '719.99')
        ->set('datos.descuentos.servicios.valor', '')
        ->assertSet('calculo.total', '800.00')
        ->call('guardar');

    expect($factura->refresh()->total)->toBe('800.00')->and($cuenta->refresh()->descuento_servicios_monto)->toBeNull();
    quedaCuadrada($factura);
});

it('🔴 el descuento de ley que ya llevaba se ve puesto en su columna, y sigue al agregar', function (): void {
    conLosRolesParaEditar();
    (new DescuentosLegalesSeeder)->run();

    $convenio = unSeguroQueCubre('1.0000');
    $convenio->update(['base_descuento_legal' => BaseDelDescuentoLegal::SobreElTotalFacturado]);
    $cuenta = unaCuentaCon($convenio, edad: 82);
    $examen = unServicioDe('500.0000');
    $examen->update(['categoria_legal_descuento' => CategoriaLegalDeDescuento::RadiologiaYLaboratorio]);
    app(RegistradorDeCargo::class)->registrar($cuenta, new LineaDeCargo($examen->refresh(), Decimal::de('1'), (string) Str::uuid()));
    $emitida = emitirParaEditar($cuenta);
    $modal = abrirLaFactura($emitida);

    $modal->assertSet('calculo.total', '300.00')
        ->assertSet('calculo.de_ley', ['servicios' => '40 %'])
        ->assertSeeHtml('Servicios <strong>40 %</strong> de ley')
        ->assertSeeHtml('<span class="dsc-estado">40 % de ley</span>')
        ->assertDontSee('Ninguno')
        /* El de ley no se escribe en el campo: ahí va lo que se le suma. */
        ->assertSet('datos.descuentos.servicios.valor', null)
        ->set('datos.descuentos.servicios.motivo', 'lo autorizó la doctora')
        ->set('datos.descuentos.servicios.valor', '10')
        ->assertSet('calculo.total', '250.00')
        ->assertSeeInOrder(['40 % de ley', '10 % aplicado'])
        ->call('guardar')
        ->assertDispatched('factura-guardada');

    /* Al volver a abrirla están los dos. */
    abrirLaFactura($emitida)
        ->assertSet('datos.descuentos.servicios.valor', '10')
        ->assertSet('calculo.de_ley', ['servicios' => '40 %'])
        ->assertSet('calculo.aplicados.servicios', '10 %');

    /* La de una medicina va en Farmacia, no en Servicios. */
    $medicina = unMedicamentoDeStockInfinito();
    $medicina->update(['categoria_legal_descuento' => CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico]);
    $modal = abrirLaFactura($emitida)->call('agregar', $medicina->id);

    expect(array_keys($modal->get('calculo')['de_ley']))->toEqualCanonicalizing(['servicios', 'farmacia']);
});

it('🔴 el descuento de farmacia rebaja solo lo de farmacia, con el tope de la cuenta', function (): void {
    conLosRolesParaEditar();
    $cuenta = unaCuentaCon(unSeguroQueCubre('1.0000'));
    $almacen = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['sede_id' => $cuenta->sede_id]);
    $item = unMedicamentoDeStockInfinito(infinito: false);
    recibirParaElStockInfinito($item, $almacen, '20');
    cargarConStockInfinito($cuenta, $item, '3', $almacen);
    conUnServicioDe($cuenta, '500.0000');
    $emitida = emitirParaEditar($cuenta);
    $cuando = Cargo::query()->where('cuenta_id', $cuenta->id)->where('item_id', $item->id)->firstOrFail()->ocurrido_en;
    $modal = abrirLaFactura($emitida);

    $modal->set('datos.descuentos.farmacia.motivo', 'cliente frecuente')
        ->set('datos.descuentos.farmacia.valor', '10')
        ->assertSet('calculo.total', '527.00')
        ->set('datos.descuentos.farmacia.valor', '95')
        ->assertSet('calculo.total', null);
    expect($modal->get('calculo.aviso'))->toBeString();

    $modal->set('datos.descuentos.farmacia.valor', '10')->call('guardar')->assertDispatched('factura-guardada');

    $nuevo = Cargo::query()->where('cuenta_id', $cuenta->id)->where('item_id', $item->id)->latest('id')->firstOrFail();

    expect(elSaldoDe($item, $almacen))->toBe('17.0000')
        ->and($nuevo->descuento_comercial)->toBe('3.00')
        ->and($nuevo->ocurrido_en->equalTo($cuando))->toBeTrue();
    quedaCuadrada($emitida['factura']);
});

it('🔴 rebajar honorarios es solo de quien puede en la cuenta', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro(['1000.0000']);
    Item::query()->update(['tipo' => TipoItem::Honorario]);
    $rebaja = ['descuentos' => ['honorarios' => ['modo' => 'porcentaje', 'valor' => '10', 'motivo' => 'LO PIDIÓ EL MÉDICO']]];

    expect(fn () => editarLaFactura($factura, $quien, $rebaja))->toThrow(FacturaException::class, 'solo lo hace dirección');

    Permission::findOrCreate('DescontarHonorarios:Cuenta', 'web');
    $quien->givePermissionTo('DescontarHonorarios:Cuenta');
    editarLaFactura($factura, $quien->refresh(), $rebaja);

    expect($factura->refresh()->total)->toBe('900.00');
});

it('🔴 un medicamento sin existencia no suma, dice por que y no deja guardar', function (): void {
    conLosRolesParaEditar();
    $emitida = unaFacturaDeSeguro();
    $almacen = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['sede_id' => $emitida['factura']->sede_id]);
    $item = unMedicamentoDeStockInfinito(infinito: false);
    $modal = abrirLaFactura($emitida);

    $modal->call('agregar', $item->id)
        ->assertSet('calculo.total', '800.00')
        ->assertSee('no hay existencia en ningún estante')
        ->call('guardar')
        ->assertNotified('No se guardó');

    recibirParaElStockInfinito($item, $almacen, '20');

    $modal->set('datos.nuevos.0.almacen_id', (string) $almacen->id)->assertSet('calculo.total', '810.00');
    expect(elSaldoDe($item, $almacen))->toBe('20.0000');
});

it('🔴 lo que se ve en el modal es lo que queda en la factura', function (): void {
    conLosRolesParaEditar();
    $emitida = unaFacturaDeSeguro();
    $modal = abrirLaFactura($emitida);
    $fila = filaDelPrecio($modal, '500.00');
    $gravado = unServicioDe('99.9900');
    $gravado->update(['regimen_isv' => RegimenIsv::Gravado15]);

    $modal->set("datos.renglones.{$fila}.precio", '512.35')
        ->call('agregar', $gravado->id)
        ->set('datos.descuentos.servicios.motivo', 'convenio con la empresa')
        ->set('datos.descuentos.servicios.valor', '7.5');
    $visto = (array) $modal->get('calculo');
    $modal->call('guardar')->assertDispatched('factura-guardada');

    $factura = $emitida['factura']->refresh();

    foreach (['total', 'isv', 'gravado', 'exento', 'bruto'] as $cual) {
        expect($factura->getAttribute($cual))->toBe($visto[$cual], $cual);
    }

    quedaCuadrada($factura);
});

it('🔴 vencido el plazo no hay lapiz y el modal no abre ni guarda, ni para el super admin', function (string $rol): void {
    conLosRolesParaEditar();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro();
    $quien->assignRole($rol);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $escrita = comoEstaEscrita($factura);
    $abierto = Livewire::test(ModalDeFactura::class, ['factura' => $factura->id])->set('datos.cliente_nombre', 'OTRO');

    $this->travelTo('2027-01-01 00:00:01');

    Livewire::test(ListFacturas::class)
        ->assertTableActionHidden('editar', $factura)
        ->assertTableActionVisible('anular', $factura);
    Livewire::test(ModalDeFactura::class, ['factura' => $factura->id])->assertForbidden();

    /* La pestaña que quedó abierta desde antes de medianoche. */
    $abierto->call('guardar')->assertNotified('No se guardó');

    expect(comoEstaEscrita($factura))->toEqual($escrita)
        ->and($factura->refresh()->estado)->toBe(EstadoFactura::Emitida);
})->with(['direccion', 'super_admin']);

it('la de contado no tiene lapiz', function (): void {
    conLosRolesParaEditar();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaDeSeguro(convenio: Convenio::factory()->contado()->create());
    $quien->assignRole('direccion');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListFacturas::class)
        ->assertTableActionHidden('editar', $factura)
        ->assertTableActionVisible('anular', $factura);
});
