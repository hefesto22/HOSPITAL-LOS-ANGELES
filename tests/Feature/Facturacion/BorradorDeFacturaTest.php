<?php

declare(strict_types=1);

use App\Domain\Enums\BaseDelDescuentoLegal;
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
use App\Filament\Pages\CuentasAbiertas;
use App\Filament\Resources\FacturaBorradores\Pages\ListFacturaBorradores;
use App\Filament\Resources\Facturas\Pages\ListFacturas;
use App\Livewire\ModalDeBorrador;
use App\Models\Abono;
use App\Models\Almacen;
use App\Models\Cargo;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\FacturaBorrador;
use App\Models\Item;
use App\Models\Medico;
use App\Models\Persona;
use App\Models\RangoCai;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Services\EmisorDeBorrador;
use App\Services\EmisorDeFactura;
use App\Support\AtencionesDelPaciente;
use App\Support\FormularioDeCorreccion;
use App\Support\PlazoDeBorradores;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
 * EL BORRADOR DE FACTURA (ADR-0010, Mauricio, 21-dic-2026).
 *
 * Lo que este archivo cuida:
 *
 *   · guardar un borrador no mueve nada más y no deja historial;
 *   · la factura emitida no cambia nunca: se anula y sale otra;
 *   · la factura nueva, los cargos, la cuenta y el estante dicen lo mismo;
 *   · si algo falla, la factura vieja sigue viva;
 *   · desde el 1 de enero de 2027 no hay botón, pantalla ni servicio.
 *
 * ⚠️ Con la fecha fija: después del plazo estas pruebas tienen que seguir
 * corriendo.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-21 10:00:00');
});

/**
 * Una factura de esos servicios, con el paciente al día.
 *
 * @param list<numeric-string> $precios
 *
 * @return array{factura: Factura, cuenta: Cuenta, quien: User}
 */
function unaFacturaParaElBorrador(array $precios = ['500.0000', '300.0000'], ?Convenio $convenio = null): array
{
    $cuenta = unaCuentaCon($convenio ?? Convenio::factory()->contado()->create([
        'base_descuento_legal' => BaseDelDescuentoLegal::SobreElTotalFacturado,
    ]));

    foreach ($precios as $precio) {
        conUnServicioDe($cuenta, $precio);
    }

    return emitirParaElBorrador($cuenta);
}

/**
 * @return array{factura: Factura, cuenta: Cuenta, quien: User}
 */
function emitirParaElBorrador(Cuenta $cuenta): array
{
    $quien = User::factory()->create(['is_active' => true, 'sede_id' => $cuenta->sede_id]);
    test()->actingAs($quien);

    $cuenta->refresh();

    /* Con su turno abierto: la diferencia del borrador también cae en una gaveta. */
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
 * Lo que manda la pantalla: el borrador como se ve, con lo que se cambie.
 *
 * @param array<string, mixed> $cambios
 */
function guardarElBorrador(FacturaBorrador $borrador, User $quien, array $cambios = []): ?string
{
    return app(EmisorDeBorrador::class)->guardar(
        $borrador,
        array_merge(FormularioDeCorreccion::llenar($borrador), $cambios),
        $quien,
    );
}

/**
 * Los renglones del borrador, con el del precio dado cambiado.
 *
 * @param array<string, mixed> $cambio
 *
 * @return list<array<string, mixed>>
 */
function renglonesDelBorrador(FacturaBorrador $borrador, string $precio, array $cambio): array
{
    /** @var list<array<string, mixed>> $renglones */
    $renglones = FormularioDeCorreccion::llenar($borrador)['renglones'];

    return array_map(
        static fn (array $fila): array => $fila['precio'] === $precio ? array_merge($fila, $cambio) : $fila,
        $renglones,
    );
}

/** De la factura vieja a la nueva, por el borrador. */
function reemitirCon(Factura $factura, User $quien, callable $cambios, ?FormaDePago $cobrarCon = null): Factura
{
    $servicio = app(EmisorDeBorrador::class);
    $borrador = $servicio->deLaFactura($factura);
    guardarElBorrador($borrador, $quien, $cambios($borrador));

    $nueva = $servicio->emitir($borrador, $quien, 'Se cobró mal en el mostrador', $cobrarCon)->factura;
    assert($nueva instanceof Factura);

    return $nueva->refresh();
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

// ── Guardar es guardar ────────────────────────────────────────────────

it('🔴 guardar el borrador pisa lo anterior y no mueve nada mas', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaElBorrador();
    $escrita = comoEstaEscrita($factura);
    $cargos = Cargo::query()->where('cuenta_id', $cuenta->id)->orderBy('id')->get()->toArray();

    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);
    guardarElBorrador($borrador, $quien, ['cliente_nombre' => 'MARIA LOPEZ']);
    guardarElBorrador($borrador, $quien, [
        'cliente_nombre' => 'PEDRO MEJIA',
        'renglones'      => renglonesDelBorrador($borrador, '500.00', ['precio' => '450']),
    ]);

    expect(FacturaBorrador::query()->count())->toBe(1)
        ->and($borrador->refresh()->total)->toBe('750.00')
        ->and(FormularioDeCorreccion::llenar($borrador)['cliente_nombre'])->toBe('PEDRO MEJIA')
        ->and(json_encode($borrador->datos))->not->toContain('MARIA LOPEZ')
        ->and(comoEstaEscrita($factura))->toEqual($escrita)
        ->and(Cargo::query()->where('cuenta_id', $cuenta->id)->orderBy('id')->get()->toArray())->toEqual($cargos)
        ->and($cuenta->refresh()->estado)->toBe(EstadoCuenta::Cerrada);
});

