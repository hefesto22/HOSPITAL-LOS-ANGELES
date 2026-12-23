<?php

declare(strict_types=1);

use App\Domain\Enums\EstadoConteo;
use App\Domain\Enums\MotivoDeAjuste;
use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoDeAjuste;
use App\Domain\Enums\TipoServicio;
use App\Domain\Exceptions\AjusteException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LoteContado;
use App\Filament\Pages\Existencias;
use App\Models\Ajuste;
use App\Models\AjusteLinea;
use App\Models\Almacen;
use App\Models\Conteo;
use App\Models\CostoPromedio;
use App\Models\Existencia;
use App\Models\Item;
use App\Models\Lote;
use App\Models\Servicio;
use App\Models\User;
use App\Services\CargadorDeInventarioInicial;
use App\Services\CerradorDeConteo;
use App\Services\ContadorDesdeExistencias;
use App\Services\CorrectorDesdeExistencias;
use App\Services\DescargadorDeExistencias;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| El laboratorio controla su estante (23-dic-2026)
|--------------------------------------------------------------------------
|
| Mauricio: «además de bajar, que se pueda subir la cantidad, además de
| contar, para que lo hagan en laboratorio; laboratorio no le pide a
| nadie, él controla todo».
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

/**
 * El laboratorista con su estante y un kit de 21 pruebas en un lote.
 *
 * @return array{kit: Item, estante: Almacen, existencia: Existencia, quien: User}
 */
