<?php

declare(strict_types=1);

use App\Domain\Enums\BaseDelDescuentoLegal;
use App\Domain\Enums\BloqueoFiscal;
use App\Domain\Enums\EstadoCargo;
use App\Domain\Enums\EstadoCuenta;
use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoIdentificador;
use App\Domain\Exceptions\FacturaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\CorreccionDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Domain\ValueObjects\Monto;
use App\Filament\Resources\Facturas\Pages\EditFactura;
use App\Filament\Resources\Facturas\Pages\ListFacturas;
use App\Models\Abono;
use App\Models\Almacen;
use App\Models\Cargo;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\FacturaEdicion;
use App\Models\ItemPresentacion;
use App\Models\RangoCai;
use App\Models\Tarifario;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Services\EditorDeFactura;
use App\Services\EmisorDeFactura;
use App\Services\RegistradorDeCargo;
use App\Services\RestriccionFiscalDeFactura;
use App\Support\CambiosDeLaFactura;
use App\Support\FormularioDeCorreccion;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
 * CORREGIR UNA FACTURA EMITIDA (ADR-0010, Mauricio, 21-dic-2026).
 *
 * Lo que este archivo cuida:
 *
 *   · la factura, los cargos y la cuenta dicen lo mismo después de corregir;
 *   · cada corrección deja su fila, y sin fila la base rechaza el cambio;
 *   · el número, el CAI y la fecha no cambian nunca;
 *   · ni el mes declarado ni el papel entregado se tocan, tenga el permiso
 *     que tenga quien lo intente;
 *   · si algo falla, no queda nada a medias.
 *
 * ⚠️ Ayudantes con nombre propio: con `--parallel` dos iguales chocan.
 */

beforeEach(function (): void {
    config(['sihla.facturacion.editar_emitidas' => true]);
});

/**
 * Una factura de esos servicios, con el paciente al día.
 *
 * @param list<numeric-string> $precios
 *
 * @return array{factura: Factura, cuenta: Cuenta, quien: User}
 */
function unaFacturaParaCorregir(array $precios = ['500.0000', '300.0000'], ?Convenio $convenio = null): array
{
    $cuenta = unaCuentaCon($convenio ?? Convenio::factory()->contado()->create([
        'base_descuento_legal' => BaseDelDescuentoLegal::SobreElTotalFacturado,
    ]));

    foreach ($precios as $precio) {
        conUnServicioDe($cuenta, $precio);
    }

    return emitirParaCorregir($cuenta);
}

/**
 * @return array{factura: Factura, cuenta: Cuenta, quien: User}
 */
function emitirParaCorregir(Cuenta $cuenta): array
{
    $quien = User::factory()->create(['is_active' => true, 'sede_id' => $cuenta->sede_id]);
    test()->actingAs($quien);

    $cuenta->refresh();

    /* Con su turno abierto: la diferencia de una corrección también cae en una gaveta. */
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
        cliente: new ClienteDeFactura('JUAN PEREZ', '0801199012345', TipoIdentificador::Dni),
        quien: $quien->id,
    );

    return ['factura' => $factura->refresh(), 'cuenta' => $cuenta->refresh(), 'quien' => $quien];
}

/**
 * La corrección que sale de la pantalla sin tocar nada, con lo que se
 * cambie encima.
 *
 * @param array<string, mixed> $cambios
 */
function laCorreccion(Factura $factura, array $cambios = []): CorreccionDeFactura
{
    return FormularioDeCorreccion::leer($factura, array_merge(FormularioDeCorreccion::llenar($factura), [
        'motivo'               => 'Se cobró mal en el mostrador',
        'papel_en_el_hospital' => true,
    ], $cambios), (int) $factura->ediciones()->max('version'));
}

/**
 * Los renglones como los llena la pantalla, con el del precio dado cambiado.
 *
 * @param array<string, mixed> $cambio
 *
 * @return list<array<string, mixed>>
 */
function losRenglonesCon(Factura $factura, string $precio, array $cambio): array
{
    /** @var list<array<string, mixed>> $renglones */
    $renglones = FormularioDeCorreccion::llenar($factura)['renglones'];

    return array_map(
        static fn (array $fila): array => $fila['precio'] === $precio ? array_merge($fila, $cambio) : $fila,
        $renglones,
    );
}