it('🔴 el borrador no guarda quien, cuando ni por que', function (): void {
    expect(Schema::getColumnListing('factura_borradores'))
        ->toEqualCanonicalizing(['id', 'sede_id', 'cuenta_id', 'factura_id', 'datos', 'total'])
        ->and(Schema::hasTable('factura_ediciones'))->toBeFalse()
        ->and(Schema::hasColumn('facturas', 'entregada_en'))->toBeFalse();
});

it('guarda aunque falte algo para emitir, y dice que', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador(['15000.0000']);
    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);

    $falta = guardarElBorrador($borrador, $quien, ['cliente_documento' => null, 'cliente_documento_tipo' => null]);

    expect($falta)->toContain('CONSUMIDOR FINAL')
        ->and($borrador->refresh()->total)->toBeNull()
        ->and($borrador->datos['cliente_documento'] ?? null)->toBeNull();
});

it('un numero que no se entiende no se guarda', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador();
    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);

    expect(fn () => guardarElBorrador($borrador, $quien, [
        'renglones' => renglonesDelBorrador($borrador, '500.00', ['precio' => 'quinientos']),
    ]))->toThrow(FacturaException::class, 'No se entiende el precio')
        ->and($borrador->refresh()->datos)->toBeNull();
});

// ── Emitir: anular la vieja y sacar otra ──────────────────────────────

it('🔴 emitir anula la vieja sin tocarla y saca otra con el numero que sigue', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaElBorrador();
    $antes = comoEstaEscrita($factura);

    $nueva = reemitirCon($factura, $quien, fn (FacturaBorrador $borrador): array => [
        'cliente_nombre'         => 'Inversiones Pérez',
        'cliente_documento_tipo' => TipoIdentificador::Rtn->value,
        'cliente_documento'      => '08011990123456',
        'renglones'              => renglonesDelBorrador($borrador, '500.00', ['cantidad' => '2', 'precio' => '200']),
    ]);

    $despues = comoEstaEscrita($factura);
    $deLaAnulacion = array_flip(['estado', 'anulada_en', 'anulada_por', 'motivo_anulacion', 'updated_at', 'updated_by']);

    expect($despues['renglones'])->toEqual($antes['renglones'])
        ->and(array_diff_key($despues['cabecera'], $deLaAnulacion))->toEqual(array_diff_key($antes['cabecera'], $deLaAnulacion))
        ->and($factura->refresh()->estado)->toBe(EstadoFactura::Anulada)
        ->and($factura->anulada_por)->toBe($quien->id)
        ->and($factura->motivo_anulacion)->toBe('SE COBRÓ MAL EN EL MOSTRADOR')
        ->and($nueva->correlativo)->toBe($factura->correlativo + 1)
        ->and($nueva->cliente_nombre)->toBe('INVERSIONES PÉREZ')
        ->and($nueva->cliente_documento)->toBe('08011990123456')
        ->and($nueva->total)->toBe('700.00')
        ->and($cuenta->refresh()->saldoPendienteDelPaciente()->redondeado(2))->toBe('-100.00')
        ->and(FacturaBorrador::query()->count())->toBe(0);

    quedaCuadrada($nueva);
});

it('🔴 quita un renglon y agrega otro, y el impuesto es el del producto', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador();
    $nuevo = unServicioDe('120.0000');
    $nuevo->update(['regimen_isv' => RegimenIsv::Gravado15]);

    /* Lo que diga el navegador sobre el impuesto no cuenta. */
    $nueva = reemitirCon($factura, $quien, fn (FacturaBorrador $borrador): array => [
        'renglones' => array_values(array_filter(
            renglonesDelBorrador($borrador, '500.00', ['regimen_isv' => RegimenIsv::Gravado15->value]),
            static fn (array $fila): bool => $fila['precio'] !== '300.00',
        )),
        'nuevos' => [['item_id' => $nuevo->id, 'cantidad' => '1', 'precio' => null, 'regimen_isv' => 'exento']],
    ]);

    expect($nueva->exento)->toBe('500.00')
        ->and($nueva->gravado_15)->toBe('120.00')
        ->and($nueva->isv_15)->toBe('18.00')
        ->and($nueva->total)->toBe('638.00');

    quedaCuadrada($nueva);
});

