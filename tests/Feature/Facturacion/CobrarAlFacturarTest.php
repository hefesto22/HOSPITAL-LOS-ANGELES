<?php

declare(strict_types=1);

use App\Domain\Enums\FormaDePago;
use App\Domain\Exceptions\CajaException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\MedioDePago;
use App\Filament\Pages\CuentasAbiertas;
use App\Models\Abono;
use App\Models\AbonoMedio;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\RangoCai;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Services\BuscadorDeReferencia;
use App\Services\ReceptorDeAbono;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
 * ─────────────────────────────────────────────────────────────────────
 * COBRAR AL FACTURAR Y LA REFERENCIA DE LA TRANSFERENCIA (1-ene-2027)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «cuando pague con transferencia que sea obligatorio que
 * coloque el número de referencia», «en el caso de que pague con ambos,
 * efectivo y tarjeta», y «antes de facturar que le diga: no facture hasta
 * recibir el pago». Lo que este archivo cuida:
 *
 *   · sin referencia no hay transferencia, ni en la pantalla ni en la base;
 *   · el modal emite con varias formas a la vez, y cuadra al centavo;
 *   · si algo del cobro falta, no queda nada a medias: ni recibo, ni
 *     factura, ni la autorización del seguro;
 *   · una referencia repetida se avisa, y no traba.
 */

/**
 * Una cuenta de L 1,000 con su turno abierto y su rango del SAR, y la
 * cajera mirando la pantalla.
 *
 * @return array{cuenta: Cuenta, cajera: User}
 */
function unaCuentaPorCobrar(?Convenio $convenio = null): array
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->seed(RoleSeeder::class);

    foreach (['Abono', 'Cargo', 'Cuenta', 'Encuentro', 'Factura', 'TurnoDeCaja'] as $sujeto) {
        foreach (MatrizDePermisosSeeder::ACCIONES as $accion) {
            Permission::findOrCreate("{$accion}:{$sujeto}", 'web');
        }
    }

    test()->seed(MatrizDePermisosSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $cuenta = unaCuentaCon($convenio
        ?? Convenio::query()->where('codigo', Convenio::CODIGO_CONTADO)->first()
        ?? Convenio::factory()->contado()->create());
    conUnServicioDe($cuenta, '1000.0000');

    $cajera = User::factory()->create(['is_active' => true, 'sede_id' => $cuenta->sede_id]);
    $cajera->assignRole('caja');

    TurnoDeCaja::factory()->deLaCajera($cajera)->create(['sede_id' => $cuenta->sede_id]);
    RangoCai::factory()->create(['sede_id' => $cuenta->sede_id]);

    test()->actingAs($cajera);

    return ['cuenta' => $cuenta->refresh(), 'cajera' => $cajera];
}

/**
 * @return Testable<CuentasAbiertas>
 */
function elModalDeFacturar(Cuenta $cuenta): Testable
{
    return Livewire::test(CuentasAbiertas::class)
        ->call('prepararFactura', $cuenta->id)
        ->assertSet('mountedActions.0.name', 'facturar');
}

/**
 * Lo que manda el navegador por cada forma de pago.
 *
 * @return array{forma: string, monto: string, banco: string|null, referencia: string|null}
 */
function unaParteDelPago(FormaDePago $forma, string $monto, ?string $banco = null, ?string $referencia = null): array
{
    return ['forma' => $forma->value, 'monto' => $monto, 'banco' => $banco, 'referencia' => $referencia];
}

function unaTransferencia(string $monto, string $referencia, string $banco = 'Ficohsa'): MedioDePago
{
    return new MedioDePago(FormaDePago::Transferencia, Decimal::de($monto), $banco, $referencia);
}

