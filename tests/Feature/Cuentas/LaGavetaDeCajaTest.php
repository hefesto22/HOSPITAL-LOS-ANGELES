<?php

declare(strict_types=1);

use App\Domain\Enums\EstadoFactura;
use App\Domain\Enums\EstadoTurnoDeCaja;
use App\Domain\Enums\FormaDePago;
use App\Domain\Exceptions\CajaException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\MedioDePago;
use App\Filament\Pages\Caja;
use App\Models\Abono;
use App\Models\Convenio;
use App\Models\Factura;
use App\Models\RangoCai;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Services\AbridorDeTurnoDeCaja;
use App\Services\ReceptorDeAbono;
use App\Support\ArqueoDelTurno;
use BezhanSalleh\FilamentShield\Support\Utils as ShieldUtils;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * ─────────────────────────────────────────────────────────────────────
 * LO QUE «CAJA» LE DICE A LA CAJERA (rediseño del 12-oct-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * La pantalla se armó para leerse de un vistazo: la gaveta como la suma
 * que es (fondo + efectivo = lo que tiene que haber), lo cobrado que no
 * va en la gaveta aparte, y los anulados fuera de la lista principal.
 * Lo que este archivo cuida es que esos números sean los del arqueo:
 *
 *   · la gaveta cuenta solo efectivo, y suma el fondo;
 *   · un recibo anulado no está en ningún total y va en su propio montón;
 *   · el nombre del paciente llega cargado (sin una consulta por recibo).
 *
 * ⚠️ Ayudante con nombre propio: con `--parallel` dos funciones globales
 * iguales en archivos distintos chocan.
 */

/**
 * Turno con fondo de L 300 y tres recibos: uno mixto (L 250 efectivo +
 * L 100 tarjeta), uno de L 80 en efectivo que se anula, y uno de L 50 en
 * efectivo.
 *
 * @return array{cajera: User, turno: TurnoDeCaja, mixto: Abono, anulado: Abono, ultimo: Abono}
 */
function unaGavetaConTresRecibos(): array
{
    $contado = Convenio::query()->where('codigo', Convenio::CODIGO_CONTADO)->first()
        ?? Convenio::factory()->contado()->create();

    $cuenta = unaCuentaCon($contado);
    conUnServicioDe($cuenta, '2000.0000');

    $cajera = User::factory()->create();
    $turno = TurnoDeCaja::factory()->deLaCajera($cajera)->create([
        'sede_id'       => $cuenta->sede_id,
        'fondo_inicial' => '300.00',
    ]);

    $receptor = app(ReceptorDeAbono::class);

    $mixto = $receptor->recibir(
        cuenta: $cuenta->refresh(),
        medios: [
            new MedioDePago(FormaDePago::Efectivo, Decimal::de('250.00')),
            new MedioDePago(FormaDePago::Tarjeta, Decimal::de('100.00')),
        ],
        quienRecibe: $cajera,
    );

    $anulado = $receptor->recibir(
        cuenta: $cuenta->refresh(),
        medios: [new MedioDePago(FormaDePago::Efectivo, Decimal::de('80.00'))],
        quienRecibe: $cajera,
    );
    $receptor->anular($anulado, 'se digito el monto equivocado', $cajera->id);

    $ultimo = $receptor->recibir(
        cuenta: $cuenta->refresh(),
        medios: [new MedioDePago(FormaDePago::Efectivo, Decimal::de('50.00'))],
        quienRecibe: $cajera,
    );

    test()->actingAs($cajera);

    return ['cajera' => $cajera, 'turno' => $turno, 'mixto' => $mixto, 'anulado' => $anulado, 'ultimo' => $ultimo];
}

it('🔴 la gaveta es el fondo más el efectivo vivo, y nada más', function (): void {
    unaGavetaConTresRecibos();

    $resumen = app(Caja::class)->resumen();
    assert(is_array($resumen));

    $fuera = [];

    foreach ($resumen['fueraDeLaGaveta'] as $linea) {
        $fuera[$linea['etiqueta']] = $linea['monto']->redondeado(2);
    }

    expect($resumen['fondo']->redondeado(2))->toBe('300.00')
        ->and($resumen['enLaGaveta'])->toHaveCount(1)
        ->and($resumen['enLaGaveta'][0]['monto']->redondeado(2))->toBe('300.00')
        ->and($resumen['gaveta']->redondeado(2))->toBe('600.00')
        ->and($fuera)->toBe([
            FormaDePago::Tarjeta->etiqueta()       => '100.00',
            FormaDePago::Transferencia->etiqueta() => '0.00',
        ])
        ->and($resumen['cobrado']->redondeado(2))->toBe('400.00');
})->note('300 de fondo + 250 + 50 en efectivo = 600 en la gaveta. Los 80 anulados no están en ningún lado, y los 100 de tarjeta van aparte: los liquida el POS.');

it('los anulados van en su propio montón, y los vigentes del último al primero', function (): void {
    ['mixto' => $mixto, 'anulado' => $anulado, 'ultimo' => $ultimo] = unaGavetaConTresRecibos();

    $resumen = app(Caja::class)->resumen();
    assert(is_array($resumen));

    expect(array_map(fn (Abono $abono): string => $abono->numero, $resumen['vigentes']))
        ->toBe([$ultimo->numero, $mixto->numero])
        ->and(array_map(fn (Abono $abono): string => $abono->numero, $resumen['anulados']))
        ->toBe([$anulado->numero]);
});

it('el nombre del paciente llega cargado con el recibo', function (): void {
    unaGavetaConTresRecibos();

    $resumen = app(Caja::class)->resumen();
    assert(is_array($resumen));

    foreach ([...$resumen['vigentes'], ...$resumen['anulados']] as $abono) {
        expect($abono->relationLoaded('medios'))->toBeTrue()
            ->and($abono->cuenta->relationLoaded('encuentro'))->toBeTrue()
            ->and($abono->cuenta->encuentro->relationLoaded('persona'))->toBeTrue();
    }
})->note('Si una de estas relaciones no viene cargada, cada fila de la lista hace su propia consulta (§13.2).');

it('avisa cuando el turno lleva abierto más de lo configurado', function (): void {
    ['turno' => $turno] = unaGavetaConTresRecibos();

    expect(app(Caja::class)->resumen()['abiertoHaceMucho'] ?? null)->toBeFalse();

    $turno->forceFill(['abierto_en' => now()->subHours(20)])->save();

    expect(app(Caja::class)->resumen()['abiertoHaceMucho'] ?? null)->toBeTrue();

    config()->set('sihla.caja.horas_para_avisar_turno_largo', 0);

    expect(app(Caja::class)->resumen()['abiertoHaceMucho'] ?? null)->toBeFalse();
})->note('El aviso no cierra nada ni bloquea el cobro: solo pone a la vista el turno que se olvidó. En 0 se apaga.');

it('sin turno abierto no hay resumen', function (): void {
    test()->actingAs(User::factory()->create());

    expect(app(Caja::class)->resumen())->toBeNull();
});

/*
|--------------------------------------------------------------------------
| El resumen del cierre (Mauricio, 3-dic-2026)
|--------------------------------------------------------------------------
|
| «Que diga con cuánto abrió, cuánto en transferencia, depósitos, para
| seguros y en efectivo.» Lo de los seguros sale de las facturas emitidas
| mientras el turno estuvo abierto.
*/

/**
 * Con la cuenta del turno: la de la fábrica abriría su propio CONTADO y
 * chocaría con el que ya existe (`convenios_codigo_unico`).
 *
 * @param numeric-string $total
 * @param numeric-string $seguro
 * @param array<string, mixed> $extra
 */
function facturaDeLaGaveta(RangoCai $rango, int $cuentaId, int $correlativo, string $total, string $seguro, ?CarbonInterface $emitida = null, array $extra = []): Factura
{
    return Factura::factory()->create(array_merge([
        'rango_cai_id'       => $rango->id,
        'cuenta_id'          => $cuentaId,
        'correlativo'        => $correlativo,
        'numero'             => sprintf('000-001-01-%08d', $correlativo),
        'emitida_en'         => $emitida ?? now(),
        'fecha_operacion'    => ($emitida ?? now())->toDateString(),
        'bruto'              => $total,
        'exento'             => $total,
        'total'              => $total,
        'a_cargo_del_seguro' => $seguro,
    ], $extra));
}

it('el cierre dice lo facturado en el turno y cuanto queda a cargo de los seguros', function (): void {
    ['turno' => $turno, 'mixto' => $mixto] = unaGavetaConTresRecibos();
    $rango = RangoCai::factory()->create(['sede_id' => $turno->sede_id]);
    $cuenta = $mixto->cuenta_id;

    facturaDeLaGaveta($rango, $cuenta, 1, '1000.00', '800.00');
    facturaDeLaGaveta($rango, $cuenta, 2, '500.00', '0.00');

    /*
     * Ni la de ayer —es de otro turno— ni la anulada suman.
     */
    facturaDeLaGaveta($rango, $cuenta, 3, '700.00', '700.00', now()->subDay());
    facturaDeLaGaveta($rango, $cuenta, 4, '300.00', '300.00', extra: [
        'estado'           => EstadoFactura::Anulada->value,
        'anulada_en'       => now(),
        'anulada_por'      => User::factory()->create()->id,
        'motivo_anulacion' => 'FACTURA DE PRUEBA ANULADA',
    ]);

    $facturado = $turno->refresh()->loFacturado();

    expect($facturado['facturas'])->toBe(2)
        ->and($facturado['total']->redondeado(2))->toBe('1500.00')
        ->and($facturado['aCargoDelSeguro']->redondeado(2))->toBe('800.00');
})->note('Lo de los seguros es a crédito: no entra a la gaveta ni cambia el arqueo, solo se dice.');

/*
|--------------------------------------------------------------------------
| El cierre impreso (Mauricio, 3-dic-2026)
|--------------------------------------------------------------------------
|
| «Al darle contar y cerrar, que se abra un modal para imprimir el
| reporte: así lo manejan bien por turno y tienen su copia física.»
*/

function quienVeLaGaveta(int $sedeId): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('View:TurnoDeCaja', 'web');

    $usuario = User::factory()->create(['is_active' => true, 'sede_id' => $sedeId]);
    $usuario->givePermissionTo('View:TurnoDeCaja');

    return $usuario;
}

