<?php

declare(strict_types=1);

use App\Domain\Enums\AccionDeLectura;
use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RevisionDelCierre;
use App\Domain\Exceptions\CajaException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\MedioDePago;
use App\Exports\Cierres\CierresDeCaja;
use App\Filament\Resources\TurnosDeCaja\Pages\ListTurnosDeCaja;
use App\Models\AccesoExpediente;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Services\AbridorDeTurnoDeCaja;
use App\Services\ReceptorDeAbono;
use App\Services\RevisorDeCierres;
use BezhanSalleh\FilamentShield\Support\Utils as ShieldUtils;
use Carbon\CarbonImmutable;
use Database\Seeders\MatrizDePermisosSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * ─────────────────────────────────────────────────────────────────────
 * BIEN, MAL, CORREGIDO Y EL EXCEL (Mauricio, 2-ene-2027)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «Que diga qué corte está bien y cuál está mal para que lo corrija el
 * usuario que cerró ese turno y le aparezca notificación», y «descargar
 * los cierres en Excel de un día a otro, cada uno en su hoja».
 */

beforeEach(function (): void {
    foreach (MatrizDePermisosSeeder::ACCIONES as $accion) {
        Permission::findOrCreate("{$accion}:TurnoDeCaja", 'web');
    }

    foreach (['caja', 'direccion', ShieldUtils::getSuperAdminName()] as $rol) {
        Role::findOrCreate($rol, 'web');
    }

    test()->seed(MatrizDePermisosSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function personaDeLosCortes(string $rol, int $sede, string $nombre): User
{
    $persona = User::factory()->create(['is_active' => true, 'sede_id' => $sede, 'name' => $nombre, 'turno' => $rol === 'caja' ? 'Turno A' : null]);
    $persona->assignRole($rol);

    return $persona;
}

/**
 * Un turno cerrado por Génesis: fondo de 300, 250 en efectivo, 100 con
 * tarjeta y una transferencia de 60 con su referencia «004512». El POS lo
 * escribió en 40: le faltan 60.
 *
 * @return array{turno: TurnoDeCaja, cajera: User, administradora: User, cuenta: Cuenta}
 */
function unCorteMalEscrito(): array
{
    $contado = Convenio::query()->where('codigo', Convenio::CODIGO_CONTADO)->first() ?? Convenio::factory()->contado()->create();
    $cuenta = unaCuentaCon($contado);
    conUnServicioDe($cuenta, '2000.0000');

    $cajera = personaDeLosCortes('caja', $cuenta->sede_id, 'GENESIS RIVAS');
    $administradora = personaDeLosCortes('direccion', $cuenta->sede_id, 'ANGELA CARDONA');

    $turno = TurnoDeCaja::factory()->deLaCajera($cajera)->create(['sede_id' => $cuenta->sede_id, 'fondo_inicial' => '300.00']);

    app(ReceptorDeAbono::class)->recibir(
        cuenta: $cuenta->refresh(),
        medios: [
            new MedioDePago(FormaDePago::Efectivo, Decimal::de('250.00')),
            new MedioDePago(FormaDePago::Tarjeta, Decimal::de('100.00')),
            new MedioDePago(FormaDePago::Transferencia, Decimal::de('60.00'), 'Banco Atlántida', '004512'),
        ],
        quienRecibe: $cajera,
    );

    $turno = app(AbridorDeTurnoDeCaja::class)->cerrar($turno, Decimal::de('550.00'), 'NO SE QUE PASO CON EL POS', $cajera->id, Decimal::de('40.00'));

    return ['turno' => $turno, 'cajera' => $cajera, 'administradora' => $administradora, 'cuenta' => $cuenta];
}

// ── Bien o mal ────────────────────────────────────────────────────────

it('🔴 marcar mal un corte le avisa en el acto a quien lo cerró, y a nadie más', function (): void {
    ['turno' => $turno, 'cajera' => $cajera, 'administradora' => $administradora] = unCorteMalEscrito();

    test()->actingAs($administradora);

    Livewire::test(ListTurnosDeCaja::class)
        ->callAction(TestAction::make('marcarMal')->arguments(['turno' => $turno->id]), ['nota' => 'el papel del pos dice 100.00'])
        ->assertHasNoActionErrors()
        ->assertNotified('Le avisamos a GENESIS RIVAS');

    $turno->refresh();
    $aviso = $cajera->unreadNotifications()->sole();

    expect($turno->revision)->toBe(RevisionDelCierre::Mal)
        ->and($turno->revision_nota)->toBe('EL PAPEL DEL POS DICE 100.00')
        ->and($turno->revisado_por)->toBe($administradora->id)
        ->and($aviso->data['title'])->toContain('Revisá tu cierre del TURNO A')
        ->and($aviso->data['body'])->toContain('EL PAPEL DEL POS DICE 100.00')
        ->and($aviso->data['actions'][0]['url'])->toContain('action=corregirCierre')
        ->and($administradora->notifications()->count())->toBe(0);
})->note('Con `notifyNow`: encolado, sin quien atienda la cola, el aviso no llega nunca (§9.A4).');

it('«está mal» sin decir qué no se guarda', function (): void {
    ['turno' => $turno, 'administradora' => $administradora] = unCorteMalEscrito();

    expect(fn (): TurnoDeCaja => app(RevisorDeCierres::class)->marcarMal($turno, 'mal', $administradora))->toThrow(CajaException::class)
        ->and($turno->refresh()->revision)->toBeNull()
        ->and(fn () => DB::transaction(fn () => DB::table('turnos_de_caja')->where('id', $turno->id)->update(['revision' => 'mal'])))->toThrow(QueryException::class);
});

it('un turno abierto no se revisa: todavía no tiene corte', function (): void {
    ['turno' => $cerrado, 'administradora' => $administradora] = unCorteMalEscrito();
    $abierto = TurnoDeCaja::factory()->create(['sede_id' => $cerrado->sede_id]);

    expect(fn (): TurnoDeCaja => app(RevisorDeCierres::class)->marcarBien($abierto, $administradora))->toThrow(CajaException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('turnos_de_caja')->where('id', $abierto->id)->update(['revision' => 'bien'])))->toThrow(QueryException::class);
});

it('🔴 la cajera ve cómo está su corte, pero no dice si está bien ni baja el Excel', function (): void {
    ['turno' => $turno, 'cajera' => $cajera, 'administradora' => $administradora] = unCorteMalEscrito();

    expect(Gate::forUser($cajera)->allows('revisar', TurnoDeCaja::class))->toBeFalse()
        ->and(Gate::forUser($administradora)->allows('revisar', TurnoDeCaja::class))->toBeTrue();

    test()->actingAs($cajera);

    Livewire::test(ListTurnosDeCaja::class)
        ->assertSee('Sin revisar')
        ->assertDontSee('Por revisar')
        ->assertActionHidden('descargarExcel')
        ->assertActionHidden('marcarBien', ['turno' => $turno->id])
        ->assertActionHidden('marcarMal', ['turno' => $turno->id])
        ->call('mountAction', 'marcarBien', ['turno' => $turno->id]);

    expect($turno->refresh()->revision)->toBeNull();
})->note('Llamar la acción a mano desde el navegador tampoco la corre: la visibilidad se mira en el servidor.');

it('la administración marca bien con un toque', function (): void {
    ['turno' => $turno, 'administradora' => $administradora] = unCorteMalEscrito();

    test()->actingAs($administradora);

    Livewire::test(ListTurnosDeCaja::class)
        ->assertSet('activeTab', 'por_revisar')
        ->assertSee('Por revisar')
        ->call('mountAction', 'marcarBien', ['turno' => $turno->id])
        ->assertNotified()
        ->assertSee('Todos los cortes están revisados');

    expect($turno->refresh()->revision)->toBe(RevisionDelCierre::Bien)
        ->and($turno->revisado_por)->toBe($administradora->id);
});

it('de un solo se marcan bien los que cuadran exacto, y no los demás', function (): void {
    ['turno' => $descuadrado, 'cajera' => $cajera, 'administradora' => $administradora] = unCorteMalEscrito();

    $cuadran = TurnoDeCaja::factory()->count(2)->deLaCajera($cajera)->cerrado()->create(['sede_id' => $descuadrado->sede_id, 'fondo_inicial' => '500.00', 'efectivo_esperado' => '500.00', 'diferencia' => '0.00']);
    $corregido = TurnoDeCaja::factory()->deLaCajera($cajera)->cerrado()->create(['sede_id' => $descuadrado->sede_id, 'efectivo_esperado' => '500.00', 'diferencia' => '0.00']);
    DB::table('turnos_de_caja')->where('id', $corregido->id)->update(['revision' => 'corregido']);

    test()->actingAs($administradora);

    Livewire::test(ListTurnosDeCaja::class)
        ->assertSee('Marcar bien los 2 que cuadran')
        ->callTableAction('marcarBienLosQueCuadran')
        ->assertNotified('2 cortes marcados bien');

    expect($cuadran->every(fn (TurnoDeCaja $turno): bool => $turno->refresh()->revision === RevisionDelCierre::Bien))->toBeTrue()
        ->and($descuadrado->refresh()->revision)->toBeNull()
        ->and($corregido->refresh()->revision)->toBe(RevisionDelCierre::Corregido);
});

// ── Corregirlo ────────────────────────────────────────────────────────

it('🔴 quien lo cerró lo corrige desde la pantalla, y vuelve a la administración', function (): void {
    ['turno' => $turno, 'cajera' => $cajera, 'administradora' => $administradora] = unCorteMalEscrito();
    app(RevisorDeCierres::class)->marcarMal($turno, 'EL PAPEL DEL POS DICE 100.00', $administradora);

    test()->actingAs($cajera);

    Livewire::test(ListTurnosDeCaja::class)
        ->mountAction('corregirCierre', ['turno' => $turno->id])
        ->assertMountedActionModalSee('EL PAPEL DEL POS DICE 100.00')
        ->set('mountedActions.0.data.correccion', ['contado' => '550.00', 'pos' => '100.00', 'notas' => 'NO SE QUE PASO CON EL POS'])
        ->callMountedAction()
        ->assertNotified('Cierre corregido')
        ->assertDispatched('cierre-corregido', turno: $turno->id)
        ->assertSet('mountedActions.0.name', 'imprimirCierre');

    $turno->refresh();

    expect($turno->revision)->toBe(RevisionDelCierre::Corregido)
        ->and($turno->tarjeta_pos)->toBe('100.00')
        ->and($turno->tarjeta_diferencia)->toBe('0.00')
        ->and($turno->tarjeta_esperada)->toBe('100.00')
        ->and($turno->efectivo_esperado)->toBe('550.00')
        ->and($turno->corregido_por)->toBe($cajera->id)
        ->and($cajera->unreadNotifications()->count())->toBe(0)
        ->and($administradora->unreadNotifications()->sole()->data['title'])->toContain('Ya corrigieron el cierre del TURNO A');

    $rastro = Activity::query()->where('event', 'corregir_cierre')->sole();

    expect($rastro->getProperty('antes.pos'))->toBe('40.00')
        ->and($rastro->getProperty('despues.pos'))->toBe('100.00');
})->note('Lo esperado no se mueve: sale de los recibos y quedó congelado al cerrar. El antes y el después quedan en el registro de actividad.');

it('🔴 otra cajera no corrige el corte que no cerró', function (): void {
    ['turno' => $turno, 'administradora' => $administradora] = unCorteMalEscrito();
    app(RevisorDeCierres::class)->marcarMal($turno, 'EL PAPEL DEL POS DICE 100.00', $administradora);

    $otra = personaDeLosCortes('caja', $turno->sede_id, 'ROSA MEJIA');
    test()->actingAs($otra);

    Livewire::test(ListTurnosDeCaja::class)
        ->mountAction('corregirCierre', ['turno' => $turno->id])
        ->assertNotified('Ese cierre lo corrige quien lo cerró')
        ->assertActionNotMounted();

    expect(Gate::forUser($otra)->allows('corregirCierre', $turno->refresh()))->toBeFalse()
        ->and(TurnoDeCaja::porCorregirDe($otra->id))->toHaveCount(0);
});

it('la corrección pide lo mismo que el cierre: cambiar algo, y explicar si no cuadra', function (): void {
    ['turno' => $turno, 'cajera' => $cajera, 'administradora' => $administradora] = unCorteMalEscrito();
    $revisor = app(RevisorDeCierres::class);

    expect(fn () => $revisor->corregir($turno, Decimal::de('550.00'), Decimal::de('100.00'), null, $cajera))->toThrow(CajaException::class, 'no está marcado para corregir');

    $revisor->marcarMal($turno, 'REVISA EL EFECTIVO', $administradora);

    expect(fn () => $revisor->corregir($turno, Decimal::de('550.00'), Decimal::de('40.00'), 'NO SE QUE PASO CON EL POS', $cajera))->toThrow(CajaException::class, 'No cambiaste nada')
        ->and(fn () => $revisor->corregir($turno, Decimal::de('500.00'), Decimal::de('100.00'), 'NO SE', $cajera))->toThrow(CajaException::class, 'Todavía hay una diferencia')
        ->and(fn () => $revisor->corregir($turno, Decimal::de('550.00'), null, 'NO SE QUE PASO CON EL POS', $cajera))->toThrow(CajaException::class)
        ->and($turno->refresh()->revision)->toBe(RevisionDelCierre::Mal)
        ->and($turno->efectivo_contado)->toBe('550.00');
});

it('un turno de antes del cierre del POS se corrige sin inventarle uno', function (): void {
    ['cajera' => $cajera, 'administradora' => $administradora, 'turno' => $otro] = unCorteMalEscrito();
    $viejo = TurnoDeCaja::factory()->deLaCajera($cajera)->cerrado('500.00')->create(['sede_id' => $otro->sede_id]);
    $revisor = app(RevisorDeCierres::class);

    $revisor->marcarMal($viejo, 'FALTA EXPLICAR LA DIFERENCIA', $administradora);
    $corregido = $revisor->corregir($viejo, Decimal::de($viejo->efectivo_esperado ?? '0')->sumar(Decimal::de('20')), null, 'SOBRARON VEINTE DE UN VUELTO', $cajera);

    expect($corregido->tarjeta_pos)->toBeNull()
        ->and($corregido->diferencia)->toBe('20.00');
});

it('la franja roja sale en cualquier pantalla de quien tiene que corregir', function (): void {
    ['turno' => $turno, 'cajera' => $cajera, 'administradora' => $administradora] = unCorteMalEscrito();
    app(RevisorDeCierres::class)->marcarMal($turno, 'EL PAPEL DEL POS DICE 100.00', $administradora);

    test()->actingAs($cajera)->get(ListTurnosDeCaja::getUrl())->assertOk()->assertSee('Revisá tu cierre del TURNO A');
    test()->actingAs($administradora)->get(ListTurnosDeCaja::getUrl())->assertOk()->assertDontSee('Revisá tu cierre del TURNO A');
});

// ── El Excel ──────────────────────────────────────────────────────────

function elExcelDeLosCortes(CarbonImmutable $desde, CarbonImmutable $hasta): Spreadsheet
{
    $ruta = tempnam(sys_get_temp_dir(), 'cierres');
    file_put_contents($ruta, Excel::raw(CierresDeCaja::entre($desde, $hasta), Maatwebsite\Excel\Excel::XLSX));
    $libro = IOFactory::load($ruta);
    unlink($ruta);

    return $libro;
}

it('🔴 cada cierre sale en su hoja, con un resumen al frente y los números del papel', function (): void {
    ['turno' => $turno, 'administradora' => $administradora] = unCorteMalEscrito();
    $hoy = CarbonImmutable::now();

    TurnoDeCaja::factory()->cerrado()->create(['sede_id' => $turno->sede_id, 'nombre' => 'TURNO A']);
    TurnoDeCaja::factory()->create(['sede_id' => $turno->sede_id, 'nombre' => 'TURNO B']);
    TurnoDeCaja::factory()->cerrado()->create(['sede_id' => $turno->sede_id, 'nombre' => 'TURNO C', 'fecha_operacion' => $hoy->subDays(5)->toDateString()]);

    test()->actingAs($administradora);
    $libro = elExcelDeLosCortes($hoy, $hoy);
    $dia = $turno->fecha_operacion->format('d-m');

    expect($libro->getSheetNames())->toBe(['RESUMEN', "{$dia} TURNO A", "{$dia} TURNO A (2)"]);

    $resumen = $libro->getSheetByNameOrThrow('RESUMEN');
    $hoja = collect($libro->getAllSheets())->first(fn ($una): bool => str_contains((string) $una->getCell('A2')->getValue(), $turno->numero));
    assert($hoja !== null);

    $filas = [];

    foreach ($hoja->toArray(null, true, false) as $fila) {
        $filas[is_scalar($fila[0]) ? (string) $fila[0] : ''] = $fila;
    }

    expect($filas['Tenía que haber'][1])->toEqual(550)
        ->and($filas['Se contó'][1])->toEqual(550)
        ->and($filas['Cierre del POS'][1])->toEqual(40)
        ->and($filas['Diferencia del POS'][1])->toEqual(-60)
        ->and($filas['Banco Atlántida'][1])->toBe('004512')
        ->and($filas['Banco Atlántida'][5])->toEqual(60)
        ->and($resumen->getCell('A7')->getValue())->toBe('TOTAL')
        ->and($resumen->getCell('G7')->getCalculatedValue())->toEqual(410);
})->note('La referencia va como texto: «004512» puesta como número pierde los ceros y ya no se encuentra en el banco. El turno abierto y el de otro día no entran.');

it('se baja desde la pantalla, de un día a otro, y queda en la bitácora', function (): void {
    ['administradora' => $administradora, 'turno' => $turno] = unCorteMalEscrito();
    test()->actingAs($administradora);

    $dia = $turno->fecha_operacion->toDateString();

    Livewire::test(ListTurnosDeCaja::class)
        ->mountAction('descargarExcel')
        ->set('mountedActions.0.data.desde', $dia)
        ->set('mountedActions.0.data.hasta', $dia)
        ->assertMountedActionModalSee('1 cierre: un resumen y su hoja')
        ->callMountedAction()
        ->assertFileDownloaded("cierres-de-caja-{$dia}.xlsx");

    expect(AccesoExpediente::query()->where('recurso_tipo', TurnoDeCaja::class)->where('accion', AccionDeLectura::Exportar->value)->count())->toBe(1);
});

it('sin cierres, o con más de los que caben, no baja nada y dice por qué', function (): void {
    ['administradora' => $administradora, 'turno' => $turno] = unCorteMalEscrito();
    test()->actingAs($administradora);
    config(['sihla.caja.cierres_por_excel' => 1]);
    TurnoDeCaja::factory()->cerrado()->create(['sede_id' => $turno->sede_id]);

    $hoy = CarbonImmutable::now()->toDateString();

    Livewire::test(ListTurnosDeCaja::class)
        ->mountAction('descargarExcel')
        ->set('mountedActions.0.data.desde', $hoy)
        ->set('mountedActions.0.data.hasta', $hoy)
        ->assertMountedActionModalSee('Son 2 cierres y caben 1')
        ->callMountedAction()
        ->assertNotified('Son 2 cierres y caben 1: elegí menos días');

    expect(AccesoExpediente::query()->where('accion', AccionDeLectura::Exportar->value)->count())->toBe(0);
});
