<?php

declare(strict_types=1);

use App\Domain\Enums\AlcanceDeConteo;
use App\Domain\Enums\EstadoConteo;
use App\Domain\Enums\MotivoDeAjuste;
use App\Domain\Enums\TipoDeAjuste;
use App\Domain\Exceptions\AjusteException;
use App\Domain\ValueObjects\Decimal;
use App\Models\Ajuste;
use App\Models\AjusteLinea;
use App\Models\Almacen;
use App\Models\Conteo;
use App\Models\Existencia;
use App\Models\Item;
use App\Models\Lote;
use App\Services\ContadorDesdeExistencias;
use App\Services\DescargadorDeExistencias;
use App\Services\DeshacedorDeBaja;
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

it('🔴 una baja de más se deshace con una corrección, una sola vez, y quedan las dos', function (): void {
    [$item, $almacen, $existencia] = unEstanteConDiez();

    $baja = app(DescargadorDeExistencias::class)->bajar($existencia, MotivoDeAjuste::Rotura, Decimal::de('2'), 'SE CAYÓ LA CAJA');
    $linea = AjusteLinea::query()->where('ajuste_id', $baja->id)->sole();

    $correccion = app(DeshacedorDeBaja::class)->deshacer($linea, Decimal::de('1'), 'ERA UNO, NO DOS');

    expect($correccion->tipo)->toBe(TipoDeAjuste::Correccion)
        ->and($correccion->referencia)->toBe(DeshacedorDeBaja::referencia($linea))
        ->and(elSaldoDe($item, $almacen))->toBe('9.0000')
        ->and(Ajuste::query()->whereKey($baja->id)->exists())->toBeTrue();

    expect(fn () => app(DeshacedorDeBaja::class)->deshacer($linea, Decimal::de('1'), 'OTRA VEZ LO MISMO'))
        ->toThrow(AjusteException::class, 'ya se deshizo');
})->note('El kardex no se edita (§9.0.3): la baja queda, y la corrección dice a cuál deshace y por qué.');

it('una baja ajena no la deshace cualquiera', function (): void {
    [, , $existencia] = unEstanteConDiez();

    $baja = app(DescargadorDeExistencias::class)->bajar($existencia, MotivoDeAjuste::Rotura, Decimal::de('2'), 'SE CAYÓ LA CAJA');
    $linea = AjusteLinea::query()->where('ajuste_id', $baja->id)->sole();

    actingAsAdmin();

    expect(fn () => app(DeshacedorDeBaja::class)->deshacer($linea, Decimal::de('2'), 'NO FUE ASÍ LA COSA'))
        ->toThrow(AjusteException::class, 'quien la hizo');
});

it('no se devuelve más de lo que se bajó', function (): void {
    [, , $existencia] = unEstanteConDiez();

    $baja = app(DescargadorDeExistencias::class)->bajar($existencia, MotivoDeAjuste::Rotura, Decimal::de('2'), 'SE CAYÓ LA CAJA');
    $linea = AjusteLinea::query()->where('ajuste_id', $baja->id)->sole();

    expect(fn () => app(DeshacedorDeBaja::class)->deshacer($linea, Decimal::de('3'), 'ERAN TRES SEGURO'))
        ->toThrow(AjusteException::class, 'salieron 2.00');
});