it('🔴 la transferencia exige su referencia; el efectivo y la tarjeta no la llevan', function (): void {
    expect(fn () => new MedioDePago(FormaDePago::Transferencia, Decimal::de('10'), 'Ficohsa'))
        ->toThrow(CajaException::class, 'Falta el número de referencia')
        ->and(fn () => new MedioDePago(FormaDePago::Transferencia, Decimal::de('10'), 'Ficohsa', '   '))
        ->toThrow(CajaException::class, 'Falta el número de referencia')
        ->and(fn () => new MedioDePago(FormaDePago::Tarjeta, Decimal::de('10'), null, '123'))
        ->toThrow(CajaException::class, 'solo de las transferencias')
        ->and(fn () => unaTransferencia('10', str_repeat('9', 41)))
        ->toThrow(CajaException::class, 'no puede pasar de 40');
});

it('la referencia se guarda en mayúsculas y sin espacios', function (): void {
    expect(unaTransferencia('10', ' ft 1048 8293 17 ')->paraGuardar()['referencia'])->toBe('FT1048829317');
})->note('Copiada del comprobante con espacios tiene que encontrarse igual en el estado de cuenta.');

it('🔴 la base rechaza una transferencia sin referencia y una referencia en efectivo', function (): void {
    ['cuenta' => $cuenta] = unaCuentaPorCobrar();
    $abono = Abono::factory()->create(['cuenta_id' => $cuenta->id, 'sede_id' => $cuenta->sede_id]);

    $poner = fn (string $forma, ?string $banco, ?string $referencia): bool => DB::transaction(
        fn (): bool => DB::table('abono_medios')->insert([
            'abono_id'   => $abono->id,
            'forma'      => $forma,
            'monto'      => '1.00',
            'banco'      => $banco,
            'referencia' => $referencia,
            'created_at' => now(),
            'updated_at' => now(),
        ])
    );

    expect(fn () => $poner('transferencia', 'Ficohsa', null))->toThrow(QueryException::class, 'transferencia_con_referencia')
        ->and(fn () => $poner('transferencia', 'Ficohsa', '  '))->toThrow(QueryException::class, 'transferencia_con_referencia')
        ->and(fn () => $poner('efectivo', null, '123'))->toThrow(QueryException::class, 'referencia_solo_en_transferencia')
        ->and($poner('transferencia', 'Ficohsa', '123'))->toBeTrue();
});

it('🔴 una referencia repetida en el mismo banco se avisa, y no traba', function (): void {
    ['cuenta' => $cuenta, 'cajera' => $cajera] = unaCuentaPorCobrar();
    $receptor = app(ReceptorDeAbono::class);
    $buscador = app(BuscadorDeReferencia::class);

    $primero = $receptor->recibir($cuenta, [unaTransferencia('100.00', '1048829317')], $cajera);

    expect($buscador->aviso('Ficohsa', '1048 8293 17'))->toContain($primero->numero)
        ->and($buscador->aviso('Banco de Occidente', '1048829317'))->toBeNull('en otro banco es otra transferencia')
        ->and($buscador->aviso('Ficohsa', '1048829317', sinContarElAbono: $primero->id))->toBeNull('el que se corrige no cuenta')
        ->and($buscador->aviso('Ficohsa', ''))->toBeNull();

    /* Con una sola transferencia se pueden pagar dos cuentas. */
    $segundo = $receptor->recibir($cuenta->refresh(), [unaTransferencia('50.00', '1048829317')], $cajera);
    expect($segundo->exists)->toBeTrue();

    foreach ([$primero, $segundo] as $recibo) {
        $receptor->anular($recibo, 'se digito dos veces por error', $cajera->id);
    }

    expect($buscador->aviso('Ficohsa', '1048829317'))->toBeNull('lo anulado no cuenta');
});