it('el cierre se imprime con el arqueo y cada recibo con su paciente', function (): void {
    ['cajera' => $cajera, 'turno' => $turno, 'mixto' => $mixto] = unaGavetaConTresRecibos();

    app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('600.00'),
        cerradoPor: $cajera->id,
        cierreDelPos: Decimal::de('100.00'),
    );

    $paciente = $mixto->load('cuenta.encuentro.persona')->cuenta->encuentro->persona->nombreCompleto();

    test()->actingAs(quienVeLaGaveta($turno->sede_id))
        ->get(route('turnos.imprimir', ['turno' => $turno]))
        ->assertOk()
        ->assertSee('Cierre de caja')
        ->assertSee($turno->numero)
        ->assertSee('CUADRA')
        ->assertSee('L 600.00')
        ->assertSee($paciente)
        ->assertSee('ANULADO, NO SUMA:')
        ->assertDontSee('Transferencias y depósitos');
})->note('300 de fondo + 250 + 50 en efectivo = 600, y se contaron 600. El recibo de 80 sale aparte, como anulado, y no suma. Sin transferencias, su lista no gasta papel.');

it('🔴 el cierre impreso lo abre solo quien puede ver el turno', function (): void {
    ['turno' => $turno] = unaGavetaConTresRecibos();

    test()->actingAs(User::factory()->create(['is_active' => true, 'sede_id' => $turno->sede_id]))
        ->get(route('turnos.imprimir', ['turno' => $turno]))
        ->assertForbidden();
})->note('Lleva los nombres de los pacientes de cada recibo.');

