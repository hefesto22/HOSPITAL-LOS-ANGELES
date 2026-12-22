<?php

declare(strict_types=1);

use App\Models\Convenio;
use App\Models\Factura;
use App\Models\Item;
use App\Models\RangoCai;
use App\Models\Sede;
use App\Models\Tarifario;
use App\Models\User;
use Database\Seeders\FacturasDePruebaSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/*
 * Las facturas de prueba del 3 al 5 de diciembre de 2026. Lo que importa:
 * que salgan con esa fecha, que se puedan corregir, que correrlo dos veces
 * no duplique, y que en producción o con un CAI real no emita nada.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-22 10:00:00');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->seed(RoleSeeder::class);

    $sede = Sede::factory()->create(['codigo' => 'HLA']);
    User::factory()->create(['is_active' => true, 'sede_id' => $sede->id])->assignRole('super_admin');

    if (! Convenio::query()->where('codigo', Convenio::CODIGO_CONTADO)->exists()) {
        Convenio::factory()->contado()->create(['codigo' => Convenio::CODIGO_CONTADO]);
    }

    $pagadores = [null];

    foreach (['MILITAR', 'PALIG'] as $codigo) {
        $convenio = unSeguroQueCubre('1.0000');
        $convenio->update(['codigo' => $codigo]);
        $pagadores[] = $convenio->id;
    }

    foreach (range(1, 8) as $n) {
        $item = unServicioDe((string) (100 * $n).'.0000');

        foreach (array_filter($pagadores) as $pagador) {
            Tarifario::factory()->delItem($item)->a((string) (90 * $n).'.0000')->create(['convenio_id' => $pagador]);
        }
    }

    Item::query()->update(['vigencia_desde' => '2026-01-01']);
    DB::table('tarifarios')->update(['vigencia_desde' => '2026-01-01']);
});

it('🔴 deja nueve facturas del 3 al 5 de diciembre, y las de seguro se pueden editar', function (): void {
    $this->seed(FacturasDePruebaSeeder::class);

    $facturas = Factura::query()->deTodasLasSedes()->orderBy('id')->get();

    expect($facturas)->toHaveCount(9)
        ->and($facturas->countBy(fn (Factura $factura): string => $factura->fecha_operacion->format('d/m'))->all())
        ->toBe(['03/12' => 3, '04/12' => 3, '05/12' => 3])
        ->and($facturas->pluck('emitida_en')->map->format('H:i')->first())->toBe('09:20')
        ->and($facturas->every(fn (Factura $factura): bool => (float) $factura->total > 0))->toBeTrue()
        ->and($facturas->contains(fn (Factura $factura): bool => (float) $factura->descuento_comercial > 0))->toBeTrue()
        ->and(DB::table('turnos_de_caja')->where('estado', 'abierto')->count())->toBe(0)
        /* El reloj vuelve a su lugar. */
        ->and(now()->format('d/m/Y'))->toBe('22/12/2026')
        ->and($facturas->filter(fn (Factura $factura): bool => $factura->esDeSeguro() && $factura->sePuedeAnular()))->toHaveCount(6);

    /* Otra vez: no duplica a nadie. */
    $this->seed(FacturasDePruebaSeeder::class);
    expect(Factura::query()->deTodasLasSedes()->count())->toBe(9);
});

it('🔴 con un CAI que no es el de prueba no emite nada', function (): void {
    RangoCai::factory()->create(['sede_id' => Sede::query()->where('codigo', 'HLA')->firstOrFail()->id]);

    $this->seed(FacturasDePruebaSeeder::class);

    expect(Factura::query()->deTodasLasSedes()->count())->toBe(0);
});

it('🔴 en produccion no hace nada', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    app(FacturasDePruebaSeeder::class)->run();

    expect(Factura::query()->deTodasLasSedes()->count())->toBe(0);
});