/** @param array<string, mixed> $cambios */
function corregirla(Factura $factura, User $quien, array $cambios): Factura
{
    app(EditorDeFactura::class)->editar($factura, laCorreccion($factura, $cambios), $quien);

    return $factura->refresh();
}

/** Factura, renglones, cargos y cuenta dicen el mismo total, y todo quedó cerrado. */
function todoCuadra(Factura $factura): void
{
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

// ── El cliente ────────────────────────────────────────────────────────

it('🔴 corrige el cliente y su RTN sin mover un centavo ni la identidad fiscal', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaCorregir();
    $fijas = ['numero', 'correlativo', 'cai', 'rango_cai_id', 'emitida_en', 'fecha_operacion', 'total', 'comentarios'];
    $antes = $factura->only($fijas);
    $cargos = Cargo::query()->where('cuenta_id', $cuenta->id)->count();

    $factura = corregirla($factura, $quien, [
        'cliente_nombre'         => 'Inversiones Pérez',
        'cliente_documento_tipo' => TipoIdentificador::Rtn->value,
        'cliente_documento'      => '08011990123456',
    ]);

    expect($factura->cliente_nombre)->toBe('INVERSIONES PÉREZ')
        ->and($factura->cliente_documento)->toBe('08011990123456')
        ->and($factura->cliente_documento_tipo)->toBe(TipoIdentificador::Rtn)
        ->and($factura->only($fijas))->toEqual($antes)
        ->and(Cargo::query()->where('cuenta_id', $cuenta->id)->count())->toBe($cargos)
        ->and(RangoCai::query()->findOrFail($factura->rango_cai_id)->siguiente)->toBe($factura->correlativo + 1);

    todoCuadra($factura);
});

// ── Los renglones ─────────────────────────────────────────────────────

it('🔴 cambia cantidad, precio y descuento, y los cargos y la cuenta quedan iguales a la factura', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaCorregir();

    $factura = corregirla($factura, $quien, [
        'renglones' => losRenglonesCon($factura, '500.00', ['cantidad' => '2', 'precio' => '200', 'descuento' => '50']),
    ]);

    expect($factura->total)->toBe('650.00')
        ->and($factura->bruto)->toBe('700.00')
        ->and($factura->descuento_comercial)->toBe('50.00')
        ->and($cuenta->refresh()->saldoPendienteDelPaciente()->redondeado(2))->toBe('-150.00');

    todoCuadra($factura);

    /* El cargo viejo sigue escrito, anulado y con su reversa. */
    expect($cuenta->cargos()->where('estado', EstadoCargo::Anulado->value)->count())->toBe(1)
        ->and($cuenta->cargos()->where('estado', EstadoCargo::Anulacion->value)->count())->toBe(1);
});

it('quita un renglon y agrega otro', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();
    $nuevo = unServicioDe('120.0000');

    $factura = corregirla($factura, $quien, [
        'renglones' => array_values(array_filter(
            FormularioDeCorreccion::llenar($factura)['renglones'],
            static fn (array $fila): bool => $fila['precio'] !== '300.00',
        )),
        'nuevos' => [['item_id' => $nuevo->id, 'cantidad' => '1', 'precio' => null, 'descuento' => null]],
    ]);

    expect($factura->total)->toBe('620.00')
        ->and($factura->detalle()->pluck('descripcion')->all())->toContain($nuevo->nombre);

    todoCuadra($factura);
});

it('🔴 cambia el impuesto de un renglon y el ISV cae en su casilla', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();

    $factura = corregirla($factura, $quien, [
        'renglones'  => losRenglonesCon($factura, '500.00', ['regimen_isv' => RegimenIsv::Gravado15->value]),
        'cobrar_con' => FormaDePago::Efectivo->value,
    ]);

    expect($factura->gravado_15)->toBe('500.00')
        ->and($factura->isv_15)->toBe('75.00')
        ->and($factura->exento)->toBe('300.00')
        ->and($factura->total)->toBe('875.00');

    todoCuadra($factura);
});