it('🔴 la existencia sigue a la factura nueva', function (): void {
    $cuenta = unaCuentaCon(Convenio::factory()->contado()->create());
    $almacen = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['sede_id' => $cuenta->sede_id]);
    $item = unMedicamentoDeStockInfinito(infinito: false);
    recibirParaElStockInfinito($item, $almacen, '20');
    cargarConStockInfinito($cuenta, $item, '3', $almacen);

    ['factura' => $factura, 'quien' => $quien] = emitirParaElBorrador($cuenta);
    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);
    guardarElBorrador($borrador, $quien, ['renglones' => renglonesDelBorrador($borrador, '10.00', ['cantidad' => '2'])]);

    /* Todavía es un borrador: el estante no se enteró. */
    expect(elSaldoDe($item, $almacen))->toBe('17.0000');

    $nueva = app(EmisorDeBorrador::class)->emitir($borrador, $quien, 'Eran dos y no tres')->factura;

    expect(elSaldoDe($item, $almacen))->toBe('18.0000')->and($nueva?->total)->toBe('20.00');
});

it('🔴 si falta cobrar no se emite y la vieja sigue viva; con la forma de pago deja el recibo', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaElBorrador();
    $subir = fn (FacturaBorrador $borrador): array => ['renglones' => renglonesDelBorrador($borrador, '500.00', ['precio' => '600'])];
    $siguiente = RangoCai::query()->findOrFail($factura->rango_cai_id)->siguiente;

    expect(fn () => reemitirCon($factura, $quien, $subir))->toThrow(FacturaException::class, 'L 100.00')
        ->and($factura->refresh()->estado)->toBe(EstadoFactura::Emitida)
        ->and(RangoCai::query()->findOrFail($factura->rango_cai_id)->siguiente)->toBe($siguiente)
        ->and($cuenta->cargos()->count())->toBe(2);
    quedaCuadrada($factura);

    $nueva = reemitirCon($factura, $quien, $subir, FormaDePago::Efectivo);

    expect($nueva->total)->toBe('900.00')
        ->and(Abono::query()->where('cuenta_id', $cuenta->id)->latest('id')->firstOrFail()->total)->toBe('100.00')
        ->and($cuenta->refresh()->saldoPendienteDelPaciente()->redondeado(2))->toBe('0.00');
    quedaCuadrada($nueva);
});

it('🔴 con seguro sigue el RTN del seguro, y cambia cuanto pone', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador(['1000.0000'], unSeguroQueCubre('0.5000'));

    $nueva = reemitirCon($factura, $quien, fn (): array => ['cliente_documento' => '0801199099999', 'cubre_el_seguro' => '700']);

    expect($nueva->a_cargo_del_seguro)->toBe('700.00')
        ->and($nueva->cliente_documento)->toBe('08019001234567')
        ->and($nueva->comentarios)->toContain('REEMBOLSO: L 700.00');
    quedaCuadrada($nueva);
});

it('exonerado pide la constancia y sin renglones no sale', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador();
    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);

    $exonerado = unServicioDe('120.0000');
    $exonerado->update(['regimen_isv' => RegimenIsv::Exonerado]);

    expect(guardarElBorrador($borrador, $quien, [
        'nuevos' => [['item_id' => $exonerado->id, 'cantidad' => '1', 'precio' => null]],
    ]))->toContain('constancia')
        ->and(guardarElBorrador($borrador, $quien, ['renglones' => [], 'nuevos' => []]))->toContain('sin renglones');
});

it('🔴 sin motivo no se anula la anterior', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador();
    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);

    expect(fn () => app(EmisorDeBorrador::class)->emitir($borrador, $quien))->toThrow(FacturaException::class)
        ->and($factura->refresh()->estado)->toBe(EstadoFactura::Emitida);
});

it('🔴 el segundo clic no emite dos veces', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador();
    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);
    app(EmisorDeBorrador::class)->emitir($borrador, $quien, 'Se cobró mal en el mostrador');

    expect(fn () => app(EmisorDeBorrador::class)->emitir($borrador, $quien, 'Se cobró mal en el mostrador'))
        ->toThrow(FacturaException::class, 'ya se emitió')
        ->and(Factura::query()->count())->toBe(2);
});

// ── La cuenta que todavía no se facturó ───────────────────────────────

it('🔴 una cuenta abierta se prepara en borrador y sale con su primer numero', function (): void {
    $cuenta = unaCuentaCon(unSeguroQueCubre('1.0000'));
    conUnServicioDe($cuenta, '500.0000');
    $quien = User::factory()->create(['is_active' => true, 'sede_id' => $cuenta->sede_id]);
    $this->actingAs($quien);
    RangoCai::factory()->create(['sede_id' => $cuenta->sede_id]);

    $servicio = app(EmisorDeBorrador::class);
    $borrador = $servicio->deLaCuenta($cuenta->refresh());
    guardarElBorrador($borrador, $quien, ['renglones' => renglonesDelBorrador($borrador, '500.00', ['precio' => '400'])]);

    expect(Factura::query()->count())->toBe(0)
        ->and($servicio->deLaCuenta($cuenta)->id)->toBe($borrador->id);

    $factura = $servicio->emitir($borrador, $quien)->factura;

    expect($factura?->total)->toBe('400.00')->and($factura?->a_cargo_del_seguro)->toBe('400.00');
});

