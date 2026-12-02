<?php

declare(strict_types=1);

use App\Domain\Enums\TipoAlmacen;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\PrecioNoFijableException;
use App\Domain\ValueObjects\Decimal;
use App\Filament\Resources\Items\Schemas\FormasDeVenta;
use App\Filament\Resources\Productos\Pages\CreateProducto;
use App\Filament\Resources\Productos\Pages\EditProducto;
use App\Models\Almacen;
use App\Models\CategoriaItem;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\MargenObjetivo;
use App\Models\PrecioMinimo;
use App\Models\Tarifario;
use App\Models\UbicacionDeProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Services\BuscadorDeProductosParecidos;
use App\Services\CambiadorDePrecioDesdeLaFicha;
use App\Services\PreciosDesdeLosMinimos;
use App\Services\RegistradorDeProducto;
use App\Services\ResumenDePrecios;
use Database\Seeders\CategoriasDelCatalogoSeeder;
use Database\Seeders\DescuentosLegalesSeeder;
use Database\Seeders\UnidadesSeeder;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| El alta de un producto, rápida y con precio (2-dic-2026)
|--------------------------------------------------------------------------
|
| Mauricio: «que registrar un producto sea más sencillo, profesional y
| rápido». El producto nace con el mínimo de cada forma —lo que paga la
| cuarta edad—, «Guardar y registrar otro» deja listo el siguiente, y
| «Registrar uno parecido» copia todo menos el nombre.
|
| Los golden son los de la hoja del hospital: JERINGA 5CC a L 8.00 la
| unidad y L 297.00 la caja de 100 da lista L 13.50 y L 495.00 (mínimo
| ÷ 0.60, hacia arriba).
|
| ⚠️ Los ayudantes tienen nombres propios: con `--parallel` dos iguales en
| archivos distintos chocan (§9.M5).
*/

beforeEach(function (): void {
    test()->seed([
        CategoriasDelCatalogoSeeder::class,
        UnidadesSeeder::class,
        DescuentosLegalesSeeder::class,
    ]);

    MargenObjetivo::factory()->para(TipoItem::Insumo)->create([
        'recargo_envase' => '0.1000',
        'recargo_suelta' => '0.2500',
    ]);

    Almacen::factory()->de(TipoAlmacen::FarmaciaVenta)->create(['nombre' => 'FARMACIA']);

    config(['sihla.inventario.stock_infinito_al_crear' => true]);
});

function unidadDelAlta(string $codigo): Unidad
{
    $unidad = Unidad::query()->where('codigo', $codigo)->first();

    assert($unidad instanceof Unidad);

    return $unidad;
}

function categoriaDelAlta(string $codigo): CategoriaItem
{
    $categoria = CategoriaItem::query()->where('codigo', $codigo)->first();

    assert($categoria instanceof CategoriaItem);

    return $categoria;
}

/**
 * JERINGA 5CC como la registraría el alta: L 8.00 la unidad, L 297.00 la
 * caja de 100.
 */
function jeringaDelAlta(string $nombre = 'JERINGA 5CC'): Item
{
    return app(RegistradorDeProducto::class)->registrar(
        atributos: [
            'nombre'                 => $nombre,
            'tipo'                   => TipoItem::Insumo,
            'categoria_id'           => categoriaDelAlta('DES')->id,
            'unidad_dispensacion_id' => unidadDelAlta('UND')->id,
            'stock_infinito'         => true,
        ],
        formas: [[
            'unidad_id'                 => unidadDelAlta('CAJA')->id,
            'unidades_por_presentacion' => '100',
            'principal'                 => false,
            'minimo'                    => Decimal::de('297.00'),
        ]],
        sueltaPrincipal: false,
        minimoSuelto: Decimal::de('8.00'),
        lugares: null,
        motivo: 'PRECIO DEL ALTA DEL PRODUCTO',
    )['producto'];
}

/**
 * La lista de hoy de cada forma, por lo que trae: «1» es la suelta.
 *
 * @return array<string, string>
 */