/*
|--------------------------------------------------------------------------
| Los centavos (Mauricio, 3-dic-2026)
|--------------------------------------------------------------------------
|
| «Cuando es una diferencia de centavos se puede cerrar, ya que en efectivo
| no se cobran los centavos.» La gaveta de la prueba tiene que tener 600.
*/

it('una diferencia de centavos cierra sin explicacion y queda anotada en el arqueo', function (): void {
    ['cajera' => $cajera, 'turno' => $turno] = unaGavetaConTresRecibos();

    $cerrado = app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('599.50'),
        cerradoPor: $cajera->id,
        cierreDelPos: Decimal::de('100.00'),
    );

    expect($cerrado->estaAbierto())->toBeFalse()
        ->and($cerrado->diferencia)->toBe('-0.50')
        ->and($cerrado->notas_cierre)->toBeNull();
});

it('🔴 desde un lempira la diferencia sigue pidiendo explicacion', function (): void {
    ['cajera' => $cajera, 'turno' => $turno] = unaGavetaConTresRecibos();

    expect(fn () => app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('601.00'),
        cerradoPor: $cajera->id,
        cierreDelPos: Decimal::de('100.00'),
    ))->toThrow(CajaException::class, 'Escribí qué pasó');

    expect($turno->refresh()->estaAbierto())->toBeTrue();
})->note('El tope vive en config/sihla.php (caja.diferencia_sin_explicacion): en 0 vuelve a pedir explicación por cualquier diferencia.');

