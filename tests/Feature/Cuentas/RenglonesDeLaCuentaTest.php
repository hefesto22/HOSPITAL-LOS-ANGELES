<?php

declare(strict_types=1);

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\TipoItem;
use App\Domain\ValueObjects\RenglonDeCuenta;
use App\Models\Cargo;
use App\Models\Cuenta;
use App\Models\Item;
use App\Models\User;

/**
 * CÓMO SE LEE LA CUENTA MIENTRAS SE ARMA.
 *
 * ─────────────────────────────────────────────────────────────────────
 * DIEZ Y CINCO SON QUINCE, LOS DÉ QUIEN LOS DÉ
 * ─────────────────────────────────────────────────────────────────────
 *
 * Enfermería entrega cuando toca, no una sola vez. Una cuenta con doce
 * renglones de ACETAMINOFEN no se puede revisar, y esa pantalla existe
 * para revisarse. Desde el 7-dic-2026 tampoco se separa por persona: el
 * turno A y el turno B suman en el mismo renglón, y quién dio qué queda
 * en la bitácora de la cuenta.
 *
 * ⚠️ Nada de esto toca la base. Los cargos siguen siendo uno por entrega,
 * cada uno con su movimiento de kardex y su lote. Se agrupa AL LEER.
 */
function unaCuentaConCargos(): Cuenta
{
    return Cuenta::factory()->create();
}

/**
 * @param numeric-string $cantidad
 */
function entrega(Cuenta $cuenta, User $quien, string $cantidad, string $texto = 'ACETAMINOFEN JARABE'): Cargo
{
    return Cargo::factory()->enLaCuenta($cuenta)->create([
        'texto'      => $texto,
        'cantidad'   => $cantidad,
        'created_by' => $quien->id,
    ]);
}

it('🔴 dos entregas de la misma persona son un solo renglon', function (): void {
    $cuenta = unaCuentaConCargos();
    $turnoA = User::factory()->create();

    entrega($cuenta, $turnoA, '10.0000');
    entrega($cuenta, $turnoA, '5.0000');

    $renglones = $cuenta->renglonesVivos();

    expect($renglones)->toHaveCount(1)
        ->and($renglones->first()?->cantidad->redondeado(0))->toBe('15')
        ->and($renglones->first()?->cuantasEntregas())->toBe(2);
})->note('🔴 Los dos cargos siguen existiendo en la base, cada uno con su hora y su lote. Fusionarlos de verdad rompería el kardex append-only y borraría de qué lote salió cada mililitro: los 10 pueden venir de un lote y los 5 del siguiente.');

it('🔴 lo que dan dos personas es un solo renglon, y nombra a las dos', function (): void {
    $cuenta = unaCuentaConCargos();
    $turnoA = User::factory()->create(['name' => 'ENFERMERA TURNO A']);
    $turnoB = User::factory()->create(['name' => 'ENFERMERA TURNO B']);

    entrega($cuenta, $turnoA, '10.0000');
    entrega($cuenta, $turnoA, '5.0000');
    entrega($cuenta, $turnoB, '20.0000');

    $renglones = $cuenta->renglonesVivos();

    expect($renglones)->toHaveCount(1)
        ->and($renglones->first()?->cantidad->redondeado(0))->toBe('35')
        ->and($renglones->first()?->cuantasEntregas())->toBe(3)
        ->and($renglones->first()?->quien)->toBe('ENFERMERA TURNO A y ENFERMERA TURNO B')
        ->and($renglones->first()?->quienPusoLaUltima())->toBe('ENFERMERA TURNO B')
        ->and($cuenta->laCargaMasDeUno())->toBeTrue();
})->note('Dirección, 7-dic-2026: «si lo agregan dos personas distintas crea una nueva línea y eso no debe pasar; eso queda en la bitácora». Antes el turno B abría renglón de 20.');

it('con una sola persona no hace falta decir quien cargo', function (): void {
    $cuenta = unaCuentaConCargos();
    $quien = User::factory()->create();

    entrega($cuenta, $quien, '10.0000');

    expect($cuenta->laCargaMasDeUno())->toBeFalse();
})->note('El nombre solo se imprime cuando hay más de uno. Repetido en cada renglón no informa nada y un rótulo que está siempre se vuelve decorado.');

it('dos productos distintos no se mezclan aunque los cargue la misma persona', function (): void {
    $cuenta = unaCuentaConCargos();
    $quien = User::factory()->create();

    entrega($cuenta, $quien, '10.0000', 'ACETAMINOFEN JARABE · lote LOTE-1');
    entrega($cuenta, $quien, '10.0000', 'ACETAMINOFEN JARABE · lote LOTE-2');

    expect($cuenta->renglonesVivos())->toHaveCount(2);
})->note('El texto ya trae el lote, así que la llave lo separa sola. Dos lotes en un renglón dirían que salieron del mismo frasco.');