function listasDelAlta(Item $item): array
{
    $listas = [];

    foreach (app(ResumenDePrecios::class)->de($item, null, now())['formas'] as $forma) {
        $listas[ItemPresentacion::sinCerosDeMas($forma['contenido'] ?? '1')] = $forma['lista']->valor();
    }

    return $listas;
}

/**
 * La clave de la fila de la suelta en el formulario: el repetidor le pone
 * un uuid al hidratar, así que se busca por la marca.
 *
 * @param Testable<covariant \Livewire\Component> $pagina
 */
function sueltaDelAlta(Testable $pagina): string
{
    $filas = $pagina->get('data.formas_de_venta');

    foreach (is_array($filas) ? $filas : [] as $clave => $fila) {
        if (is_array($fila) && ($fila['es_suelta'] ?? false) === true) {
            return (string) $clave;
        }
    }

    throw new RuntimeException('El formulario no trae la fila de la suelta.');
}

function cajeroDelAlta(): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    /** @var User $usuario */
    $usuario = User::factory()->create(['is_active' => true]);

    foreach (['ViewAny:Producto', 'View:Producto', 'Create:Producto', 'Update:Producto'] as $permiso) {
        $usuario->givePermissionTo(Permission::findOrCreate($permiso, 'web'));
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    test()->actingAs($usuario);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $usuario;
}

// ── Los recargos desde los mínimos ──────────────────────────────────────

it('🔴 de la suelta y la caja escritas sale el recargo de la suelta; la caja es el mínimo', function (): void {
    $recargos = app(PreciosDesdeLosMinimos::class)->recargos(
        Decimal::de('8.00'),
        [['trae' => Decimal::de('100'), 'minimo' => Decimal::de('297.00')]],
        0,
        'CAJA X 100 UND',
    );

    expect($recargos['minimo']->paraBase(2))->toBe('297.00')
        ->and($recargos['suelta']?->paraBase())->toBe('1.6936')
        ->and($recargos['envase'])->toBeNull();
})->note('8.00 ÷ 2.97 − 1 = 169.36 %: la suelta cuesta lo que escribió el hospital, no lo de «Márgenes y recargos».');

it('una principal en el medio: el blíster de 10 manda, la caja de 100 sale de él sin recargo', function (): void {
    $recargos = app(PreciosDesdeLosMinimos::class)->recargos(
        Decimal::de('4.00'),
        [
            ['trae' => Decimal::de('10'), 'minimo' => Decimal::de('30.00')],
            ['trae' => Decimal::de('100'), 'minimo' => Decimal::de('1.00')],
        ],
        0,
        'BLISTER X 10 TAB',
    );

    expect($recargos['minimo']->paraBase(2))->toBe('30.00')
        ->and($recargos['suelta']?->paraBase())->toBe('0.3333')
        ->and($recargos['envase'])->toBeNull();
})->note('El L 1.00 de la caja no cuenta: lo más grande que la principal no lleva mínimo propio.');

it('🔴 sin el mínimo de la principal no hay precio, y dice cuál falta', function (): void {
    app(PreciosDesdeLosMinimos::class)->recargos(
        Decimal::de('8.00'),
        [['trae' => Decimal::de('100'), 'minimo' => null]],
        0,
        'CAJA X 100 UND',
    );
})->throws(PrecioNoFijableException::class, 'Falta el precio de CAJA X 100 UND');

it('dos envases chicos que no guardan la proporción no se pueden guardar con un solo recargo', function (): void {
    app(PreciosDesdeLosMinimos::class)->recargos(
        Decimal::de('10.00'),
        [
            ['trae' => Decimal::de('10'), 'minimo' => Decimal::de('80.00')],
            ['trae' => Decimal::de('50'), 'minimo' => Decimal::de('300.00')],
            ['trae' => Decimal::de('100'), 'minimo' => Decimal::de('500.00')],
        ],
        2,
        'CAJA X 100 PAR',
    );
})->throws(PrecioNoFijableException::class, 'Los envases chicos no guardan la misma proporción');

