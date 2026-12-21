<?php

declare(strict_types=1);

use App\Domain\Enums\AlcanceDeConteo;
use App\Domain\Enums\EstadoConteo;
use App\Domain\Enums\MotivoDeAjuste;
use App\Domain\Enums\TipoDeAjuste;
use App\Domain\Exceptions\AjusteException;
use App\Domain\ValueObjects\Decimal;
use App\Models\Almacen;
use App\Models\Conteo;
use App\Models\Existencia;
use App\Models\Item;
use App\Models\Lote;
use App\Services\ContadorDesdeExistencias;
use App\Services\DescargadorDeExistencias;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Contar y bajar desde Existencias (21-dic-2026)
|--------------------------------------------------------------------------
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

/**
 * @return array{0: Item, 1: Almacen, 2: Existencia}
 */
function unEstanteConDiez(): array
{
    actingAsAdmin();

    $almacen = Almacen::factory()->create();
    $item = unMedicamentoDeStockInfinito(false);
    recibirParaElStockInfinito($item, $almacen, '10');

    return [$item, $almacen, Existencia::query()->where('item_id', $item->id)->firstOrFail()];
}

it('bajar resta del lote elegido y cae en el reporte de su motivo', function (): void {
    [$item, $almacen, $existencia] = unEstanteConDiez();

    $ajuste = app(DescargadorDeExistencias::class)->bajar(
        $existencia,
        MotivoDeAjuste::Rotura,
        Decimal::de('3'),
        'SE CAYÓ LA CAJA',
        (string) Str::uuid(),
    );

    expect($ajuste->tipo)->toBe(TipoDeAjuste::Merma)
        ->and(elSaldoDe($item, $almacen))->toBe('7.0000');
});

it('una rotura sin decir qué pasó no se baja', function (): void {
    [, , $existencia] = unEstanteConDiez();

    expect(fn () => app(DescargadorDeExistencias::class)->bajar($existencia, MotivoDeAjuste::Rotura, Decimal::de('1')))
        ->toThrow(AjusteException::class, 'qué pasó');
});

it('no se baja más de lo que hay en el lote', function (): void {
    [$item, $almacen, $existencia] = unEstanteConDiez();

    expect(fn () => app(DescargadorDeExistencias::class)->bajar($existencia, MotivoDeAjuste::Vencido, Decimal::de('11')))
        ->toThrow(AjusteException::class, 'hay 10.00');

    expect(elSaldoDe($item, $almacen))->toBe('10.0000');
});

it('🔴 contar no corrige la existencia: queda en el conteo físico para que otro lo cierre', function (): void {
    [$item, $almacen, $existencia] = unEstanteConDiez();
    $lote = Lote::query()->findOrFail($existencia->lote_id);

    $lineas = app(ContadorDesdeExistencias::class)->contar($item, $almacen, [
        ['lote' => $lote, 'cantidad' => Decimal::de('8'), 'envio' => (string) Str::uuid()],
    ]);

    $conteo = Conteo::query()->where('almacen_id', $almacen->id)->sole();

    expect($conteo->estado)->toBe(EstadoConteo::Abierto)
        ->and($conteo->alcance)->toBe(AlcanceDeConteo::Parcial)
        ->and($lineas[0]->cantidad_contada)->not->toBeNull()
        ->and(Decimal::de((string) $lineas[0]->cantidad_contada)->redondeado(0))->toBe('8')
        ->and(elSaldoDe($item, $almacen))->toBe('10.0000');

    app(ContadorDesdeExistencias::class)->contar($item, $almacen, [
        ['lote' => $lote, 'cantidad' => Decimal::de('8'), 'envio' => (string) Str::uuid()],
    ]);

    expect(Conteo::query()->where('almacen_id', $almacen->id)->count())->toBe(1);
})->note('Si quien cuenta también corrigiera, el conteo dejaría de controlar: sería editar la existencia para que cuadre (§9.G4).');
