<?php

declare(strict_types=1);

use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoServicio;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LoteContado;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\Servicio;
use App\Services\CargadorDeInventarioInicial;
use App\Services\ExistenciasDelLaboratorio;

/*
|--------------------------------------------------------------------------
| Laboratorio en vivo (21-dic-2026)
|--------------------------------------------------------------------------
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

function elEstanteEnVivo(): Almacen
{
    $servicio = Servicio::factory()->de(TipoServicio::Laboratorio)->create();

    return Almacen::factory()->de(TipoAlmacen::StockDeServicio)->create([
        'sede_id'     => $servicio->sede_id,
        'servicio_id' => $servicio->id,
        'nombre'      => 'LABORATORIO',
    ]);
}

function unProductoEnVivo(string $nombre, bool $infinito): Item
{
    $item = unMedicamentoDeStockInfinito($infinito);
    $item->nombre = $nombre;
    $item->manejan_inventario = ['laboratorio'];
    $item->save();

    return $item;
}

it('lo contado sale con su cantidad, lo vacío en cero y lo infinito sin contar', function (): void {
    actingAsAdmin();

    $estante = elEstanteEnVivo();
    $tubos = unProductoEnVivo('TUBO MORADO', true);
    unProductoEnVivo('TUBO ROJO', false);
    unProductoEnVivo('KIT GLUCOSA', true);

    app(CargadorDeInventarioInicial::class)->cargar($tubos, $estante, [
        new LoteContado(item: $tubos, numero: 'T-1', cantidad: Decimal::de('80'), vencimiento: now()->addYear()),
    ]);

    $filas = collect(app(ExistenciasDelLaboratorio::class)->filas())->keyBy('nombre');

    expect($filas['TUBO MORADO']['estado'])->toBe('bien')
        ->and($filas['TUBO MORADO']['cantidad'])->toBe('80')
        ->and($filas['TUBO ROJO']['estado'])->toBe('cero')
        ->and($filas['KIT GLUCOSA']['estado'])->toBe('sin_contar')
        ->and($filas['KIT GLUCOSA']['cantidad'])->toBeNull();
});

it('lo que está por vencer va antes que lo que está bien', function (): void {
    actingAsAdmin();

    $estante = elEstanteEnVivo();
    $bueno = unProductoEnVivo('A BUENO', true);
    $pronto = unProductoEnVivo('Z PRONTO', true);

    app(CargadorDeInventarioInicial::class)->cargar($bueno, $estante, [
        new LoteContado(item: $bueno, numero: 'B-1', cantidad: Decimal::de('10'), vencimiento: now()->addYear()),
    ]);
    app(CargadorDeInventarioInicial::class)->cargar($pronto, $estante, [
        new LoteContado(item: $pronto, numero: 'P-1', cantidad: Decimal::de('10'), vencimiento: now()->addDays(10)),
    ]);

    $filas = app(ExistenciasDelLaboratorio::class)->filas();

    expect($filas[0]['nombre'])->toBe('Z PRONTO')
        ->and($filas[0]['estado'])->toBe('por_vencer')
        ->and($filas[1]['estado'])->toBe('bien');
});