it('🔴 el modal cobra en varias formas a la vez y emite', function (): void {
    ['cuenta' => $cuenta] = unaCuentaPorCobrar();

    elModalDeFacturar($cuenta)
        ->assertMountedActionModalSee(['El paciente paga hoy', 'L 1,000.00', 'Cobrar L 1,000.00 y emitir', 'No facturés hasta recibir el pago'])
        ->set('mountedActions.0.data.medios', [
            unaParteDelPago(FormaDePago::Efectivo, '300.00'),
            unaParteDelPago(FormaDePago::Tarjeta, '200.00'),
            unaParteDelPago(FormaDePago::Transferencia, '500.00', 'Banco Atlántida', '7712 0458'),
        ])
        ->set('mountedActions.0.data.nota', 'entrega el sábado')
        ->call('callMountedAction')
        ->assertHasNoErrors()
        ->assertSet('mountedActions.0.name', 'verFactura');

    $factura = Factura::query()->where('cuenta_id', $cuenta->id)->sole();
    $recibo = Abono::query()->where('cuenta_id', $cuenta->id)->with('medios')->sole();

    expect($factura->total)->toBe('1000.00')
        ->and($factura->comentarios)->toBe('ENTREGA EL SÁBADO')
        ->and($recibo->total)->toBe('1000.00')
        ->and($recibo->medios->map(fn (AbonoMedio $medio): string => $medio->descripcion().' '.$medio->monto)->sort()->values()->all())->toBe([
            'Efectivo 300.00',
            'Tarjeta 200.00',
            'Transferencia o depósito · Banco Atlántida · Ref. 77120458 500.00',
        ]);
});

it('🔴 si al cobro le falta algo, no queda nada a medias', function (array $medios, string $aviso): void {
    ['cuenta' => $cuenta] = unaCuentaPorCobrar(unSeguroQueCubre('0.5000'));

    elModalDeFacturar($cuenta)
        ->set('mountedActions.0.data.cobertura_autorizada', '80')
        ->assertMountedActionModalSee('Cobrar L 200.00 y emitir')
        ->set('mountedActions.0.data.medios', $medios)
        ->call('callMountedAction')
        ->assertNotified($aviso)
        ->assertSet('mountedActions.0.name', 'facturar');

    expect(Factura::query()->where('cuenta_id', $cuenta->id)->exists())->toBeFalse()
        ->and(Abono::query()->where('cuenta_id', $cuenta->id)->exists())->toBeFalse()
        ->and($cuenta->refresh()->tieneAutorizacionPropia())->toBeFalse();
})->with([
    'sin referencia'     => [[['forma' => 'transferencia', 'monto' => '200.00', 'banco' => 'Ficohsa', 'referencia' => null]], 'Revisá el cobro'],
    'sin banco'          => [[['forma' => 'transferencia', 'monto' => '200.00', 'banco' => null, 'referencia' => '123']], 'Revisá el cobro'],
    'cobrando de menos'  => [[['forma' => 'efectivo', 'monto' => '150.00', 'banco' => null, 'referencia' => null]], 'Revisá el cobro: faltan L 50.00'],
    'con una parte en 0' => [[['forma' => 'efectivo', 'monto' => '200.00', 'banco' => null, 'referencia' => null], ['forma' => 'tarjeta', 'monto' => '0.00', 'banco' => null, 'referencia' => null]], 'Revisá el cobro'],
]);

it('con seguro cobra solo el copago y la factura dice el reparto', function (): void {
    $convenio = unSeguroQueCubre('0.5000');
    ['cuenta' => $cuenta] = unaCuentaPorCobrar($convenio);

    elModalDeFacturar($cuenta)
        ->assertMountedActionModalSee([$convenio->nombre.' cubre', 'Cobrar L 500.00 y emitir'])
        ->set('mountedActions.0.data.forma_autorizacion', 'monto')
        ->set('mountedActions.0.data.monto_autorizado', '900')
        ->assertMountedActionModalSee(['COPAGO: L 100.00 · REEMBOLSO: L 900.00', 'L 900.00 queda a crédito', 'Cobrar L 100.00 y emitir'])
        ->set('mountedActions.0.data.medios', [unaParteDelPago(FormaDePago::Tarjeta, '100.00')])
        ->call('callMountedAction')
        ->assertHasNoErrors()
        ->assertSet('mountedActions.0.name', 'verFactura');

    $factura = Factura::query()->where('cuenta_id', $cuenta->id)->sole();

    expect($factura->cliente_nombre)->toBe(mb_strtoupper($convenio->nombre))
        ->and($factura->a_cargo_del_seguro)->toBe('900.00')
        ->and($factura->comentarios)->toContain('COPAGO: L 100.00 · REEMBOLSO: L 900.00');
});