it('exonerado pide la constancia', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();
    $renglones = losRenglonesCon($factura, '500.00', ['regimen_isv' => RegimenIsv::Exonerado->value]);

    expect(fn () => corregirla($factura, $quien, ['renglones' => $renglones]))
        ->toThrow(FacturaException::class, 'constancia');

    $factura = corregirla($factura, $quien, ['renglones' => $renglones, 'cliente_constancia_exonerado' => 'E-2026-1']);

    expect($factura->exonerado)->toBe('500.00')->and($factura->total)->toBe('800.00');
    todoCuadra($factura);
});

it('🔴 la existencia sigue a la factura: tres cajas que eran dos devuelven una', function (): void {
    $cuenta = unaCuentaCon(Convenio::factory()->contado()->create());
    $almacen = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['sede_id' => $cuenta->sede_id]);
    $item = unMedicamentoDeStockInfinito(infinito: false);
    recibirParaElStockInfinito($item, $almacen, '20');
    cargarConStockInfinito($cuenta, $item, '3', $almacen);

    ['factura' => $factura, 'quien' => $quien] = emitirParaCorregir($cuenta);
    expect(elSaldoDe($item, $almacen))->toBe('17.0000');

    $lote = Cargo::query()->where('cuenta_id', $cuenta->id)->firstOrFail()->lote_id;
    $factura = corregirla($factura, $quien, ['renglones' => losRenglonesCon($factura, '10.00', ['cantidad' => '2'])]);

    $cargo = Cargo::query()->findOrFail($factura->detalle()->firstOrFail()->cargo_id);

    expect(elSaldoDe($item, $almacen))->toBe('18.0000')
        ->and($cargo->lote_id)->toBe($lote)
        ->and($factura->total)->toBe('20.00');

    todoCuadra($factura);
});

it('🔴 el envase sin abrir se corrige por envase y sin centavos perdidos', function (): void {
    $cuenta = unaCuentaCon(Convenio::factory()->contado()->create());
    $item = unMedicamentoDeStockInfinito();
    $caja = ItemPresentacion::factory()->create(['item_id' => $item->id, 'unidades_por_presentacion' => '1000']);

    app(RegistradorDeCargo::class)->registrar($cuenta, new LineaDeCargo(
        item: $item,
        cantidad: Decimal::de('1000'),
        claveIdempotencia: (string) Str::uuid(),
        presentacion: $caja,
        envases: Decimal::de('1'),
        precioCorregido: Monto::de(Decimal::de('333.33')->entre('1000')),
    ));

    ['factura' => $factura, 'quien' => $quien] = emitirParaCorregir($cuenta);
    expect($factura->total)->toBe('333.33');

    $factura = corregirla($factura, $quien, [
        'renglones'  => losRenglonesCon($factura, '333.33', ['cantidad' => '3']),
        'cobrar_con' => FormaDePago::Efectivo->value,
    ]);

    $linea = $factura->detalle()->firstOrFail();

    expect($linea->cantidad)->toBe('3.0000')
        ->and($linea->precio_unitario)->toBe('333.3300')
        ->and($factura->total)->toBe('999.99');
    todoCuadra($factura);
});

it('🔴 no deja la factura sin renglones ni acepta un cargo de otra', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();

    /* La otra cuenta es de otra sede: se arma sin nadie en sesión. */
    auth()->forgetUser();
    $otra = unaCuentaCon(unSeguroQueCubre('0.5000'));
    conUnServicioDe($otra, '999.0000');
    test()->actingAs($quien);

    $ajeno = Cargo::query()->withoutGlobalScopes()->where('cuenta_id', $otra->id)->firstOrFail();

    expect(fn () => corregirla($factura, $quien, ['renglones' => []]))->toThrow(FacturaException::class, 'sin renglones')
        ->and(fn () => corregirla($factura, $quien, [
            'renglones' => losRenglonesCon($factura, '500.00', ['cargo_id' => $ajeno->id]),
        ]))->toThrow(FacturaException::class);

    expect(DB::table('cargos')->where('id', $ajeno->id)->value('estado'))->toBe(EstadoCargo::Pendiente->value);
    todoCuadra($factura->refresh());
});

// ── La plata del paciente y la del seguro ─────────────────────────────