it('🔴 la ultima entrega es la que quita la equis', function (): void {
    $cuenta = unaCuentaConCargos();
    $quien = User::factory()->create();

    entrega($cuenta, $quien, '10.0000');
    $ultima = entrega($cuenta, $quien, '5.0000');

    $renglon = $cuenta->renglonesVivos()->first();

    expect($renglon?->ultimaEntrega()?->id)->toBe($ultima->id)
        ->and($renglon?->sePuedeQuitar())->toBeTrue();
})->note('🔴 Este es el test que faltaba: `ultimaEntrega()` usaba `end()`, que mueve el puntero interno del arreglo —o sea que lo MODIFICA— y `entregas` es readonly. PHP lo rechazaba en tiempo de ejecución al abrir la cuenta, y ni `php -l` ni PHPStan lo veían.');

it('un renglon sin entregas no revienta', function (): void {
    $cuenta = unaCuentaConCargos();

    expect($cuenta->renglonesVivos())->toBeEmpty();
})->note('La cuenta recién abierta pasa por el mismo camino que la que tiene veinte líneas.');

it('🔴 cada area ve la equis solo en lo que ella carga', function (): void {
    $cuenta = unaCuentaConCargos();
    $caja = User::factory()->create();

    $examen = Item::factory()->de(TipoItem::EstudioLaboratorio, CategoriaLegalDeDescuento::RadiologiaYLaboratorio)->create();
    $consulta = Item::factory()->de(TipoItem::Honorario, CategoriaLegalDeDescuento::ConsultaEspecializada)->create();

    Cargo::factory()->enLaCuenta($cuenta)->create(['item_id' => $examen->id, 'texto' => 'ACIDO URICO', 'created_by' => $caja->id]);
    Cargo::factory()->enLaCuenta($cuenta)->create(['item_id' => $consulta->id, 'texto' => 'CONSULTA EXTERNA', 'created_by' => $caja->id]);

    $renglones = $cuenta->renglonesVivos()->keyBy(fn (RenglonDeCuenta $renglon): string => $renglon->texto);
    $soloLaboratorio = ['estudio_laboratorio'];

    expect($renglones['ACIDO URICO']->esDeLosTipos($soloLaboratorio))->toBeTrue()
        ->and($renglones['CONSULTA EXTERNA']->esDeLosTipos($soloLaboratorio))->toBeFalse()
        ->and($renglones['CONSULTA EXTERNA']->esDeLosTipos(null))->toBeTrue();
})->note('Mauricio, 21-oct-2026: laboratorio veía la ✕ en el honorario y en la tableta que había puesto caja, y al apretarla le salía «Esa línea es de otra área». El servidor ya lo rechazaba; ahora la ✕ ni se dibuja. `null` es un rol sin restricción, como caja.');

it('🔴 la cuenta se lee en orden alfabetico, sin tildes y con los numeros en orden', function (): void {
    $cuenta = unaCuentaConCargos();
    $quien = User::factory()->create();

    entrega($cuenta, $quien, '1.0000', 'SUERO FISIOLOGICO');
    entrega($cuenta, $quien, '1.0000', 'JERINGA 10CC');
    entrega($cuenta, $quien, '1.0000', 'ÁCIDO TRANEXAMICO');
    entrega($cuenta, $quien, '1.0000', 'JERINGA 3CC');

    expect($cuenta->renglonesVivos()->map(fn (RenglonDeCuenta $renglon): string => $renglon->texto)->all())
        ->toBe(['ÁCIDO TRANEXAMICO', 'JERINGA 3CC', 'JERINGA 10CC', 'SUERO FISIOLOGICO']);
})->note('Dirección, 7-dic-2026: «que se listen en orden alfabético, en la lista y al imprimir».');

it('🔴 en una cuenta larga aparece todo lo que se cobra, tambien lo ultimo', function (): void {
    $cuenta = unaCuentaConCargos();
    $turno = User::factory()->create();

    foreach (range(1, 230) as $numero) {
        entrega($cuenta, $turno, '1.0000', 'PRODUCTO '.str_pad((string) $numero, 3, '0', STR_PAD_LEFT));
    }

    /* Lo que pasó en la cuenta 178: el cargo 231 sumaba y no se veía. */
    entrega($cuenta, $turno, '1.0000', 'TEGADERM MEDIANO CON APOSITO');
    entrega($cuenta, $turno, '1.0000', 'TEGADERM MEDIANO CON APOSITO');

    $renglones = $cuenta->renglonesVivos();
    $tegaderm = $renglones->first(fn (RenglonDeCuenta $renglon): bool => $renglon->texto === 'TEGADERM MEDIANO CON APOSITO');

    expect($renglones)->toHaveCount(231)
        ->and($tegaderm?->cantidad->redondeado(0))->toBe('2')
        ->and($renglones->sum(fn (RenglonDeCuenta $renglon): int => $renglon->cuantasEntregas()))->toBe(232);
})->note('La lista leía los primeros 200 cargos. Un tope callado en el documento que se revisa antes de cobrar hace que lo mismo se agregue tres veces.');