it('🔴 lo que se cargo despues de guardar no se factura a ciegas ni se pierde', function (): void {
    $cuenta = unaCuentaCon(unSeguroQueCubre('1.0000'));
    conUnServicioDe($cuenta, '500.0000');
    conUnServicioDe($cuenta, '300.0000');
    $quien = User::factory()->create(['is_active' => true, 'sede_id' => $cuenta->sede_id]);
    $this->actingAs($quien);
    RangoCai::factory()->create(['sede_id' => $cuenta->sede_id]);

    $servicio = app(EmisorDeBorrador::class);
    $borrador = $servicio->deLaCuenta($cuenta->refresh());

    /* Quita el de 300 y cambia el de 500. */
    guardarElBorrador($borrador, $quien, ['renglones' => array_values(array_filter(
        renglonesDelBorrador($borrador, '500.00', ['precio' => '450']),
        static fn (array $fila): bool => $fila['precio'] !== '300.00',
    ))]);

    conUnServicioDe($cuenta, '80.0000');

    expect(fn () => $servicio->emitir($borrador->refresh(), $quien))->toThrow(FacturaException::class, 'cambió después');

    /* Al reabrirlo: lo cambiado y lo quitado siguen, y aparece lo nuevo. */
    expect(array_column(FormularioDeCorreccion::llenar($borrador)['renglones'], 'precio'))->toEqualCanonicalizing(['450', '80.00']);

    guardarElBorrador($borrador, $quien);
    expect($servicio->emitir($borrador, $quien)->factura?->total)->toBe('530.00');
});

it('🔴 no acepta un cargo de otra cuenta', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador();

    auth()->forgetUser();
    $otra = unaCuentaCon(unSeguroQueCubre('0.5000'));
    conUnServicioDe($otra, '999.0000');
    $this->actingAs($quien);
    $ajeno = DB::table('cargos')->where('cuenta_id', $otra->id)->value('id');

    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);

    expect(guardarElBorrador($borrador, $quien, [
        'renglones' => renglonesDelBorrador($borrador, '500.00', ['cargo_id' => $ajeno]),
    ]))->toContain('no es de esta cuenta');
});

// ── La base se defiende sola ──────────────────────────────────────────

it('🔴 la base no deja cambiar una factura emitida ni sus renglones', function (string $sql): void {
    ['factura' => $factura] = unaFacturaParaElBorrador();

    expect(fn () => DB::transaction(fn () => DB::statement(str_replace(':id', (string) $factura->id, $sql))))
        ->toThrow(QueryException::class, 'no se editan');
})->with([
    'el cliente'        => "UPDATE facturas SET cliente_nombre = 'OTRO CLIENTE' WHERE id = :id",
    'el número'         => "UPDATE facturas SET numero = '000-001-01-00009999' WHERE id = :id",
    'el CAI'            => "UPDATE facturas SET cai = 'OTRO-CAI' WHERE id = :id",
    'la fecha'          => "UPDATE facturas SET emitida_en = '2020-01-01 10:00:00' WHERE id = :id",
    'el total'          => 'UPDATE facturas SET total = total + 1, exento = exento + 1, bruto = bruto + 1 WHERE id = :id',
    'un renglón'        => "UPDATE factura_lineas SET descripcion = 'OTRA COSA' WHERE factura_id = :id",
    'borrar un renglón' => 'DELETE FROM factura_lineas WHERE factura_id = :id',
    'agregar uno más'   => "INSERT INTO factura_lineas (factura_id, descripcion, cantidad, precio_unitario, bruto, regimen_isv, exento, total)
                            VALUES (:id, 'DE MAS', 1, 10, 10, 'exento', 10, 10)",
]);

it('🔴 declarada o anulada no da borrador', function (): void {
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador();

    config(['sihla.facturacion.borradores_hasta' => '2027-12-31']);
    $this->travelTo('2027-01-10 08:00:00');
    expect(fn () => app(EmisorDeBorrador::class)->deLaFactura($factura))->toThrow(FacturaException::class, 'declar');

    $this->travelTo('2026-12-22 08:00:00');
    app(EmisorDeFactura::class)->anular($factura, 'Salió mal impresa', $quien->id);
    expect(fn () => app(EmisorDeBorrador::class)->deLaFactura($factura->refresh()))->toThrow(FacturaException::class, 'anulada');
});

// ── El plazo ──────────────────────────────────────────────────────────

it('🔴 vale hasta el ultimo segundo del 31 de diciembre, hora de Honduras', function (string $cuando, bool $abierto): void {
    $this->travelTo($cuando);

    expect(PlazoDeBorradores::abierto())->toBe($abierto);
})->with([
    ['2026-12-31T23:59:59-06:00', true],
    ['2027-01-01T00:00:00-06:00', false],
    'ya es 1 de enero en UTC, pero no acá' => ['2027-01-01T03:00:00+00:00', true],
]);