function elLaboratoristaConUnKit(string $cuantas = '21'): array
{
    actingAsAdmin();

    $servicio = Servicio::factory()->de(TipoServicio::Laboratorio)->create();
    $estante = Almacen::factory()->de(TipoAlmacen::StockDeServicio)->create([
        'sede_id'     => $servicio->sede_id,
        'servicio_id' => $servicio->id,
        'nombre'      => 'LABORATORIO',
    ]);

    $kit = unMedicamentoDeStockInfinito();
    $kit->update(['nombre' => 'KIT ACIDO URICO', 'manejan_inventario' => ['laboratorio']]);

    app(CargadorDeInventarioInicial::class)->cargar($kit, $estante, [
        new LoteContado(item: $kit, numero: 'K-1', cantidad: Decimal::de($cuantas), vencimiento: now()->addYear()),
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->seed(RoleSeeder::class);

    foreach (['Ajuste', 'Conteo', 'Existencia', 'Item', 'Almacen'] as $sujeto) {
        foreach (MatrizDePermisosSeeder::ACCIONES as $accion) {
            Permission::findOrCreate("{$accion}:{$sujeto}", 'web');
        }
    }

    Permission::findOrCreate('View:Existencias', 'web');
    test()->seed(MatrizDePermisosSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $quien = User::factory()->create(['is_active' => true, 'sede_id' => $estante->sede_id]);
    $quien->assignRole('laboratorio');
    test()->actingAs($quien);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return [
        'kit'        => $kit->refresh(),
        'estante'    => $estante,
        'existencia' => Existencia::query()->where('item_id', $kit->id)->where('almacen_id', $estante->id)->firstOrFail(),
        'quien'      => $quien,
    ];
}

/**
 * @return Testable<Existencias>
 */
function susExistencias(): Testable
{
    return Livewire::test(Existencias::class);
}

// ── Subir ─────────────────────────────────────────────────────────────

it('🔴 el laboratorista sube la cantidad desde la fila, y queda en el historial con su nombre', function (): void {
    ['kit' => $kit, 'estante' => $estante, 'existencia' => $existencia, 'quien' => $quien] = elLaboratoristaConUnKit();

    susExistencias()
        ->assertTableActionVisible('contar', $kit)
        ->assertTableActionVisible('subir', $kit)
        ->assertTableActionVisible('bajar', $kit)
        ->mountTableAction('subir', $kit)
        ->assertTableActionDataSet(['existencia_id' => $existencia->id, 'cantidad' => '1'])
        ->setTableActionData(['cantidad' => '2', 'por_que' => 'aparecio'])
        ->assertMountedActionModalSee('En ese lote hay 21: van a quedar 23')
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified('Subido: 2 '.($kit->unidadDispensacion->codigo ?? 'UND'));

    $ajuste = Ajuste::query()->where('tipo', TipoDeAjuste::Correccion->value)->sole();
    $linea = AjusteLinea::query()->where('ajuste_id', $ajuste->id)->sole();

    expect(elSaldoDe($kit, $estante))->toBe('23.0000')
        ->and($ajuste->created_by)->toBe($quien->id)
        ->and($linea->motivo)->toBe(MotivoDeAjuste::ErrorDeRegistro)
        ->and($linea->texto)->toBe('HABÍA MÁS EN EL ESTANTE');
});

it('subir pide decir por qué, y «otra razón» pide la nota', function (): void {
    ['kit' => $kit, 'estante' => $estante] = elLaboratoristaConUnKit();

    susExistencias()
        ->callTableAction('subir', $kit, data: ['cantidad' => '2'])
        ->assertHasTableActionErrors(['por_que' => 'required']);

    susExistencias()
        ->callTableAction('subir', $kit, data: ['cantidad' => '2', 'por_que' => 'otro'])
        ->assertHasTableActionErrors(['nota' => 'required']);

    expect(elSaldoDe($kit, $estante))->toBe('21.0000');
});

it('🔴 un lote que quedó en cero también se puede subir', function (): void {
    ['kit' => $kit, 'estante' => $estante, 'existencia' => $existencia] = elLaboratoristaConUnKit('2');

    app(DescargadorDeExistencias::class)->bajar($existencia, MotivoDeAjuste::UsoEnElLaboratorio, Decimal::de('2'));
    expect(elSaldoDe($kit, $estante))->toBe('0.0000');

    susExistencias()
        ->callTableAction('subir', $kit, data: ['cantidad' => '1', 'por_que' => 'bajado_de_mas'])
        ->assertHasNoTableActionErrors();

    expect(elSaldoDe($kit, $estante))->toBe('1.0000');
});

it('🔴 el doble clic no sube dos veces', function (): void {
    ['kit' => $kit, 'estante' => $estante, 'existencia' => $existencia] = elLaboratoristaConUnKit();
    $clave = (string) Str::uuid();

    app(CorrectorDesdeExistencias::class)->subir($existencia, Decimal::de('2'), 'HABÍA MÁS EN EL ESTANTE', $clave);
    app(CorrectorDesdeExistencias::class)->subir($existencia->refresh(), Decimal::de('2'), 'HABÍA MÁS EN EL ESTANTE', $clave);

    expect(elSaldoDe($kit, $estante))->toBe('23.0000');
});

// ── Contar ────────────────────────────────────────────────────────────

it('🔴 en el laboratorio contar corrige al guardar, sin que nadie cierre nada', function (string $contadas, string $queda): void {
    ['kit' => $kit, 'estante' => $estante] = elLaboratoristaConUnKit();

    $modal = susExistencias()->mountTableAction('contar', $kit);
    $fila = array_key_first((array) $modal->get('mountedActions.0.data.lotes'));

    $modal->assertMountedActionModalSee('la existencia queda en lo que contaste')
        ->set("mountedActions.0.data.lotes.{$fila}.cantidad", $contadas)
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified($queda === '21.0000' ? 'Todo coincide' : 'Existencia corregida');

    expect(elSaldoDe($kit, $estante))->toBe($queda)
        ->and(Conteo::query()->count())->toBe(0)
        ->and(Ajuste::query()->where('tipo', TipoDeAjuste::Correccion->value)->count())->toBe($queda === '21.0000' ? 0 : 1);
})->with([
    'sobran'    => ['23', '23.0000'],
    'faltan'    => ['18', '18.0000'],
    'no hay'    => ['0', '0.0000'],
    'coinciden' => ['21', '21.0000'],
]);

it('🔴 mientras se escribe dice cuánto sobra o falta', function (): void {
    ['kit' => $kit] = elLaboratoristaConUnKit();

    $modal = susExistencias()->mountTableAction('contar', $kit);
    $fila = array_key_first((array) $modal->get('mountedActions.0.data.lotes'));

    $modal->set("mountedActions.0.data.lotes.{$fila}.cantidad", '210')
        ->assertMountedActionModalSee('El sistema dice 21: sobran 189.');
});

it('🔴 no le pide a nadie aunque pase el tope; los demás estantes sí', function (): void {
    config(['sihla.inventario.tope_ajuste_sin_autorizacion' => '100.00']);
    ['kit' => $kit, 'estante' => $estante, 'existencia' => $existencia] = elLaboratoristaConUnKit();
    CostoPromedio::query()->updateOrCreate(
        ['item_id' => $kit->id, 'almacen_id' => $estante->id],
        ['costo_unitario' => '90.000000', 'cantidad_base' => '21.0000'],
    );

    app(CorrectorDesdeExistencias::class)->subir($existencia, Decimal::de('10'), 'HABÍA MÁS EN EL ESTANTE');
    expect(elSaldoDe($kit, $estante))->toBe('31.0000');

    /* Si el hospital apaga la regla, vuelve la de todos. */
    config(['sihla.inventario.laboratorio_controla_su_estante' => false]);

    expect(fn () => app(CorrectorDesdeExistencias::class)->subir($existencia->refresh(), Decimal::de('10'), 'HABÍA MÁS EN EL ESTANTE'))
        ->toThrow(AjusteException::class)
        ->and(elSaldoDe($kit, $estante))->toBe('31.0000');
});

it('🔴 en farmacia contar sigue esperando a que otro cierre, y no se salta por el servicio', function (): void {
    actingAsAdmin();
    $farmacia = Almacen::factory()->create();
    $item = unMedicamentoDeStockInfinito(false);
    recibirParaElStockInfinito($item, $farmacia, '10');
    $lote = Lote::query()->where('item_id', $item->id)->sole();

    expect(fn () => app(CorrectorDesdeExistencias::class)->dejarEnLoContado($item, $farmacia, [
        ['lote' => $lote, 'cantidad' => Decimal::de('50')],
    ]))->toThrow(AjusteException::class, 'lo cierra otra persona');

    expect(elSaldoDe($item, $farmacia))->toBe('10.0000');
});

// ── Lo que ya estaba contado y sin cerrar ─────────────────────────────

it('🔴 lo contado antes y sin cerrar no se corrige dos veces', function (): void {
    ['kit' => $kit, 'estante' => $estante, 'existencia' => $existencia] = elLaboratoristaConUnKit();
    $lote = Lote::query()->findOrFail($existencia->lote_id);

    /* Como se contaba hasta ayer: queda abierto, con −3 esperando. */
    foreach ([1, 2] as $vez) {
        app(ContadorDesdeExistencias::class)->contar($kit, $estante, [
            ['lote' => $lote, 'cantidad' => Decimal::de('18'), 'envio' => (string) Str::uuid()],
        ]);
    }

    /* Subirlo a mano sumaría aparte: manda a «Contar». */
    expect(fn () => app(CorrectorDesdeExistencias::class)->subir($existencia, Decimal::de('1'), 'HABÍA MÁS EN EL ESTANTE'))
        ->toThrow(AjusteException::class, 'Usá «Contar»');

    app(CorrectorDesdeExistencias::class)->dejarEnLoContado($kit, $estante, [['lote' => $lote, 'cantidad' => Decimal::de('18')]]);
    expect(elSaldoDe($kit, $estante))->toBe('18.0000');

    /* Otro cierra aquel conteo: ya no hay nada que corregir. */
    actingAsAdmin();
    $conteo = Conteo::query()->sole();
    app(CerradorDeConteo::class)->cerrar($conteo);

    expect($conteo->refresh()->estado)->toBe(EstadoConteo::Cerrado)
        ->and(elSaldoDe($kit, $estante))->toBe('18.0000');
});