it('sin decir cuánto cubre el seguro no se emite, y lo dice el propio modal', function (): void {
    ['cuenta' => $cuenta] = unaCuentaPorCobrar(unSeguroQueCubre('0.5000'));

    elModalDeFacturar($cuenta)
        ->set('mountedActions.0.data.cobertura_autorizada', '')
        ->call('callMountedAction')
        ->assertMountedActionModalSee('Escribí cuánto cubre el seguro. Si lo negó, 0.')
        ->set('mountedActions.0.data.cobertura_autorizada', '180')
        ->call('callMountedAction')
        ->assertMountedActionModalSee('El seguro no puede cubrir más del 100 %.');

    expect(Factura::query()->where('cuenta_id', $cuenta->id)->exists())->toBeFalse();
});

it('a nombre de alguien: la factura sale con lo que se escribió', function (): void {
    ['cuenta' => $cuenta] = unaCuentaPorCobrar();

    elModalDeFacturar($cuenta)
        ->assertMountedActionModalSee(['¿A nombre de quién sale la factura?', 'Consumidor final', 'El paciente', 'Otra persona', 'CONSUMIDOR FINAL'])
        ->assertMountedActionModalDontSee('¿Qué número trae el carné?')
        ->set('mountedActions.0.data.otro_cliente', true)
        ->set('mountedActions.0.data.cliente_nombre', 'ferretería el clavo')
        ->set('mountedActions.0.data.cliente_documento_tipo', 'rtn')
        ->set('mountedActions.0.data.cliente_documento', '04019015747513')
        ->set('mountedActions.0.data.medios', [unaParteDelPago(FormaDePago::Efectivo, '1000.00')])
        ->call('callMountedAction')
        ->assertHasNoErrors();

    $factura = Factura::query()->where('cuenta_id', $cuenta->id)->sole();

    expect($factura->cliente_nombre)->toBe('FERRETERÍA EL CLAVO')
        ->and($factura->cliente_documento)->toBe('04019015747513');
});

it('🔴 corregir un recibo trae su referencia y no lo cuenta como repetido', function (): void {
    ['cuenta' => $cuenta, 'cajera' => $cajera] = unaCuentaPorCobrar();
    $recibo = app(ReceptorDeAbono::class)->recibir($cuenta, [unaTransferencia('400.00', '550938114')], $cajera);

    $pagina = Livewire::test(CuentasAbiertas::class)
        ->call('prepararAbono', $cuenta->id)
        ->call('mountAction', 'corregirAbono', ['recibo' => $recibo->id]);

    /** @var array<string, array<string, mixed>> $medios */
    $medios = $pagina->get('mountedActions.1.data.medios');
    $llave = (string) array_key_first($medios);

    expect($medios[$llave]['referencia'])->toBe('550938114');

    $pagina->assertMountedActionModalDontSee('Esa referencia ya se usó')
        ->set('mountedActions.1.data.motivo', 'el numero de referencia estaba mal')
        ->set("mountedActions.1.data.medios.{$llave}.referencia", '')
        ->call('callMountedAction')
        ->assertHasErrors()
        ->set("mountedActions.1.data.medios.{$llave}.referencia", '550938115')
        ->call('callMountedAction')
        ->assertHasNoErrors();

    $nuevo = Abono::query()->where('cuenta_id', $cuenta->id)->whereKeyNot($recibo->id)->with('medios')->sole();

    expect($nuevo->medios->sole()->referencia)->toBe('550938115');
});