it('🔴 si falta cobrar no se guarda nada; con la forma de pago deja el recibo', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaCorregir();
    $cambio = ['renglones' => losRenglonesCon($factura, '500.00', ['precio' => '600'])];

    expect(fn () => corregirla($factura, $quien, $cambio))->toThrow(FacturaException::class, 'L 100.00');

    /* Ni un cargo de más, ni una fila de historial, ni la cuenta abierta. */
    expect(FacturaEdicion::query()->count())->toBe(0)
        ->and($cuenta->cargos()->count())->toBe(2)
        ->and($factura->refresh()->total)->toBe('800.00');
    todoCuadra($factura);

    $factura = corregirla($factura, $quien, $cambio + ['cobrar_con' => FormaDePago::Efectivo->value]);

    expect($factura->total)->toBe('900.00')
        ->and(Abono::query()->where('cuenta_id', $cuenta->id)->latest('id')->firstOrFail()->total)->toBe('100.00')
        ->and($cuenta->refresh()->saldoPendienteDelPaciente()->redondeado(2))->toBe('0.00');
    todoCuadra($factura);
});

it('🔴 con seguro al 100 % se agrega un renglon sin cobrarle al paciente, y sigue el RTN del seguro', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir(['1000.0000'], unSeguroQueCubre('1.0000'));

    $factura = corregirla($factura, $quien, [
        'cliente_documento' => '0801199099999',
        'nuevos'            => [['item_id' => unServicioDe('250.0000')->id, 'cantidad' => '2']],
    ]);

    expect($factura->total)->toBe('1500.00')
        ->and($factura->a_cargo_del_seguro)->toBe('1500.00')
        ->and($factura->cliente_documento)->toBe('08019001234567')
        ->and($factura->comentarios)->toContain('REEMBOLSO: L 1,500.00');
    todoCuadra($factura);
});

it('🔴 corregir el precio no saca el renglon de lo que cubre el seguro', function (): void {
    /* Este seguro solo cubre lo que tiene precio firmado con él. */
    $seguro = unSeguroQueCubre('1.0000');
    $seguro->update(['cubre_por_defecto' => false]);

    $cuenta = unaCuentaCon($seguro);
    $examen = unServicioDe('1200.0000');
    Tarifario::factory()->delItem($examen)->paraElConvenio($seguro)->a('1000.0000')->create();
    app(RegistradorDeCargo::class)->registrar($cuenta, new LineaDeCargo($examen, Decimal::de('1'), (string) Str::uuid()));

    ['factura' => $factura, 'quien' => $quien] = emitirParaCorregir($cuenta);
    $era = Cargo::query()->findOrFail($factura->detalle()->firstOrFail()->cargo_id);

    $factura = corregirla($factura, $quien, ['renglones' => losRenglonesCon($factura, '1000.00', ['precio' => '900'])]);
    $es = Cargo::query()->findOrFail($factura->detalle()->firstOrFail()->cargo_id);

    expect($es->tarifario_id)->toBe($era->tarifario_id)
        ->and($es->origen_precio->value)->toBe('precio_manual')
        ->and($factura->total)->toBe('900.00')
        ->and($factura->a_cargo_del_seguro)->toBe('900.00');
})->note('El cargo corregido conserva la fila del tarifario: de ella sale la cobertura.');

it('cambia cuanto pone el seguro', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaCorregir(['1000.0000'], unSeguroQueCubre('0.5000'));

    $factura = corregirla($factura, $quien, ['cubre_el_seguro' => '700']);

    expect($factura->total)->toBe('1000.00')
        ->and($factura->a_cargo_del_seguro)->toBe('700.00')
        ->and($cuenta->refresh()->total_paciente)->toBe('300.00')
        ->and($cuenta->saldoPendienteDelPaciente()->redondeado(2))->toBe('-200.00');
    todoCuadra($factura);
});

it('arriba del umbral sigue sin poder ser consumidor final', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir(['15000.0000']);

    expect(fn () => corregirla($factura, $quien, ['cliente_documento' => null, 'cliente_documento_tipo' => null]))
        ->toThrow(FacturaException::class, 'CONSUMIDOR FINAL');
});

// ── El historial ──────────────────────────────────────────────────────