/*
|--------------------------------------------------------------------------
| Corregir el fondo (Mauricio, 4-dic-2026: «se les olvidó colocarlo»)
|--------------------------------------------------------------------------
*/

it('el fondo olvidado se corrige con el turno abierto y queda en el registro de actividad', function (): void {
    ['turno' => $turno] = unaGavetaConTresRecibos();
    $turno->forceFill(['fondo_inicial' => '0.00'])->save();

    app(AbridorDeTurnoDeCaja::class)->corregirFondo(
        turno: $turno,
        fondo: Decimal::de('1000.00'),
        motivo: 'se abrio sin escribir el fondo',
    );

    $registro = Activity::query()
        ->where('log_name', 'caja')
        ->where('subject_id', $turno->id)
        ->value('description');

    expect($turno->refresh()->fondo_inicial)->toBe('1000.00')
        ->and($turno->efectivoEsperado()->redondeado(2))->toBe('1300.00')
        ->and($turno->estado)->toBe(EstadoTurnoDeCaja::Abierto)
        ->and($registro)->toContain('DE L 0.00 A L 1000.00')
        ->and($registro)->toContain('SE ABRIO SIN ESCRIBIR EL FONDO');
})->note('1,000 de fondo + 250 + 50 en efectivo = 1,300. El recibo anulado de 80 no suma.');

it('con el turno cerrado el arqueo se rehace con el fondo nuevo y lo contado no cambia', function (): void {
    ['cajera' => $cajera, 'turno' => $turno] = unaGavetaConTresRecibos();

    app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('600.00'),
        cerradoPor: $cajera->id,
        cierreDelPos: Decimal::de('100.00'),
    );

    app(AbridorDeTurnoDeCaja::class)->corregirFondo(
        turno: $turno->refresh(),
        fondo: Decimal::de('500.00'),
        motivo: 'el fondo de ese dia era de quinientos',
    );

    $turno->refresh();

    expect($turno->fondo_inicial)->toBe('500.00')
        ->and($turno->efectivo_esperado)->toBe('800.00')
        ->and($turno->efectivo_contado)->toBe('600.00')
        ->and($turno->diferencia)->toBe('-200.00');
})->note('Antes: 300 + 300 = 600 y se contaron 600, cuadró. Con 500 de fondo tenían que haber 800: faltan 200.');