it('🔴 con algo que el seguro no cubre no abre diciendo 100 %, y con 100 % emite sin pedir pago', function (): void {
    $militar = unSeguroQueCubre('1.0000');
    $militar->update(['cubre_por_defecto' => false]);
    ['cuenta' => $cuenta] = unaCuentaPorCobrar($militar);

    $modal = elModalDeFacturar($cuenta)
        ->assertSet('mountedActions.0.data.forma_autorizacion', 'monto')
        ->assertSet('mountedActions.0.data.monto_autorizado', '0.00')
        ->assertMountedActionModalSee(['Nada de esta cuenta lo cubre el seguro.', 'No lo cubre el seguro', 'Lo paga todo el seguro', 'Cobrar L 1,000.00 y emitir']);

    $modal->set('mountedActions.0.data.cobertura_autorizada', '100')
        ->set('mountedActions.0.data.forma_autorizacion', 'porcentaje')
        ->assertMountedActionModalSee(['L 1,000.00 queda a crédito', 'No le toca pagar nada.', 'COPAGO: L 0.00 · REEMBOLSO: L 1,000.00', 'Emitir la factura'])
        ->assertMountedActionModalDontSee(['Lo paga todo el seguro', 'No lo cubre el seguro'])
        ->call('callMountedAction')
        ->assertHasNoErrors()
        ->assertSet('mountedActions.0.name', 'verFactura');

    $factura = Factura::query()->where('cuenta_id', $cuenta->id)->sole();

    expect($factura->a_cargo_del_seguro)->toBe('1000.00')
        ->and($factura->comentarios)->toContain('COPAGO: L 0.00 · REEMBOLSO: L 1,000.00')
        ->and(Abono::query()->where('cuenta_id', $cuenta->id)->exists())->toBeFalse();
});

it('con todo cubierto al 100 % abre en 100 % y no pide pago', function (): void {
    ['cuenta' => $cuenta] = unaCuentaPorCobrar(unSeguroQueCubre('1.0000'));

    elModalDeFacturar($cuenta)
        ->assertSet('mountedActions.0.data.forma_autorizacion', 'porcentaje')
        ->assertSet('mountedActions.0.data.cobertura_autorizada', '100')
        ->assertMountedActionModalSee(['No le toca pagar nada.', 'Emitir la factura'])
        ->call('callMountedAction')
        ->assertSet('mountedActions.0.name', 'verFactura');

    expect(Abono::query()->where('cuenta_id', $cuenta->id)->exists())->toBeFalse();
});

it('con seguro pregunta qué número trae el carné, y sale en la factura', function (): void {
    ['cuenta' => $cuenta] = unaCuentaPorCobrar(unSeguroQueCubre('1.0000'));

    elModalDeFacturar($cuenta)
        ->assertMountedActionModalSee(['¿Qué número trae el carné?', 'Póliza', 'No. de serie'])
        ->assertMountedActionModalDontSee('¿A nombre de quién sale la factura?')
        ->set('mountedActions.0.data.poliza_tipo', 'serie')
        ->set('mountedActions.0.data.poliza', '45-abc')
        ->call('callMountedAction')
        ->assertSet('mountedActions.0.name', 'verFactura');

    $factura = Factura::query()->where('cuenta_id', $cuenta->id)->sole();

    expect($factura->paciente_poliza)->toBe('45-ABC')
        ->and($factura->paciente_poliza_tipo?->value)->toBe('serie');
});

it('desde L 10,000 no ofrece consumidor final: la factura lleva los datos del cliente', function (): void {
    ['cuenta' => $cuenta] = unaCuentaPorCobrar();
    conUnServicioDe($cuenta, '9000.0000');

    elModalDeFacturar($cuenta->refresh())
        ->assertMountedActionModalSee([
            'Desde L 10,000 la factura lleva los datos del cliente.',
            $cuenta->encuentro->persona->nombreCompleto(),
        ]);
});