it('🔴 cada correccion queda escrita con quien, cuando, y el antes y el despues', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaCorregir();

    $factura = corregirla($factura, $quien, ['renglones' => losRenglonesCon($factura, '500.00', ['precio' => '450'])]);
    $factura = corregirla($factura, $quien, ['cliente_nombre' => 'MARIA LOPEZ', 'motivo' => 'El nombre estaba mal']);

    $ediciones = $factura->ediciones()->get();
    $primera = $ediciones[0];
    $cambios = CambiosDeLaFactura::de($primera);

    expect($ediciones)->toHaveCount(2)
        ->and($primera->version)->toBe(1)
        ->and($primera->editada_por)->toBe($quien->id)
        ->and($primera->total_antes)->toBe('800.00')
        ->and($primera->total_despues)->toBe('750.00')
        ->and($primera->antes['lineas'])->toHaveCount(2)
        ->and(collect($cambios)->contains(fn (array $c): bool => str_contains($c['que'], '· precio') && $c['antes'] === 'L 500.00' && $c['ahora'] === 'L 450.00'))->toBeTrue()
        ->and(collect($cambios)->contains(fn (array $c): bool => $c['que'] === 'Total' && $c['ahora'] === 'L 750.00'))->toBeTrue()
        ->and(CambiosDeLaFactura::de($ediciones[1]))->toBe([
            ['que' => 'Cliente', 'antes' => 'JUAN PEREZ', 'ahora' => 'MARIA LOPEZ'],
        ])
        ->and(array_column($cuenta->refresh()->bitacoraDeCaja(), 'texto'))->toContain('Factura '.$factura->numero.' corregida');
});

it('sin cambios no hay correccion', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();

    expect(fn () => corregirla($factura, $quien, []))->toThrow(FacturaException::class, 'No cambiaste nada');
});

it('simular da el mismo numero y no guarda nada', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaCorregir();
    $correccion = laCorreccion($factura, [
        'renglones'            => losRenglonesCon($factura, '500.00', ['precio' => '600']),
        'motivo'               => null,
        'papel_en_el_hospital' => false,
    ]);

    $resultado = app(EditorDeFactura::class)->simular($factura, $correccion, $quien);

    expect($resultado->totalAhora->redondeado(2))->toBe('900.00')
        ->and($resultado->saldoDelPaciente->redondeado(2))->toBe('100.00')
        ->and($factura->refresh()->total)->toBe('800.00')
        ->and($cuenta->cargos()->count())->toBe(2)
        ->and(FacturaEdicion::query()->count())->toBe(0);
    todoCuadra($factura);
});

it('🔴 si alguien la corrigio antes no se le pisa el cambio', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();
    $vieja = laCorreccion($factura, ['cliente_nombre' => 'EL DE LA PESTAÑA VIEJA']);

    corregirla($factura, $quien, ['cliente_nombre' => 'MARIA LOPEZ']);

    expect(fn () => app(EditorDeFactura::class)->editar($factura, $vieja, $quien))
        ->toThrow(FacturaException::class, 'Alguien más');
});

// ── La base se defiende sola ──────────────────────────────────────────

it('🔴 sin su fila de historial la base rechaza el cambio, en la cabecera y en los renglones', function (string $sql): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();

    /* Que haya una corrección vieja no abre la puerta para otra. */
    corregirla($factura, $quien, ['cliente_nombre' => 'MARIA LOPEZ']);

    expect(fn () => DB::transaction(fn () => DB::statement(str_replace(':id', (string) $factura->id, $sql))))
        ->toThrow(QueryException::class, '«Editar factura»');
})->with([
    'el cliente'        => "UPDATE facturas SET cliente_nombre = 'OTRO CLIENTE' WHERE id = :id",
    'el total'          => 'UPDATE facturas SET total = total + 1, exento = exento + 1, bruto = bruto + 1 WHERE id = :id',
    'un renglón'        => "UPDATE factura_lineas SET descripcion = 'OTRA COSA' WHERE factura_id = :id",
    'borrar un renglón' => 'DELETE FROM factura_lineas WHERE factura_id = :id',
    'agregar uno más'   => "INSERT INTO factura_lineas (factura_id, descripcion, cantidad, precio_unitario, bruto, regimen_isv, exento, total)
                            VALUES (:id, 'DE MAS', 1, 10, 10, 'exento', 10, 10)",
]);