it('🔴 vencido el plazo el servidor rechaza todo, y lo emitido queda igual', function (): void {
    ['factura' => $factura, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaElBorrador();
    $servicio = app(EmisorDeBorrador::class);
    $borrador = $servicio->deLaFactura($factura);
    $datos = FormularioDeCorreccion::llenar($borrador);
    $escrita = comoEstaEscrita($factura);

    $this->travelTo('2027-01-01 00:00:00');

    foreach ([
        fn () => $servicio->deLaFactura($factura),
        fn () => $servicio->deLaCuenta($cuenta),
        fn () => $servicio->guardar($borrador, $datos, $quien),
        fn () => $servicio->simular($borrador, $quien),
        fn () => $servicio->emitir($borrador, $quien, 'Se cobró mal en el mostrador'),
        fn () => $servicio->descartar($borrador),
    ] as $operacion) {
        expect($operacion)->toThrow(FacturaException::class, '31/12/2026');
    }

    expect(comoEstaEscrita($factura))->toEqual($escrita);

    /* Lo de siempre sigue: anular y facturar otra vez desde la cuenta. */
    app(EmisorDeFactura::class)->anular($factura, 'Salió con el nombre mal', $quien->id);
    $otra = app(EmisorDeFactura::class)->emitir($cuenta->refresh(), new ClienteDeFactura('JUAN PEREZ'), $quien->id);
    expect($otra->total)->toBe('800.00');
});

// ── Quién puede, y las pantallas ──────────────────────────────────────

function conLosRolesParaElBorrador(): void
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
 * @return Testable<ModalDeBorrador>
 */
function abrirElBorradorDe(array $emitida): Testable
{
    $emitida['quien']->assignRole('direccion');
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return Livewire::test(ModalDeBorrador::class, [
        'borrador' => app(EmisorDeBorrador::class)->deLaFactura($emitida['factura'])->id,
    ]);
}

/**
 * En qué fila quedó el renglón de ese precio.
 *
 * @param Testable<ModalDeBorrador> $modal
 */
function filaDelPrecio(Testable $modal, string $precio): int
{
    return (int) collect((array) $modal->get('datos.renglones'))
        ->search(static fn (mixed $fila): bool => is_array($fila) && $fila['precio'] === $precio);
}

it('🔴 es de direccion; caja y auditoria no', function (string $rol, bool $puede): void {
    conLosRolesParaElBorrador();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador();
    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);
    $quien->assignRole($rol);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    expect(Gate::forUser($quien)->allows('hacerBorrador', $factura))->toBe($puede);

    $lista = $this->actingAs($quien)->get(ListFacturaBorradores::getUrl());
    $modal = Livewire::test(ModalDeBorrador::class, ['borrador' => $borrador->id]);

    $puede ? $lista->assertOk() : $lista->assertForbidden();
    $puede ? $modal->assertOk() : $modal->assertForbidden();
})->with([['direccion', true], ['caja', false], ['auditoria', false]]);

it('🔴 si le quitan el permiso con el modal abierto, el servidor ya no le hace caso', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();
    $modal = abrirElBorradorDe($emitida);

    $emitida['quien']->syncRoles(['caja']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->actingAs($emitida['quien']->fresh());

    $modal->call('guardar')->assertForbidden();
});

it('🔴 el lapiz de Facturas abre el modal, y guardar no emite', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();
    ['factura' => $factura, 'cuenta' => $cuenta] = $emitida;
    $modal = abrirElBorradorDe($emitida);

    Livewire::test(ListFacturas::class)
        ->assertActionVisible('borradores')
        ->mountTableAction('corregir', $factura)
        ->assertMountedActionModalSee([$cuenta->numero, $factura->numero])
        ->assertSeeLivewire(ModalDeBorrador::class);

    $borrador = FacturaBorrador::query()->firstOrFail();

    $modal->assertSet('datos.cliente_nombre', 'JUAN PEREZ')->assertSee('Factura en borrador');
    $fila = filaDelPrecio($modal, '500.00');

    $modal->set("datos.renglones.{$fila}.precio", '600')
        ->assertSet('sucio', true)
        ->assertSet('calculo.total', '900.00')
        ->assertSee('Al paciente le falta pagar');

    /* Todavía no se guardó nada. */
    expect($borrador->refresh()->datos)->toBeNull();

    $modal->call('guardar')->assertNotified('Borrador guardado')->assertDispatched('borrador-cerrado');

    expect($borrador->refresh()->total)->toBe('900.00')->and($factura->refresh()->total)->toBe('800.00');

    /* La lista dice las dos cosas: lo que vale la factura y lo que quedó guardado. */
    Livewire::test(ListFacturas::class)->assertSeeInOrder(['L 800.00', 'Borrador: L 900.00']);
});