// ── El alta, entera ─────────────────────────────────────────────────────

it('🔴 el producto nace con su precio, sus envases y dónde hay, en una sola vuelta', function (): void {
    $jeringa = jeringaDelAlta();

    $minimo = PrecioMinimo::query()->where('item_id', $jeringa->id)->first();

    expect($jeringa->codigo)->toStartWith('DES-')
        ->and(listasDelAlta($jeringa))->toEqual(['1' => '13.50', '100' => '495.00'])
        ->and($minimo?->recargo_suelta)->toBe('1.6936')
        ->and(UbicacionDeProducto::query()->abiertas()->where('item_id', $jeringa->id)->count())->toBe(1);
})->note('Por la misma puerta que «Cambiar el precio»: queda el mínimo guardado y los ajustes automáticos funcionan igual.');

it('🔴 sin el mínimo de la principal no se guarda nada', function (): void {
    $antes = Item::query()->count();

    expect(fn (): array => app(RegistradorDeProducto::class)->registrar(
        atributos: [
            'nombre'                 => 'JERINGA SIN PRECIO',
            'tipo'                   => TipoItem::Insumo,
            'categoria_id'           => categoriaDelAlta('DES')->id,
            'unidad_dispensacion_id' => unidadDelAlta('UND')->id,
        ],
        formas: [[
            'unidad_id'                 => unidadDelAlta('CAJA')->id,
            'unidades_por_presentacion' => '100',
            'principal'                 => false,
            'minimo'                    => null,
        ]],
        sueltaPrincipal: false,
        minimoSuelto: Decimal::de('8.00'),
        lugares: null,
        motivo: 'PRECIO DEL ALTA DEL PRODUCTO',
    ))->toThrow(PrecioNoFijableException::class);

    expect(Item::query()->count())->toBe($antes);
})->note('Todo o nada: un producto sin precio aparece en el buscador de la cuenta y se descubre con el paciente enfrente.');

it('lo mínimo de cada forma se recupera para proponérselo a uno parecido', function (): void {
    $minimos = app(PreciosDesdeLosMinimos::class)->minimosDe(jeringaDelAlta(), now());

    $caja = PreciosDesdeLosMinimos::clave(unidadDelAlta('CAJA')->id, Decimal::de('100'));

    expect($minimos['suelta']?->redondeado(2))->toBe('8.00')
        ->and($minimos['envases'][$caja]->redondeado(2))->toBe('297.00');
});

// ── El aviso de repetidos ───────────────────────────────────────────────

it('🔴 avisa el parecido con otra grafía, y no al que se está editando', function (): void {
    $existente = jeringaDelAlta('JERINGA DE 5CC');
    $buscador = app(BuscadorDeProductosParecidos::class);

    expect($buscador->para('jeringa 5cc')->pluck('nombre')->all())->toBe(['JERINGA DE 5CC'])
        ->and($buscador->para('JERINGA DE 5CC', $existente->id)->isEmpty())->toBeTrue()
        ->and($buscador->para('JE')->isEmpty())->toBeTrue()
        ->and(BuscadorDeProductosParecidos::mismoNombre($existente, ' jeringa  de 5cc '))->toBeTrue();
});

// ── La pantalla ─────────────────────────────────────────────────────────