it('🔴 ni con una correccion abierta cambian el numero, el CAI, la fecha o el paciente', function (string $columna, string $valor): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();
    corregirla($factura, $quien, ['cliente_nombre' => 'MARIA LOPEZ']);
    $edicion = $factura->ediciones()->firstOrFail();

    expect(fn () => DB::transaction(function () use ($factura, $edicion, $columna, $valor): void {
        DB::select("SELECT set_config('sihla.edicion_factura', ?, true)", [(string) $edicion->id]);
        DB::table('facturas')->where('id', $factura->id)->update([$columna => $valor]);
    }))->toThrow(QueryException::class, 'no cambian');
})->with([
    ['numero', '000-001-01-00009999'],
    ['cai', 'OTRO-CAI'],
    ['fecha_operacion', '2020-01-01'],
    ['emitida_en', '2020-01-01 10:00:00'],
    ['paciente_nombre', 'OTRO PACIENTE'],
]);

it('el historial no se modifica ni se borra', function (string $sql): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();
    corregirla($factura, $quien, ['cliente_nombre' => 'MARIA LOPEZ']);

    expect(fn () => DB::transaction(fn () => DB::statement($sql)))->toThrow(QueryException::class, 'historial');
})->with(["UPDATE factura_ediciones SET motivo = 'OTRA COSA DISTINTA'", 'DELETE FROM factura_ediciones']);

// ── Lo fiscal ─────────────────────────────────────────────────────────

it('🔴 lo fiscal bloquea y dice que procedimiento toca', function (Closure $poner, BloqueoFiscal $esperado): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();
    $correccion = laCorreccion($factura, ['cliente_nombre' => 'MARIA LOPEZ']);
    $poner($factura, $quien);

    expect(app(RestriccionFiscalDeFactura::class)->bloqueoDe($factura->refresh()))->toBe($esperado)
        ->and(fn () => app(EditorDeFactura::class)->editar($factura, $correccion, $quien))
        ->toThrow(FacturaException::class, $esperado->queHacer());
})->with([
    'mes declarado' => [fn () => test()->travelTo(now()->addMonthsNoOverflow(1)->setDay(10)->setTime(8, 0)), BloqueoFiscal::PeriodoDeclarado],
    'entregada'     => [fn (Factura $factura) => app(RestriccionFiscalDeFactura::class)->marcarEntregada($factura), BloqueoFiscal::Entregada],
    'anulada'       => [fn (Factura $factura, User $quien) => app(EmisorDeFactura::class)->anular($factura, 'Salió mal impresa', $quien->id), BloqueoFiscal::Anulada],
    'apagada'       => [fn () => config(['sihla.facturacion.editar_emitidas' => false]), BloqueoFiscal::EdicionApagada],
]);

it('🔴 entregada no se deshace ni se corrige por la base', function (): void {
    ['factura' => $factura] = unaFacturaParaCorregir();
    app(RestriccionFiscalDeFactura::class)->marcarEntregada($factura);

    expect(fn () => DB::transaction(fn () => DB::table('facturas')->where('id', $factura->id)->update(['entregada_en' => null])))
        ->toThrow(QueryException::class, 'entregada')
        ->and(fn () => DB::transaction(fn () => DB::table('facturas')->where('id', $factura->id)->update(['cliente_nombre' => 'OTRO'])))
        ->toThrow(QueryException::class, 'entregó');
});

it('pide el motivo y que el papel no este afuera', function (array $cambio, string $mensaje): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();

    expect(fn () => corregirla($factura, $quien, ['cliente_nombre' => 'MARIA LOPEZ'] + $cambio))
        ->toThrow(FacturaException::class, $mensaje);
})->with([
    [['motivo' => 'mal'], 'diez caracteres'],
    [['papel_en_el_hospital' => false], 'fuera del hospital'],
]);