it('🔴 emitir desde el modal cobra lo que dice el boton y anula la anterior', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();
    $factura = $emitida['factura'];
    $modal = abrirElBorradorDe($emitida);
    $fila = filaDelPrecio($modal, '500.00');

    $modal->set("datos.renglones.{$fila}.precio", '600')
        ->call('prepararLaEmision')
        ->assertSet('emitiendo', true)
        ->assertSee('Cobrar L. 100.00 y emitir')
        ->assertSee($factura->numero);

    /* Sin decir con qué paga no sale nada. */
    $modal->call('emitir')->assertNotified('No se emitió la factura');
    expect($factura->refresh()->estado)->toBe(EstadoFactura::Emitida);

    $modal->set('cierre.cobrar_con', FormaDePago::Efectivo->value)->call('emitir')->assertRedirect();

    $nueva = Factura::query()->latest('id')->firstOrFail();

    expect($nueva->total)->toBe('900.00')
        ->and($factura->refresh()->motivo_anulacion)->toBe('SE CORRIGE CON UNA FACTURA NUEVA');
    quedaCuadrada($nueva);
});

it('🔴 emitir sin pasar por la confirmacion no hace nada', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();

    abrirElBorradorDe($emitida)->call('emitir')->assertNoRedirect();

    expect(Factura::query()->count())->toBe(1);
});

it('🔴 el buscador agrega, suma lo repetido, y − + y ✕ mueven el total de una vez', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();
    $nuevo = unServicioDe('120.0000');
    $modal = abrirElBorradorDe($emitida);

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

it('🔴 los descuentos son los tres de la cuenta: se ponen, se cambian y se quitan desde el modal', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();
    $modal = abrirElBorradorDe($emitida);
    $fila = filaDelPrecio($modal, '500.00');

    /* Sin decir por qué todavía no rebaja, y no deja emitir. */
    $modal->assertSee('Poner un descuento')
        ->set('datos.descuentos.servicios.valor', '10')
        ->assertSet('calculo.total', '800.00')
        ->assertSee('Falta decir por qué')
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
        ->call('prepararLaEmision')
        ->call('emitir')
        ->assertRedirect();

    $nueva = Factura::query()->latest('id')->firstOrFail();
    $cuenta = $emitida['cuenta']->refresh();

    expect($nueva->total)->toBe('719.99')
        ->and($nueva->descuento_comercial)->toBe('80.01')
        ->and($cuenta->descuento_servicios_monto)->toBe('80.01')
        ->and($cuenta->motivo_descuento_servicios)->toBe('LO AUTORIZÓ LA DOCTORA');
    quedaCuadrada($nueva);

    /* Y al corregir ESA factura, el borrador trae puesto el que tenía. */
    $otro = abrirElBorradorDe(['factura' => $nueva, 'quien' => $emitida['quien']]);
    $otro->assertSet('datos.descuentos.servicios.valor', '80.01')
        ->assertSet('datos.descuentos.servicios.modo', 'monto')
        ->assertSet('calculo.total', '719.99')
        ->set('datos.descuentos.servicios.valor', '')
        ->assertSet('calculo.total', '800.00')
        ->assertSet('calculo.aplicados.servicios', null);

    expect($nueva->refresh()->total)->toBe('719.99');
});

it('🔴 el descuento de farmacia rebaja solo lo de farmacia, con el tope de la cuenta', function (): void {
    conLosRolesParaElBorrador();
    $cuenta = unaCuentaCon(Convenio::factory()->contado()->create());
    $almacen = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['sede_id' => $cuenta->sede_id]);
    $item = unMedicamentoDeStockInfinito(infinito: false);
    recibirParaElStockInfinito($item, $almacen, '20');
    cargarConStockInfinito($cuenta, $item, '3', $almacen);
    conUnServicioDe($cuenta, '500.0000');
    $emitida = emitirParaElBorrador($cuenta);
    $cuando = Cargo::query()->where('cuenta_id', $cuenta->id)->where('item_id', $item->id)->firstOrFail()->ocurrido_en;
    $modal = abrirElBorradorDe($emitida);

    $modal->set('datos.descuentos.farmacia.motivo', 'cliente frecuente')
        ->set('datos.descuentos.farmacia.valor', '10')
        ->assertSet('calculo.total', '527.00')
        ->set('datos.descuentos.farmacia.valor', '95')
        ->assertSet('calculo.total', null);
    expect($modal->get('calculo.aviso'))->toBeString();

    $modal->set('datos.descuentos.farmacia.valor', '10')->call('prepararLaEmision')->call('emitir')->assertRedirect();

    $nuevo = Cargo::query()->where('cuenta_id', $cuenta->id)->where('item_id', $item->id)->latest('id')->firstOrFail();

    expect(elSaldoDe($item, $almacen))->toBe('17.0000')
        ->and($nuevo->descuento_comercial)->toBe('3.00')
        ->and($nuevo->ocurrido_en->equalTo($cuando))->toBeTrue();
    quedaCuadrada(Factura::query()->latest('id')->firstOrFail());
});