it('corregir el fondo pide motivo', function (): void {
    ['turno' => $turno] = unaGavetaConTresRecibos();

    expect(fn () => app(AbridorDeTurnoDeCaja::class)->corregirFondo(
        turno: $turno,
        fondo: Decimal::de('1000.00'),
        motivo: 'olvido',
    ))->toThrow(CajaException::class, 'por qué se corrige');

    expect($turno->refresh()->fondo_inicial)->toBe('300.00');
});

it('solo el super administrador corrige el fondo', function (): void {
    ['turno' => $turno] = unaGavetaConTresRecibos();

    $soporte = User::factory()->create();
    $soporte->assignRole(Role::findOrCreate(ShieldUtils::getSuperAdminName(), 'web'));

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('Update:TurnoDeCaja', 'web');

    $administracion = User::factory()->create();
    $administracion->givePermissionTo('Update:TurnoDeCaja');

    expect(Gate::forUser($soporte)->allows('corregirFondo', $turno))->toBeTrue()
        ->and(Gate::forUser($administracion)->allows('corregirFondo', $turno))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| El cierre del POS (Mauricio, 8-dic-2026)
|--------------------------------------------------------------------------
|
| «Al cerrar caja, que marque con cuánto cierra el POS, en cada turno.» En
| la gaveta de la prueba se cobraron L 100.00 con tarjeta, en un recibo.
*/

it('🔴 el cierre guarda el POS contra lo cobrado con tarjeta, congelado', function (): void {
    ['cajera' => $cajera, 'turno' => $turno] = unaGavetaConTresRecibos();

    expect($turno->tarjetaEsperada()->redondeado(2))->toBe('100.00')
        ->and($turno->cobrosConTarjeta())->toBe(1);

    $cerrado = app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('600.00'),
        cerradoPor: $cajera->id,
        cierreDelPos: Decimal::de('100.00'),
    );

    expect($cerrado->tarjeta_esperada)->toBe('100.00')
        ->and($cerrado->tarjeta_pos)->toBe('100.00')
        ->and($cerrado->tarjeta_diferencia)->toBe('0.00');
});

it('🔴 sin el cierre del POS el turno no se cierra', function (): void {
    ['cajera' => $cajera, 'turno' => $turno] = unaGavetaConTresRecibos();

    expect(fn () => app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('600.00'),
        cerradoPor: $cajera->id,
    ))->toThrow(CajaException::class, 'con cuánto cerró el POS');

    expect($turno->refresh()->estaAbierto())->toBeTrue();
})->note('Obligatorio en cada turno (Mauricio, 8-dic-2026): si no hubo ventas con tarjeta, se escribe cero.');

it('🔴 si el POS no cuadra pide explicación, y con ella cierra con la diferencia anotada', function (): void {
    ['cajera' => $cajera, 'turno' => $turno] = unaGavetaConTresRecibos();

    expect(fn () => app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('600.00'),
        cerradoPor: $cajera->id,
        cierreDelPos: Decimal::de('90.00'),
    ))->toThrow(CajaException::class, 'El POS no cuadra');

    expect($turno->refresh()->estaAbierto())->toBeTrue();

    $cerrado = app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('600.00'),
        notas: 'UNA TARJETA SE PASO DOS VECES Y SE ANULO EN EL POS',
        cerradoPor: $cajera->id,
        cierreDelPos: Decimal::de('90.00'),
    );

    expect($cerrado->tarjeta_diferencia)->toBe('-10.00')
        ->and($cerrado->diferencia)->toBe('0.00');
})->note('La gaveta cuadra exacto: lo que pide la nota es el POS.');

it('unos centavos de diferencia en el POS cierran sin explicación', function (): void {
    ['cajera' => $cajera, 'turno' => $turno] = unaGavetaConTresRecibos();

    $cerrado = app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('600.00'),
        cerradoPor: $cajera->id,
        cierreDelPos: Decimal::de('100.40'),
    );

    expect($cerrado->tarjeta_diferencia)->toBe('0.40')
        ->and($cerrado->notas_cierre)->toBeNull();
});