it('despues de corregirla se puede anular y volver a facturar', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaCorregir();
    corregirla($factura, $quien, ['renglones' => losRenglonesCon($factura, '500.00', ['precio' => '450'])]);

    app(EmisorDeFactura::class)->anular($factura->refresh(), 'Salió con el seguro equivocado', $quien->id);

    $otra = app(EmisorDeFactura::class)->emitir($cuenta->refresh(), new ClienteDeFactura('JUAN PEREZ'), $quien->id);

    expect($otra->total)->toBe('750.00')->and($otra->numero)->not->toBe($factura->numero);
});

// ── Quién puede, y la pantalla ────────────────────────────────────────

function conLosRolesDelHospital(): void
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

it('🔴 edita direccion; caja y auditoria no', function (string $rol, bool $puede): void {
    conLosRolesDelHospital();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();
    $quien->assignRole($rol);

    expect(Gate::forUser($quien)->allows('editar', $factura))->toBe($puede);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $pantalla = test()->actingAs($quien)->get(EditFactura::getUrl(['record' => $factura]));
    $puede ? $pantalla->assertOk() : $pantalla->assertForbidden();
})->with([['direccion', true], ['caja', false], ['auditoria', false]]);

it('🔴 la pantalla abre con la factura, calcula y guarda', function (): void {
    conLosRolesDelHospital();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();
    $quien->assignRole('direccion');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $pantalla = Livewire::test(EditFactura::class, ['record' => $factura->getRouteKey()]);
    $clave = '';

    foreach ((array) $pantalla->get('data.renglones') as $llave => $fila) {
        if (is_array($fila) && $fila['precio'] === '500.00') {
            $clave = (string) $llave;
        }
    }

    $pantalla
        ->assertSet('data.cliente_nombre', 'JUAN PEREZ')
        ->set("data.renglones.{$clave}.cantidad", '2')
        ->set("data.renglones.{$clave}.precio", '100')
        ->call('calcular')
        ->assertNotified('Quedaría en L 500.00');

    expect($factura->refresh()->total)->toBe('800.00');

    /* Sin motivo ni la confirmación del papel no guarda. */
    $pantalla->call('save')->assertHasFormErrors(['motivo', 'papel_en_el_hospital']);

    $pantalla
        ->fillForm(['motivo' => 'eran dos y no una', 'papel_en_el_hospital' => true])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Factura corregida');

    $factura->refresh();
    expect($factura->total)->toBe('500.00')
        ->and($factura->ediciones()->firstOrFail()->motivo)->toBe('ERAN DOS Y NO UNA');
    todoCuadra($factura);
});

it('la pantalla agrega un renglon eligiendo el producto', function (): void {
    conLosRolesDelHospital();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir(['1000.0000'], unSeguroQueCubre('1.0000'));
    $quien->assignRole('direccion');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(EditFactura::class, ['record' => $factura->getRouteKey()])
        ->fillForm(['motivo' => 'faltó un examen', 'papel_en_el_hospital' => true])
        ->set('data.nuevos', ['uno' => ['item_id' => null, 'cantidad' => '1', 'regimen_isv' => null, 'precio' => null, 'descuento' => null, 'forma' => null, 'almacen_id' => null, 'medico_id' => null]])
        ->set('data.nuevos.uno.item_id', unServicioDe('80.0000')->id)
        ->assertSet('data.nuevos.uno.regimen_isv', RegimenIsv::Exento->value)
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Factura corregida');

    expect($factura->refresh()->total)->toBe('1080.00');
    todoCuadra($factura);
});

it('la lista muestra el boton, el historial y la entrega', function (): void {
    conLosRolesDelHospital();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaCorregir();
    $quien->assignRole('direccion');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ListFacturas::class)
        ->assertTableActionVisible('editar', $factura)
        ->assertTableActionHidden('historial', $factura);

    corregirla($factura, $quien, ['cliente_nombre' => 'MARIA LOPEZ']);

    $lista = Livewire::test(ListFacturas::class)
        ->assertTableActionVisible('historial', $factura)
        ->mountTableAction('historial', $factura)
        ->assertMountedActionModalSee('SE COBRÓ MAL EN EL MOSTRADOR')
        ->unmountTableAction();

    $lista->callTableAction('entregar', $factura)->assertNotified('Factura '.$factura->numero.' entregada');

    Livewire::test(ListFacturas::class)
        ->assertTableActionHidden('editar', $factura)
        ->assertTableActionHidden('entregar', $factura);
});