it('🔴 la pantalla de alta guarda el producto con su precio y deja lo que se repite para el siguiente', function (): void {
    cajeroDelAlta();

    $des = categoriaDelAlta('DES');
    $und = unidadDelAlta('UND');

    /*
     * La fila de la suelta ya viene en el alta (con un uuid que pone el
     * repetidor): se le escribe el precio a ESA fila, y la caja se agrega.
     */
    $alta = Livewire::test(CreateProducto::class);
    $suelta = sueltaDelAlta($alta);

    $alta->fillForm([
        'tipo'                             => TipoItem::Insumo->value,
        'categoria_id'                     => $des->id,
        'nombre'                           => 'JERINGA 5CC',
        'unidad_dispensacion_id'           => $und->id,
        "formas_de_venta.{$suelta}.minimo" => '8.00',
        'formas_de_venta.caja'             => [
            'es_suelta'                 => false,
            'presentacion_id'           => null,
            'usada'                     => false,
            'principal'                 => false,
            'era'                       => null,
            'era_clave'                 => null,
            'minimo_era'                => null,
            'unidad_id'                 => unidadDelAlta('CAJA')->id,
            'unidades_por_presentacion' => '100',
            'minimo'                    => '297.00',
        ],
    ])
        ->call('createAnother')
        ->assertHasNoFormErrors()
        ->assertFormSet([
            'tipo'                   => TipoItem::Insumo->value,
            'categoria_id'           => $des->id,
            'unidad_dispensacion_id' => $und->id,
        ]);

    $jeringa = Item::query()->where('nombre', 'JERINGA 5CC')->first();

    expect($jeringa)->toBeInstanceOf(Item::class);

    assert($jeringa instanceof Item);

    expect(listasDelAlta($jeringa))->toEqual(['1' => '13.50', '100' => '495.00']);
})->note('Antes del 2-dic-2026 esta pantalla no guardaba ningún producto: pasaba por el alta de servicios, que exige un precio de lista escrito.');

it('🔴 «Registrar uno parecido» abre el alta con los envases y los precios del otro, sin su nombre', function (): void {
    cajeroDelAlta();

    $original = jeringaDelAlta();

    /*
     * En dos sentencias y no encadenado: `withQueryParams()` devuelve el
     * gestor de Livewire sin tipo de componente, y PHPStan no puede
     * resolver el del `test()` que le sigue. El gestor guarda los
     * parámetros para el próximo `test()`.
     */
    Livewire::withQueryParams(['parecido' => $original->id]);

    $alta = Livewire::test(CreateProducto::class);

    $alta->assertFormSet([
        'categoria_id'                                    => $original->categoria_id,
        'unidad_dispensacion_id'                          => $original->unidad_dispensacion_id,
        'formas_de_venta.'.sueltaDelAlta($alta).'.minimo' => '8.00',
    ])
        ->fillForm(['nombre' => 'JERINGA 10CC'])
        ->call('create')
        ->assertHasNoFormErrors();

    $parecida = Item::query()->where('nombre', 'JERINGA 10CC')->first();

    expect($parecida)->toBeInstanceOf(Item::class);

    assert($parecida instanceof Item);

    expect(listasDelAlta($parecida))->toEqual(['1' => '13.50', '100' => '495.00'])
        ->and($parecida->codigo)->not->toBe($original->codigo);
});

it('🔴 un envase que trae una sola no se acepta: es la suelta otra vez y su precio se perdía', function (): void {
    cajeroDelAlta();

    $alta = Livewire::test(CreateProducto::class);
    $suelta = sueltaDelAlta($alta);

    $alta->fillForm([
        'tipo'                             => TipoItem::Insumo->value,
        'categoria_id'                     => categoriaDelAlta('DES')->id,
        'nombre'                           => 'ALGODON',
        'unidad_dispensacion_id'           => unidadDelAlta('UND')->id,
        "formas_de_venta.{$suelta}.minimo" => '1.00',
        'formas_de_venta.rollo'            => [
            'es_suelta'                 => false,
            'presentacion_id'           => null,
            'usada'                     => false,
            'principal'                 => false,
            'era'                       => null,
            'era_clave'                 => null,
            'minimo_era'                => null,
            'unidad_id'                 => unidadDelAlta('ROLLO')->id,
            'unidades_por_presentacion' => '1',
            'minimo'                    => '286.00',
        ],
    ])
        ->call('create')
        ->assertHasFormErrors(['formas_de_venta.rollo.unidades_por_presentacion']);

    expect(Item::query()->where('nombre', 'ALGODON')->exists())->toBeFalse();
})->note('Mauricio, 2-dic-2026: el ROLLO X 1 del algodón tomaba el precio de la bolita y los L 286 escritos se perdían sin aviso.');

