<?php

declare(strict_types=1);

use App\Domain\Enums\TipoDeAjuste;
use App\Domain\Enums\TipoMovimiento;
use App\Domain\Exceptions\AjusteException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LoteContado;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\Lote;
use App\Models\MovimientoKardex;
use App\Services\CargadorDeInventarioInicial;
use App\Services\ConsultorDeExistencias;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| El stock inicial (21-dic-2026)
|--------------------------------------------------------------------------
|
| Mauricio: «debe haber dónde registremos el stock inicial, ya que no se
| ingresará desde mercadería». Entra como ajuste de «Inventario inicial»,
| una sola vez por producto y almacén.
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

function elCargadorInicial(): CargadorDeInventarioInicial
{
    return app(CargadorDeInventarioInicial::class);
}

/**
 * @param numeric-string $cantidad
 */
function unLoteContado(Item $item, string $numero, string $cantidad, ?string $apertura = null): LoteContado
{
    return new LoteContado(
        item: $item,
        numero: $numero,
        cantidad: Decimal::de($cantidad),
        vencimiento: now()->addYear(),
        apertura: $apertura === null ? null : CarbonImmutable::parse($apertura),
    );
}

it('🔴 carga lo que hay lote por lote, y un producto en infinito pasa a stock real', function (): void {
    actingAsAdmin();

    $estante = Almacen::factory()->create();
    $tubo = unMedicamentoDeStockInfinito();

    $ajuste = elCargadorInicial()->cargar($tubo, $estante, [
        unLoteContado($tubo, 'a-1', '60', now()->subDays(2)->toDateString()),
        unLoteContado($tubo, 'B-2', '40'),
    ], claveIdempotencia: (string) Str::uuid());

    expect($ajuste->tipo)->toBe(TipoDeAjuste::InventarioInicial)
        ->and($tubo->fresh()?->tieneStockInfinito())->toBeFalse()
        ->and(app(ConsultorDeExistencias::class)->totalEn($tubo, $estante)->redondeado(4))->toBe('100.0000')
        ->and(Lote::query()->where('item_id', $tubo->id)->where('numero', 'A-1')->value('fecha_apertura'))->not->toBeNull()
        ->and(MovimientoKardex::query()->where('item_id', $tubo->id)->where('almacen_id', $estante->id)
            ->where('tipo', TipoMovimiento::AjustePositivo->value)->count())->toBe(2);
});

it('🔴 se carga una sola vez por producto y almacén', function (): void {
    actingAsAdmin();

    $estante = Almacen::factory()->create();
    $tubo = unMedicamentoDeStockInfinito();

    elCargadorInicial()->cargar($tubo, $estante, [unLoteContado($tubo, 'A-1', '10')]);

    expect(fn () => elCargadorInicial()->cargar($tubo, $estante, [unLoteContado($tubo, 'A-1', '10')]))
        ->toThrow(AjusteException::class, 'ya se cargó');

    expect(elSaldoDe($tubo, $estante))->toBe('10.0000');
})->note('Si no, sería la puerta para sumar existencia sin papel: lo que llega va por recepción y lo que no cuadra, por conteo (§9.G4).');

it('🔴 lo que ya recibió mercadería no se carga como inicial', function (): void {
    actingAsAdmin();

    $estante = Almacen::factory()->create();
    $tubo = unMedicamentoDeStockInfinito(false);
    recibirParaElStockInfinito($tubo, $estante, '5');

    expect(fn () => elCargadorInicial()->cargar($tubo, $estante, [unLoteContado($tubo, 'C-3', '10')]))
        ->toThrow(AjusteException::class, 'ya tuvo entradas');

    expect(elSaldoDe($tubo, $estante))->toBe('5.0000');
});

it('el mismo formulario enviado dos veces carga una sola vez', function (): void {
    actingAsAdmin();

    $estante = Almacen::factory()->create();
    $tubo = unMedicamentoDeStockInfinito();

    $clave = (string) Str::uuid();

    $uno = elCargadorInicial()->cargar($tubo, $estante, [unLoteContado($tubo, 'A-1', '10')], claveIdempotencia: $clave);
    $otro = elCargadorInicial()->cargar($tubo, $estante, [unLoteContado($tubo, 'A-1', '10')], claveIdempotencia: $clave);

    expect($otro->id)->toBe($uno->id)
        ->and(elSaldoDe($tubo, $estante))->toBe('10.0000');
});

it('la apertura no puede estar en el futuro ni ir sin lote', function (): void {
    $tubo = unMedicamentoDeStockInfinito();

    expect(fn () => unLoteContado($tubo, 'A-1', '10', now()->addDay()->toDateString()))
        ->toThrow(AjusteException::class, 'futuro');

    expect(fn () => new LoteContado(item: $tubo, numero: null, cantidad: Decimal::de('5'), apertura: now()))
        ->toThrow(AjusteException::class);
});