it('🔴 rebajar honorarios es solo de quien puede en la cuenta', function (): void {
    $cuenta = cuentaConHonorarioDe(Medico::factory()->create(), '1000.0000');
    Item::query()->update(['tipo' => TipoItem::Honorario]);
    ['factura' => $factura, 'quien' => $quien] = emitirParaElBorrador($cuenta);
    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);
    $descuentos = ['honorarios' => ['modo' => 'porcentaje', 'valor' => '10', 'motivo' => 'LO PIDIÓ EL MÉDICO']];

    expect(guardarElBorrador($borrador, $quien, ['descuentos' => $descuentos]))->toContain('solo lo hace dirección');

    Permission::findOrCreate('DescontarHonorarios:Cuenta', 'web');
    $quien->givePermissionTo('DescontarHonorarios:Cuenta');

    expect(guardarElBorrador($borrador, $quien->refresh(), ['descuentos' => $descuentos]))->toBeNull()
        ->and($borrador->refresh()->total)->toBe('900.00');
});

it('🔴 la fecha original se conserva siempre, y la de emision es la del dia en que sale', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();
    ['factura' => $primera, 'quien' => $quien] = $emitida;

    $this->travelTo('2026-12-23 09:15:00');
    abrirElBorradorDe($emitida)->assertSee('Fecha original')->assertSee('21/12/2026 · 10:00');
    $segunda = reemitirCon($primera, $quien, fn (): array => ['cliente_nombre' => 'MARIA LOPEZ']);

    $this->travelTo('2026-12-28 16:40:00');
    $tercera = reemitirCon($segunda, $quien, fn (): array => ['cliente_nombre' => 'PEDRO MEJIA']);

    expect($primera->refresh()->fecha_original)->toBeNull()
        ->and($tercera->emitida_en->format('d/m/Y'))->toBe('28/12/2026')
        ->and($tercera->fecha_original?->equalTo($primera->emitida_en))->toBeTrue()
        ->and($tercera->reemplaza_a)->toBe($segunda->numero);

    $this->actingAs($quien)->get(route('facturas.imprimir', $tercera))
        ->assertOk()
        ->assertSeeInOrder(['Emisión', '28/12/2026', 'Fecha original', '21/12/2026', 'Reemplaza a', $segunda->numero]);
    $this->get(route('facturas.imprimir', $primera))->assertOk()->assertDontSee('Fecha original');

    Livewire::test(ListFacturas::class)
        ->assertCanSeeTableRecords([$tercera])
        ->assertSeeHtml('21/12/2026 · 10:00<br>Emitida 28/12/2026 · 16:40');

    /* Y en la historia del paciente sigue saliendo el día que se fue. */
    $atenciones = app(AtencionesDelPaciente::class)->de(Persona::query()->findOrFail($tercera->persona_id));
    expect($atenciones)->toHaveCount(1)->and($atenciones[0]->egreso->format('d/m/Y'))->toBe('21/12/2026');
});

it('🔴 una factura vieja que reemplazo a otra se imprime como salio', function (): void {
    conLosRolesParaElBorrador();
    ['factura' => $primera, 'cuenta' => $cuenta, 'quien' => $quien] = unaFacturaParaElBorrador();
    $quien->assignRole('direccion');
    app(EmisorDeFactura::class)->anular($primera, 'Salió con el nombre mal', $quien->id);

    $this->travelTo('2026-12-23 09:15:00');
    $segunda = app(EmisorDeFactura::class)->emitir($cuenta->refresh(), new ClienteDeFactura('JUAN PEREZ'), $quien->id);
    $this->get(route('facturas.imprimir', $segunda))->assertOk()->assertDontSee('Fecha original');

    /* Y al corregirla, la original es la de ESA, no la de una anulada antes. */
    $this->travelTo('2026-12-28 16:40:00');
    $tercera = reemitirCon($segunda, $quien, fn (): array => ['cliente_nombre' => 'PEDRO MEJIA']);
    expect($tercera->fecha_original?->format('d/m/Y H:i'))->toBe('23/12/2026 09:15')
        ->and(fn () => DB::transaction(fn () => DB::table('facturas')->where('id', $tercera->id)->update(['fecha_original' => '2026-01-01 10:00:00'])))
        ->toThrow(QueryException::class, 'no se editan');
});

it('la fecha se ve y no se edita, y el impuesto no se muestra si todo es exento', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();
    $gravado = unServicioDe('100.0000');
    $gravado->update(['regimen_isv' => RegimenIsv::Gravado15]);

    abrirElBorradorDe($emitida)
        ->assertSee('Fecha original')
        ->assertSee('Emisión 21/12/2026')
        ->assertDontSee('Exento')
        ->assertDontSee('ISV')
        ->call('agregar', $gravado->id)
        ->assertSet('calculo.isv', '15.00')
        ->assertSee('Gravado');
});

it('🔴 un medicamento sin existencia entra al borrador pero no suma, y dice por que', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();
    $almacen = Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['sede_id' => $emitida['factura']->sede_id]);
    $item = unMedicamentoDeStockInfinito(infinito: false);
    $modal = abrirElBorradorDe($emitida);

    /* Sin existencia: entra al borrador, no suma y dice por qué. */
    $modal->call('agregar', $item->id)
        ->assertSet('calculo.total', '800.00')
        ->assertSee('no hay existencia en ningún estante')
        ->call('prepararLaEmision')
        ->assertSet('emitiendo', false)
        ->assertNotified('No se guardó');

    recibirParaElStockInfinito($item, $almacen, '20');

    $modal->set('datos.nuevos.0.almacen_id', (string) $almacen->id)->assertSet('calculo.total', '810.00');
    expect(elSaldoDe($item, $almacen))->toBe('20.0000');
});