// ── El precio en la ficha ya guardada ───────────────────────────────────

it('🔴 en la ficha se cambia el precio de una forma, con su porqué, y rige desde hoy', function (): void {
    cajeroDelAlta();
    $jeringa = jeringaDelAlta();

    $ficha = Livewire::test(EditProducto::class, ['record' => $jeringa->getRouteKey()]);
    $suelta = sueltaDelAlta($ficha);

    $ficha->assertFormSet([
        "formas_de_venta.{$suelta}.minimo"     => '8.00',
        "formas_de_venta.{$suelta}.minimo_era" => '8.00',
    ])
        ->fillForm([
            "formas_de_venta.{$suelta}.minimo" => '9.00',
            'precio_motivo'                    => 'PRECIO NUEVO DEL PROVEEDOR',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(listasDelAlta($jeringa))->toEqual(['1' => '15.00', '100' => '495.00'])
        ->and(app(ResumenDePrecios::class)->de($jeringa, null, now())['porQue'])->toContain('PRECIO NUEVO DEL PROVEEDOR');
})->note('Mauricio: «de acá que se cambie el precio a cada presentación, así más fácil». L 9.00 ÷ 0.60 = L 15.00; la caja sigue en L 297 escritos, L 495.00 de lista.');

it('🔴 en la ficha, escribirle su precio a una forma más grande que la principal la vuelve la principal; la suelta queda con el suyo', function (): void {
    cajeroDelAlta();

    $jeringa = app(RegistradorDeProducto::class)->registrar(
        atributos: [
            'nombre'                 => 'JERINGA 5CC',
            'tipo'                   => TipoItem::Insumo,
            'categoria_id'           => categoriaDelAlta('DES')->id,
            'unidad_dispensacion_id' => unidadDelAlta('UND')->id,
            'stock_infinito'         => true,
        ],
        formas: [[
            'unidad_id'                 => unidadDelAlta('CAJA')->id,
            'unidades_por_presentacion' => '100',
            'principal'                 => false,
            'minimo'                    => null,
        ]],
        sueltaPrincipal: true,
        minimoSuelto: Decimal::de('8.00'),
        lugares: null,
        motivo: 'PRECIO DEL ALTA DEL PRODUCTO',
    )['producto'];

    $ficha = Livewire::test(EditProducto::class, ['record' => $jeringa->getRouteKey()]);

    $caja = null;

    foreach ((array) $ficha->get('data.formas_de_venta') as $clave => $fila) {
        if (is_array($fila) && ($fila['es_suelta'] ?? false) !== true) {
            $caja = (string) $clave;
        }
    }

    expect($caja)->not->toBeNull();

    $ficha->fillForm([
        "formas_de_venta.{$caja}.minimo" => '297.00',
        'precio_motivo'                  => 'LA CAJA CON SU PROPIO PRECIO',
    ])
        ->assertFormSet(["formas_de_venta.{$caja}.principal" => true])
        ->call('save')
        ->assertHasNoFormErrors();

    $presentacion = ItemPresentacion::query()->where('item_id', $jeringa->id)->sole();

    expect(listasDelAlta($jeringa))->toEqual(['1' => '13.50', '100' => '495.00'])
        ->and($presentacion->es_predeterminada)->toBeTrue();
})->note('Mauricio, 2-dic-2026: «cada precio ahí es individual». La suelta era la principal y la caja salía de ella (L 800); con L 297 escritos la caja pasa a mandar y la suelta sigue en sus L 8.');

it('un precio cambiado en la ficha pide por qué', function (): void {
    cajeroDelAlta();
    $jeringa = jeringaDelAlta();

    $ficha = Livewire::test(EditProducto::class, ['record' => $jeringa->getRouteKey()]);

    $ficha->fillForm(['formas_de_venta.'.sueltaDelAlta($ficha).'.minimo' => '9.00'])
        ->call('save')
        ->assertHasFormErrors(['precio_motivo' => 'required']);

    expect(listasDelAlta($jeringa))->toEqual(['1' => '13.50', '100' => '495.00']);
});

it('guardar la ficha sin tocar los precios no escribe ningún precio', function (): void {
    cajeroDelAlta();
    $jeringa = jeringaDelAlta();
    $antes = Tarifario::query()->where('item_id', $jeringa->id)->count();

    Livewire::test(EditProducto::class, ['record' => $jeringa->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Tarifario::query()->where('item_id', $jeringa->id)->count())->toBe($antes);
})->note('El precio que se ve es el que se guardó: compararlo con «L 8.00» escrito como «8» no es un cambio.');

it('🔴 si con el precio de hoy ya se cobró, el de la ficha arranca mañana', function (): void {
    $jeringa = jeringaDelAlta();
    cargarConStockInfinito(unaCuentaDeStockInfinito(), $jeringa->refresh(), '1');

    $cambio = app(CambiadorDePrecioDesdeLaFicha::class)->cambiar(
        $jeringa,
        Decimal::de('9.00'),
        [PreciosDesdeLosMinimos::clave(unidadDelAlta('CAJA')->id, Decimal::de('100')) => Decimal::de('297.00')],
        null,
        'PRECIO NUEVO DEL PROVEEDOR',
    );

    expect($cambio['desde']->toDateString())->toBe(now()->addDay()->toDateString())
        ->and(listasDelAlta($jeringa))->toEqual(['1' => '13.50', '100' => '495.00']);

    // La ficha muestra lo que se escribió, y desde cuándo rige: no lo de hoy.
    $estado = FormasDeVenta::estadoDe($jeringa->refresh());

    expect($estado[FormasDeVenta::CAMPO][FormasDeVenta::LA_SUELTA]['minimo'])->toBe('9.00')
        ->and($estado[FormasDeVenta::RIGE_DESDE])->toBe(now()->addDay()->format('d/m/Y'));
})->note('Ese precio es historia que un cargo cita: el nuevo rige mañana, como en los ajustes automáticos. Mauricio, 2-dic-2026: al volver a la ficha veía el de hoy y creía que no se había guardado.');

it('🔴 si la principal cambia, el mínimo guardado se lleva por unidad a la principal de hoy', function (): void {
    $algodon = app(RegistradorDeProducto::class)->registrar(
        atributos: [
            'nombre'                 => 'ALGODON',
            'tipo'                   => TipoItem::Insumo,
            'categoria_id'           => categoriaDelAlta('DES')->id,
            'unidad_dispensacion_id' => unidadDelAlta('UND')->id,
            'stock_infinito'         => true,
        ],
        formas: [[
            'unidad_id'                 => unidadDelAlta('ROLLO')->id,
            'unidades_por_presentacion' => '400',
            'principal'                 => false,
            'minimo'                    => null,
        ]],
        sueltaPrincipal: true,
        minimoSuelto: Decimal::de('1.00'),
        lugares: null,
        motivo: 'PRECIO DEL ALTA DEL PRODUCTO',
    )['producto'];

    /*
     * El rollo pasa a ser la principal; el mínimo guardado sigue siendo el
     * de la bolita. El rollo sale a L 1 × 400 y la bolita, que ya no manda,
     * lleva el recargo de la suelta que se guardó con ella (el 25 % de
     * «Márgenes y recargos»), igual que en un ajuste automático.
     */
    ItemPresentacion::query()->where('item_id', $algodon->id)->update(['es_predeterminada' => true]);

    $minimos = app(PreciosDesdeLosMinimos::class)->minimosDe($algodon->refresh(), now());

    expect($minimos['suelta']?->redondeado(2))->toBe('1.25')
        ->and($minimos['envases'][PreciosDesdeLosMinimos::clave(unidadDelAlta('ROLLO')->id, Decimal::de('400'))]->redondeado(2))->toBe('400.00');
})->note('Mauricio, 2-dic-2026: la ficha mostraba el ROLLO X 400 a L 1 y la bolita a L 0.00, el mínimo de la bolita leído como si fuera el del rollo. Con el precio de cada forma escrito, cada una queda con el suyo.');
