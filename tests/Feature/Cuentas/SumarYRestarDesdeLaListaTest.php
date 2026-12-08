<?php

declare(strict_types=1);

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\EstadoCargo;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoItem;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Filament\Pages\CuentasAbiertas;
use App\Models\Cargo;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Item;
use App\Models\Tarifario;
use App\Models\User;
use App\Services\RegistradorDeCargo;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| El − y el + de la lista (7-dic-2026)
|--------------------------------------------------------------------------
|
| Dirección: «si ya se cargó un producto, que no lo carguen otra vez: que
| le sumen o resten desde la lista». El + carga uno más igual a la última
| entrega; el − la anula y la vuelve a cargar con uno menos, al mismo
| precio. Nada se borra.
|
| ⚠️ Ayudantes con nombre propio (`--parallel`).
*/

function quienSumaDesdeLaLista(): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('Create:Cargo', 'web');

    /** @var User $usuario */
    $usuario = User::factory()->create(['is_active' => true]);
    $usuario->givePermissionTo('Create:Cargo');

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->actingAs($usuario);

    return $usuario;
}

/*
 * Un paciente de 40 años, de contado: sin descuento de ley, así el
 * importe es cantidad × precio y nada más.
 */
function unaCuentaDeContadoParaLaLista(): Cuenta
{
    return unaCuentaCon(Convenio::factory()->contado()->create(), edad: 40);
}

/*
 * Un examen exento de L 400 que no se almacena: el + y el − no dependen
 * de ningún estante.
 */
function unExamenParaLaLista(): Item
{
    $item = Item::factory()->create([
        'tipo'                      => TipoItem::Servicio,
        'regimen_isv'               => RegimenIsv::Exento,
        'categoria_legal_descuento' => CategoriaLegalDeDescuento::RadiologiaYLaboratorio,
        'se_almacena'               => false,
    ]);

    Tarifario::factory()->delItem($item)->a('400.0000')->create();

    return $item;
}

/**
 * @param numeric-string $cantidad
 */
function unaEntregaDeLaLista(Cuenta $cuenta, Item $item, string $cantidad): Cargo
{
    return app(RegistradorDeCargo::class)->registrar($cuenta, new LineaDeCargo(
        item: $item,
        cantidad: Decimal::de($cantidad),
        claveIdempotencia: (string) Str::uuid(),
    ))->firstOrFail();
}

it('🔴 el + carga uno mas igual y queda en el mismo renglon', function (): void {
    quienSumaDesdeLaLista();
    $cuenta = unaCuentaDeContadoParaLaLista();
    $examen = unExamenParaLaLista();
    $uno = unaEntregaDeLaLista($cuenta, $examen, '1');

    app(CuentasAbiertas::class)->sumarUno($uno->id);

    $renglones = $cuenta->refresh()->renglonesVivos();

    expect($renglones)->toHaveCount(1)
        ->and($renglones->first()?->cantidad->redondeado(0))->toBe('2')
        ->and($renglones->first()?->total->redondeado(2))->toBe('800.00')
        ->and($renglones->first()?->cuantasEntregas())->toBe(2);
})->note('Dirección, 7-dic-2026: «así no tiene que buscarlo cada vez que quiera agregarlo».');

it('🔴 el − deja la entrega de 3 en 2, al mismo precio, sin borrar la de 3', function (): void {
    quienSumaDesdeLaLista();
    $cuenta = unaCuentaDeContadoParaLaLista();
    $examen = unExamenParaLaLista();
    $tres = unaEntregaDeLaLista($cuenta, $examen, '3');

    app(CuentasAbiertas::class)->restarUno($tres->id);

    $renglon = $cuenta->refresh()->renglonesVivos()->first();

    expect($renglon?->cantidad->redondeado(0))->toBe('2')
        ->and($renglon?->total->redondeado(2))->toBe('800.00')
        ->and($renglon?->precioUnitario)->toBe($tres->precio_unitario)
        ->and($tres->refresh()->estado)->toBe(EstadoCargo::Anulado);
})->note('El cargo es append-only: la entrega de 3 queda anulada con su reversa y nace una de 2.');

it('en una entrega de uno, el − es la ✕: la quita', function (): void {
    quienSumaDesdeLaLista();
    $cuenta = unaCuentaDeContadoParaLaLista();
    $uno = unaEntregaDeLaLista($cuenta, unExamenParaLaLista(), '1');

    app(CuentasAbiertas::class)->restarUno($uno->id);

    expect($uno->refresh()->estado)->toBe(EstadoCargo::Anulado)
        ->and($cuenta->refresh()->renglonesVivos())->toBeEmpty();
});

it('🔴 si la entrega la puso otra persona, el − pide el porque y resta cuando se escribe', function (): void {
    quienSumaDesdeLaLista();
    $cuenta = unaCuentaDeContadoParaLaLista();
    $tres = unaEntregaDeLaLista($cuenta, unExamenParaLaLista(), '3');

    quienSumaDesdeLaLista();
    $pantalla = app(CuentasAbiertas::class);
    $pantalla->restarUno($tres->id);

    expect($pantalla->cargoAQuitar)->toBe($tres->id)
        ->and($pantalla->restarConMotivo)->toBeTrue()
        ->and($tres->refresh()->estado)->toBe(EstadoCargo::Pendiente);

    $pantalla->motivoDeQuitar = 'SE CARGO UNA DE MAS POR ERROR';
    $pantalla->quitarConMotivo();

    expect($cuenta->refresh()->renglonesVivos()->first()?->cantidad->redondeado(0))->toBe('2')
        ->and($pantalla->cargoAQuitar)->toBeNull()
        ->and($pantalla->restarConMotivo)->toBeFalse();
})->note('Igual que la ✕: quien la puso merece saber por qué se le restó.');