it('🔴 lo que se ve en el modal es lo que sale en la factura', function (): void {
    conLosRolesParaElBorrador();
    $emitida = unaFacturaParaElBorrador();
    $modal = abrirElBorradorDe($emitida);
    $fila = filaDelPrecio($modal, '500.00');

    $gravado = unServicioDe('99.9900');
    $gravado->update(['regimen_isv' => RegimenIsv::Gravado15]);

    $modal->set("datos.renglones.{$fila}.precio", '512.35')
        ->call('agregar', $gravado->id)
        ->set('datos.descuentos.servicios.motivo', 'convenio con la empresa')
        ->set('datos.descuentos.servicios.valor', '7.5')
        ->call('prepararLaEmision');
    $visto = (array) $modal->get('calculo');
    $modal->set('cierre.cobrar_con', FormaDePago::Efectivo->value)->call('emitir')->assertRedirect();

    $nueva = Factura::query()->latest('id')->firstOrFail();

    expect($nueva->total)->toBe($visto['total'])
        ->and($nueva->isv)->toBe($visto['isv'])
        ->and($nueva->gravado)->toBe($visto['gravado'])
        ->and($nueva->exento)->toBe($visto['exento'])
        ->and($nueva->bruto)->toBe($visto['bruto']);
});

it('desde la cuenta abierta se llega al borrador, y se puede descartar', function (): void {
    conLosRolesParaElBorrador();
    $cuenta = unaCuentaCon(Convenio::factory()->contado()->create());
    conUnServicioDe($cuenta, '500.0000');
    $quien = User::factory()->create(['is_active' => true, 'sede_id' => $cuenta->sede_id]);
    $quien->assignRole('direccion');
    $this->actingAs($quien);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(CuentasAbiertas::class)
        ->assertSee('Borrador de factura')
        ->mountAction('borradorDeFactura', arguments: ['cuenta' => $cuenta->id])
        ->assertSeeLivewire(ModalDeBorrador::class);

    $borrador = FacturaBorrador::query()->firstOrFail();

    /* Abrirlo para mirar no lo deja en la lista. */
    Livewire::test(ListFacturaBorradores::class)->assertCanNotSeeTableRecords([$borrador]);
    $modal = Livewire::test(ModalDeBorrador::class, ['borrador' => $borrador->id])
        ->assertSet('datos.cliente_nombre', 'CONSUMIDOR FINAL')
        ->call('guardar');

    $lista = Livewire::test(ListFacturaBorradores::class)
        ->assertCanSeeTableRecords([$borrador])
        ->mountTableAction('abrir', $borrador)
        ->assertSeeLivewire(ModalDeBorrador::class);

    $modal->call('descartar')->assertDispatched('borrador-cerrado')->assertSee('ya se emitió o se descartó');

    /* La página de atrás se repinta con el borrador ya borrado: no nace otro. */
    $lista->call('$refresh')->assertOk();

    expect(FacturaBorrador::query()->count())->toBe(0)
        ->and($cuenta->refresh()->estado)->toBe(EstadoCuenta::Abierta);
});

it('🔴 vencido el plazo no hay botones y el modal no abre ni guarda, ni para el super admin', function (string $rol): void {
    conLosRolesParaElBorrador();
    ['factura' => $factura, 'quien' => $quien] = unaFacturaParaElBorrador();
    $quien->assignRole($rol);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $borrador = app(EmisorDeBorrador::class)->deLaFactura($factura);
    $abierto = Livewire::test(ModalDeBorrador::class, ['borrador' => $borrador->id])->call('prepararLaEmision');
    $guardado = $borrador->refresh()->datos;

    $this->travelTo('2027-01-01 00:00:01');

    Livewire::test(ListFacturas::class)
        ->assertActionHidden('borradores')
        ->assertTableActionHidden('corregir', $factura)
        ->assertTableActionVisible('anular', $factura);
    Livewire::test(CuentasAbiertas::class)->assertDontSee('Borrador de factura');
    Livewire::test(ModalDeBorrador::class, ['borrador' => $borrador->id])->assertForbidden();
    $this->get(ListFacturaBorradores::getUrl())->assertForbidden();

    /* La pestaña que quedó abierta desde antes de medianoche. */
    $abierto->call('emitir');
    $abierto->set('datos.cliente_nombre', 'OTRO')->call('guardar')->assertNotified('No se guardó');

    expect($borrador->refresh()->datos)->toEqual($guardado)
        ->and(Factura::query()->count())->toBe(1)
        ->and($factura->refresh()->estado)->toBe(EstadoFactura::Emitida);
})->with(['direccion', 'super_admin']);