it('el papel del cierre lleva el POS', function (): void {
    ['cajera' => $cajera, 'turno' => $turno] = unaGavetaConTresRecibos();

    app(AbridorDeTurnoDeCaja::class)->cerrar(
        turno: $turno,
        efectivoContado: Decimal::de('600.00'),
        cerradoPor: $cajera->id,
        cierreDelPos: Decimal::de('100.00'),
    );

    test()->actingAs(quienVeLaGaveta($turno->sede_id))
        ->get(route('turnos.imprimir', ['turno' => $turno]))
        ->assertOk()
        ->assertSee(['Tarjeta en el POS', 'En el sistema, 1 cobro', 'Papel del POS']);
});

it('el POS va completo o no va: la base no guarda medio cierre', function (): void {
    ['turno' => $turno] = unaGavetaConTresRecibos();

    expect(fn () => DB::table('turnos_de_caja')->where('id', $turno->id)->update(['tarjeta_pos' => '100.00']))
        ->toThrow(QueryException::class);
})->note('Un turno abierto no tiene cierre de POS, y uno cerrado lo tiene con sus tres números o con ninguno (los de antes del 8-dic).');

it('🔴 el cierre lista cada transferencia con su banco, su referencia y su monto', function (): void {
    ['cajera' => $cajera, 'turno' => $turno, 'ultimo' => $ultimo] = unaGavetaConTresRecibos();
    $cuenta = $ultimo->cuenta()->sole();
    $receptor = app(ReceptorDeAbono::class);

    $mixto = $receptor->recibir(
        cuenta: $cuenta->refresh(),
        medios: [
            new MedioDePago(FormaDePago::Transferencia, Decimal::de('400.00'), 'Ficohsa', '550938114'),
            new MedioDePago(FormaDePago::Efectivo, Decimal::de('25.00')),
        ],
        quienRecibe: $cajera,
    );
    $vieja = $receptor->recibir(
        cuenta: $cuenta->refresh(),
        medios: [new MedioDePago(FormaDePago::Transferencia, Decimal::de('150.00'), 'Banco Atlántida', '77120458')],
        quienRecibe: $cajera,
    );

    /* Como las de antes del 1-ene-2027, que no tienen número. */
    DB::statement('ALTER TABLE abono_medios DROP CONSTRAINT abono_medios_transferencia_con_referencia');
    DB::table('abono_medios')->where('abono_id', $vieja->id)->update(['referencia' => null]);

    $arqueo = ArqueoDelTurno::de($turno->refresh());

    expect(array_map(fn (array $pago): array => [$pago['banco'], $pago['referencia'], $pago['recibo'], $pago['monto']], $arqueo['transferencias']))->toBe([
        ['Banco Atlántida', null, $vieja->numero, '150.00'],
        ['Ficohsa', '550938114', $mixto->numero, '400.00'],
    ])
        ->and($arqueo['transferido'])->toBe('550.00')
        ->and($arqueo['porBanco'])->toBe(['Banco Atlántida' => '150.00', 'Ficohsa' => '400.00'])
        ->and(array_map(fn (array $pago): string => $pago['forma'].' '.$pago['monto'], $arqueo['mostrador']))
        ->toBe(['Efectivo 250.00', 'Efectivo 50.00', 'Efectivo 25.00', 'Tarjeta 100.00'])
        ->and($arqueo['enMostrador'])->toBe('425.00')
        ->and($arqueo['cobrado'])->toBe('975.00')
        ->and($arqueo['anulados'])->toHaveCount(1);

    test()->actingAs(quienVeLaGaveta($turno->sede_id))
        ->get(route('turnos.imprimir', ['turno' => $turno]))
        ->assertOk()
        ->assertSeeInOrder(['Transferencias y depósitos', 'Banco Atlántida', 'Sin referencia', 'Ficohsa', '550938114', '2 transferencias', 'L 550.00', 'Efectivo y tarjeta', 'L 425.00']);
})->note('El recibo mixto sale en las dos listas, cada una con su parte: las dos suman lo cobrado en el turno.');
