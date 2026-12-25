<?php

declare(strict_types=1);

use App\Domain\Enums\BaseDelDescuentoLegal;
use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\RangoEdad;
use App\Domain\Enums\TipoConvenio;
use App\Domain\Enums\TipoEncuentro;
use App\Domain\Exceptions\PresupuestoException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\ProyeccionDeLaCotizacion;
use App\Filament\Resources\Presupuestos\Pages\CreatePresupuesto;
use App\Filament\Resources\Presupuestos\Pages\EditPresupuesto;
use App\Filament\Resources\Presupuestos\RelationManagers\RenglonesRelationManager;
use App\Filament\Resources\Presupuestos\Schemas\PresupuestoForm;
use App\Models\Cargo;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Encuentro;
use App\Models\Factura;
use App\Models\Item;
use App\Models\Persona;
use App\Models\Presupuesto;
use App\Models\PresupuestoLinea;
use App\Models\Sede;
use App\Models\Tarifario;
use App\Models\User;
use App\Services\AgregadorDePresupuestoALaCuenta;
use App\Services\CotizadorDePresupuesto;
use App\Services\DesglosadorDePaquete;
use App\Services\ProyectorDeLaCotizacion;
use App\Services\RegistradorDeAutorizacion;
use Database\Seeders\DescuentosLegalesSeeder;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| EL DESCUENTO DE LEY EN LA COTIZACIÓN (Mauricio, 21-dic-2026)
|--------------------------------------------------------------------------
|
| «¿Se le aplican los descuentos a las personas de la tercera edad? ¿Y qué
| se les entrega, o si es paciente de seguros?» No se aplicaban: el papel
| salía en precio de lista para todos.
|
| Lo que este archivo cuida, al céntimo:
|
|   · la cotización adelanta la ley renglón por renglón, cada uno con su
|     porcentaje del Art. 30, y con seguro cuánto pone él;
|   · la edad de quien no está registrado se elige y se cambia con un
|     clic; la del paciente sale de su ficha y no se cambia;
|   · 🔴 la cuenta cobra EXACTAMENTE lo que la cotización adelantó: el
|     paquete ya no lleva el 30 % parejo de intervención quirúrgica;
|   · la factura desglosada pone en cada renglón su propia ley.
|
| La cotización de prueba vale L 928.40:
|
|   HEMOGRAMA              1 × 130.00 = 130.00   laboratorio  30 % / 40 %
|   ELECTROLITOS           1 × 450.00 = 450.00   laboratorio  30 % / 40 %
|   FRASCO PARA MUESTRA    2 ×  24.20 =  48.40   material     25 % / 40 %
|   OBSERVACION            1 × 300.00 = 300.00   hospitalario 25 % / 30 %
|
| ⚠️ Ayudantes con nombre propio (§9.M5).
*/

beforeEach(function (): void {
    (new DescuentosLegalesSeeder)->run();
});

function elContadoDeLaLey(): Convenio
{
    $contado = Convenio::query()->where('codigo', Convenio::CODIGO_CONTADO)->first();

    return $contado instanceof Convenio ? $contado : Convenio::factory()->contado()->create();
}

/**
 * @param numeric-string $cantidad
 * @param numeric-string $precio
 */
function unRenglonConSuLey(
    Presupuesto $presupuesto,
    string $texto,
    CategoriaLegalDeDescuento $categoria,
    string $cantidad,
    string $precio,
    int $orden,
): PresupuestoLinea {
    $item = Item::factory()->create([
        'nombre'                    => $texto,
        'categoria_legal_descuento' => $categoria,
        'se_almacena'               => false,
    ]);

    $bruto = Decimal::de($cantidad)->por($precio)->redondeado(2);

    return PresupuestoLinea::factory()->create([
        'presupuesto_id'  => $presupuesto->id,
        'item_id'         => $item->id,
        'orden'           => $orden,
        'texto'           => $texto,
        'cantidad'        => $cantidad,
        'precio_unitario' => $precio,
        'categoria_legal' => $categoria,
        'bruto'           => $bruto,
        'subtotal'        => $bruto,
        'base_exenta'     => $bruto,
        'total'           => $bruto,
    ]);
}

function losCuatroExamenes(Presupuesto $presupuesto): Presupuesto
{
    unRenglonConSuLey($presupuesto, 'HEMOGRAMA', CategoriaLegalDeDescuento::RadiologiaYLaboratorio, '1', '130.00', 10);
    unRenglonConSuLey($presupuesto, 'ELECTROLITOS', CategoriaLegalDeDescuento::RadiologiaYLaboratorio, '1', '450.00', 20);
    unRenglonConSuLey($presupuesto, 'FRASCO PARA MUESTRA', CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico, '2', '24.20', 30);
    unRenglonConSuLey($presupuesto, 'OBSERVACION', CategoriaLegalDeDescuento::ServicioHospitalario, '1', '300.00', 40);

    return app(CotizadorDePresupuesto::class)->recalcular($presupuesto);
}

function unaCotizacionConLey(?Convenio $convenio = null, ?RangoEdad $edad = null, ?Sede $sede = null): Presupuesto
{
    $presupuesto = app(CotizadorDePresupuesto::class)->abrirBorrador(
        expediente: null,
        convenio: $convenio ?? elContadoDeLaLey(),
        sede: $sede ?? Sede::factory()->create(),
        titulo: 'cotización',
        aNombreDe: 'maria lopez',
        rangoEdad: $edad,
    );

    return losCuatroExamenes($presupuesto);
}

function loQueAdelanta(Presupuesto $presupuesto): ProyeccionDeLaCotizacion
{
    $fresco = $presupuesto->fresh();

    assert($fresco instanceof Presupuesto);

    return app(ProyectorDeLaCotizacion::class)->de($fresco, now());
}

/**
 * Los montos de ley de cada renglón, en el orden del papel.
 *
 * @return list<string>
 */
function laLeyDeCadaRenglon(Presupuesto $presupuesto): array
{
    $proyeccion = loQueAdelanta($presupuesto);
    $montos = [];

    foreach ($presupuesto->detalle()->get() as $linea) {
        $montos[] = ($proyeccion->delRenglon($linea->id)['monto'] ?? Decimal::cero())->redondeado(2);
    }

    return $montos;
}

function quienCotizaConLaLey(string $rol, Sede $sede): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    test()->seed(RoleSeeder::class);

    foreach (['Presupuesto', 'PlantillaPresupuesto'] as $sujeto) {
        foreach (MatrizDePermisosSeeder::ACCIONES as $accion) {
            Permission::findOrCreate("{$accion}:{$sujeto}", 'web');
        }
    }

    test()->seed(MatrizDePermisosSeeder::class);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    /** @var User $usuario */
    $usuario = User::factory()->create(['is_active' => true, 'sede_id' => $sede->id]);
    $usuario->assignRole($rol);

    test()->actingAs($usuario->fresh() ?? $usuario);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $usuario;
}

/*
|--------------------------------------------------------------------------
| La cuenta hecha de antemano — golden tests al céntimo
|--------------------------------------------------------------------------
*/

it('con menos de 60 la cotización no rebaja nada', function (): void {
    $proyeccion = loQueAdelanta(unaCotizacionConLey());

    expect($proyeccion->rango)->toBe(RangoEdad::Normal)
        ->and($proyeccion->llevaDescuentoDeLey())->toBeFalse()
        ->and($proyeccion->total->redondeado(2))->toBe('928.40')
        ->and($proyeccion->aPagar->redondeado(2))->toBe('928.40')
        ->and($proyeccion->seguro)->toBeNull();
});

it('🔴 a la tercera edad cada renglón le rebaja su propio porcentaje del Art. 30', function (): void {
    $cotizacion = unaCotizacionConLey(edad: RangoEdad::Tercera);
    $proyeccion = loQueAdelanta($cotizacion);

    /*
     * 130 × 30 % = 39.00 · 450 × 30 % = 135.00 · 48.40 × 25 % = 12.10 ·
     * 300 × 25 % = 75.00. Con el 30 % parejo eran 278.52: L 17.42 de más.
     */
    expect(laLeyDeCadaRenglon($cotizacion))->toBe(['39.00', '135.00', '12.10', '75.00'])
        ->and($proyeccion->descuentoDeLey->redondeado(2))->toBe('261.10')
        ->and($proyeccion->aPagar->redondeado(2))->toBe('667.30');
});

it('a la cuarta edad, con los porcentajes de la cuarta', function (): void {
    $cotizacion = unaCotizacionConLey(edad: RangoEdad::Cuarta);
    $proyeccion = loQueAdelanta($cotizacion);

    /* 52.00 + 180.00 + 19.36 (40 %) + 90.00 (hospitalario, 30 %) */
    expect(laLeyDeCadaRenglon($cotizacion))->toBe(['52.00', '180.00', '19.36', '90.00'])
        ->and($proyeccion->descuentoDeLey->redondeado(2))->toBe('341.36')
        ->and($proyeccion->aPagar->redondeado(2))->toBe('587.04');
});

it('los renglones siguen en precio de lista: la ley no se guarda en el presupuesto', function (): void {
    $cotizacion = unaCotizacionConLey(edad: RangoEdad::Tercera)->refresh();

    expect($cotizacion->total)->toBe('928.40')
        ->and($cotizacion->total_descuento)->toBe('0.00');
});

it('un renglón de las cotizaciones de antes, que ya traía la ley adentro, no recibe otra', function (): void {
    $cotizacion = unaCotizacionConLey(edad: RangoEdad::Tercera);
    $linea = $cotizacion->detalle()->where('texto', 'HEMOGRAMA')->firstOrFail();

    $linea->forceFill(['descuento_legal_fraccion' => '0.3000'])->save();

    expect(laLeyDeCadaRenglon($cotizacion))->toBe(['0.00', '135.00', '12.10', '75.00']);
});

/*
|--------------------------------------------------------------------------
| Con seguro
|--------------------------------------------------------------------------
*/

it('con un seguro al 50 % sobre lo que paga el paciente: la ley cae sobre su mitad y se reparte el resto', function (): void {
    $proyeccion = loQueAdelanta(unaCotizacionConLey(unSeguroQueCubre('0.5000'), RangoEdad::Tercera));

    /*
     * La mitad de cada porcentaje: 19.50 + 67.50 + 6.05 + 37.50 = 130.55.
     * Quedan 797.85; el seguro pone la mitad redondeada (398.93) y el
     * residuo queda del lado del paciente (398.92).
     */
    expect($proyeccion->descuentoDeLey->redondeado(2))->toBe('130.55')
        ->and($proyeccion->aPagar->redondeado(2))->toBe('797.85')
        ->and($proyeccion->seguro)->toBe(ProyeccionDeLaCotizacion::SEGURO_POR_PORCENTAJE)
        ->and($proyeccion->cubreElSeguro->redondeado(2))->toBe('398.93')
        ->and($proyeccion->pagaElPaciente->redondeado(2))->toBe('398.92');
});

it('con el Militar —sobre el total, cobertura al autorizar— la ley va entera y el seguro decide después', function (): void {
    $militar = Convenio::factory()->create([
        'tipo'                 => TipoConvenio::Institucional,
        'base_descuento_legal' => BaseDelDescuentoLegal::SobreElTotalFacturado,
        'cobertura_fraccion'   => null,
        'cubre_por_defecto'    => true,
    ]);

    $proyeccion = loQueAdelanta(unaCotizacionConLey($militar, RangoEdad::Tercera));

    expect($proyeccion->descuentoDeLey->redondeado(2))->toBe('261.10')
        ->and($proyeccion->aPagar->redondeado(2))->toBe('667.30')
        ->and($proyeccion->seguro)->toBe(ProyeccionDeLaCotizacion::SEGURO_AL_AUTORIZAR)
        ->and($proyeccion->cubreElSeguro->redondeado(2))->toBe('0.00')
        ->and($proyeccion->notaDelSeguro())->toContain('autorización');
});

it('con reembolso el paciente paga todo, con su ley entera', function (): void {
    $proyeccion = loQueAdelanta(unaCotizacionConLey(Convenio::factory()->reembolso()->create(), RangoEdad::Tercera));

    expect($proyeccion->descuentoDeLey->redondeado(2))->toBe('261.10')
        ->and($proyeccion->seguro)->toBe(ProyeccionDeLaCotizacion::SEGURO_REEMBOLSO)
        ->and($proyeccion->pagaElPaciente->redondeado(2))->toBe('667.30');
});

it('el pagador que no acepta la ley: no rebaja y lo dice', function (): void {
    $sinLey = Convenio::factory()->conBase(BaseDelDescuentoLegal::NoAplica)->create(['cobertura_fraccion' => '0.5000']);

    $proyeccion = loQueAdelanta(unaCotizacionConLey($sinLey, RangoEdad::Tercera));

    expect($proyeccion->descuentoDeLey->redondeado(2))->toBe('0.00')
        ->and($proyeccion->elPagadorNoAceptaLaLey())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| La edad
|--------------------------------------------------------------------------
*/

it('la edad de quien no está registrado se cambia sin tocar los renglones', function (): void {
    $cotizacion = unaCotizacionConLey();

    app(CotizadorDePresupuesto::class)->cambiarEdad($cotizacion, RangoEdad::Tercera);

    expect($cotizacion->refresh()->rango_edad)->toBe(RangoEdad::Tercera)
        ->and($cotizacion->total)->toBe('928.40')
        ->and(loQueAdelanta($cotizacion)->aPagar->redondeado(2))->toBe('667.30');
});

it('con paciente registrado la edad sale de su fecha de nacimiento y no se cambia en la cotización', function (): void {
    $cuenta = unaCuentaCon(elContadoDeLaLey(), edad: 70);
    $encuentro = Encuentro::query()->findOrFail($cuenta->encuentro_id);

    $cotizacion = losCuatroExamenes(Presupuesto::factory()
        ->delEncuentro($encuentro)
        ->conPagador($cuenta->convenio)
        ->create());

    $proyeccion = loQueAdelanta($cotizacion);

    expect($proyeccion->rango)->toBe(RangoEdad::Tercera)
        ->and($proyeccion->edadDelPaciente)->toBeTrue()
        ->and($proyeccion->aPagar->redondeado(2))->toBe('667.30');

    expect(fn () => app(CotizadorDePresupuesto::class)->cambiarEdad($cotizacion, RangoEdad::Normal))
        ->toThrow(PresupuestoException::class);
});

it('la base no acepta una edad que no existe', function (): void {
    $cotizacion = unaCotizacionConLey();

    expect(fn () => DB::table('presupuestos')->where('id', $cotizacion->id)->update(['rango_edad' => 'quinta']))
        ->toThrow(QueryException::class);
});

/*
|--------------------------------------------------------------------------
| 🔴 La cuenta cobra lo que la cotización adelantó
|--------------------------------------------------------------------------
*/

/**
 * Una cuenta de contado de alguien de 70 años con la cotización de los
 * cuatro exámenes y L 100.00 de holgura, ya agregada.
 *
 * @return array{0: Presupuesto, 1: Cargo}
 */
function losExamenesEnLaCuentaDeUnAdultoMayor(): array
{
    $cuenta = unaCuentaCon(elContadoDeLaLey(), edad: 70);
    $encuentro = Encuentro::query()->findOrFail($cuenta->encuentro_id);

    $presupuesto = Presupuesto::factory()
        ->delEncuentro($encuentro)
        ->conPagador($cuenta->convenio)
        ->create();

    unRenglonConSuLey($presupuesto, 'HEMOGRAMA', CategoriaLegalDeDescuento::RadiologiaYLaboratorio, '1', '130.00', 10);
    unRenglonConSuLey($presupuesto, 'ELECTROLITOS', CategoriaLegalDeDescuento::RadiologiaYLaboratorio, '1', '450.00', 20);
    unRenglonConSuLey($presupuesto, 'FRASCO PARA MUESTRA', CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico, '2', '24.20', 30);
    unRenglonConSuLey($presupuesto, 'OBSERVACION', CategoriaLegalDeDescuento::ServicioHospitalario, '1', '300.00', 40);

    PresupuestoLinea::factory()->holgura('100.00')->create([
        'presupuesto_id' => $presupuesto->id,
        'orden'          => 50,
    ]);

    app(CotizadorDePresupuesto::class)->recalcular($presupuesto);

    $agregador = app(AgregadorDePresupuestoALaCuenta::class);
    $agregador->sincronizar($presupuesto->refresh());

    $cargo = $agregador->cargoVigente($presupuesto)
        ?? throw new RuntimeException('Los exámenes tenían que estar en la cuenta.');

    return [$presupuesto->refresh(), $cargo];
}

it('🔴 el renglón del paquete cobra la ley de cada renglón, no el 30 % parejo', function (): void {
    [$presupuesto, $cargo] = losExamenesEnLaCuentaDeUnAdultoMayor();

    /*
     * 39.00 + 135.00 + 12.10 + 75.00 + la holgura con la categoría del
     * paquete (intervención quirúrgica, 30 %): 30.00 = 291.10. El 30 %
     * parejo sobre L 1,028.40 eran 308.52.
     */
    expect($cargo->bruto)->toBe('1028.40')
        ->and($cargo->descuento_legal)->toBe('291.10')
        ->and($cargo->total)->toBe('737.30')
        ->and($cargo->descuento_legal_fraccion)->toBe('0.2831');

    expect(loQueAdelanta($presupuesto)->descuentoDeLey->redondeado(2))->toBe($cargo->descuento_legal)
        ->and(loQueAdelanta($presupuesto)->aPagar->redondeado(2))->toBe($cargo->total);
});

it('la factura desglosada pone en cada renglón su propia ley', function (): void {
    [, $cargo] = losExamenesEnLaCuentaDeUnAdultoMayor();

    $lineas = app(DesglosadorDePaquete::class)->desglosar($cargo) ?? [];

    $porTexto = [];

    foreach ($lineas as $linea) {
        $porTexto[$linea['descripcion']] = $linea['descuento_legal'];
    }

    expect($porTexto)->toBe([
        'HEMOGRAMA'               => '39.00',
        'ELECTROLITOS'            => '135.00',
        'FRASCO PARA MUESTRA'     => '12.10',
        'OBSERVACION'             => '75.00',
        'HOLGURA DEL PRESUPUESTO' => '30.00',
    ]);
});

/*
|--------------------------------------------------------------------------
| Desde la pantalla y en el papel
|--------------------------------------------------------------------------
*/

it('se crea desde la pantalla con la edad de quien pregunta', function (): void {
    $sede = Sede::factory()->create();
    quienCotizaConLaLey('caja', $sede);

    Livewire::test(CreatePresupuesto::class)
        ->fillForm([
            'para_quien'  => PresupuestoForm::A_UN_NOMBRE,
            'a_nombre_de' => 'juana perez',
            'rango_edad'  => RangoEdad::Cuarta->value,
            'convenio_id' => elContadoDeLaLey()->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Presupuesto::query()->latest('id')->firstOrFail()->rango_edad)->toBe(RangoEdad::Cuarta);
});

it('el botón de la franja cambia la edad y la columna de la ley aparece en los renglones', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = unaCotizacionConLey(sede: $sede);
    quienCotizaConLaLey('caja', $sede);

    Livewire::test(EditPresupuesto::class, ['record' => $cotizacion->getRouteKey()])
        ->callAction('cambiarEdad', arguments: ['rango' => RangoEdad::Tercera->value])
        ->assertDispatched('edad-de-la-cotizacion-cambio');

    expect($cotizacion->refresh()->rango_edad)->toBe(RangoEdad::Tercera);

    $frasco = $cotizacion->detalle()->where('texto', 'FRASCO PARA MUESTRA')->firstOrFail();

    Livewire::test(RenglonesRelationManager::class, [
        'ownerRecord' => $cotizacion->fresh(),
        'pageClass'   => EditPresupuesto::class,
    ])->assertTableColumnStateSet('ley_del_renglon', '− L 12.10', $frasco);
});

it('el papel de un adulto mayor dice la ley de cada renglón y el total a pagar', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = unaCotizacionConLey(edad: RangoEdad::Tercera, sede: $sede);
    quienCotizaConLaLey('caja', $sede);

    $this->get(route('presupuestos.imprimir', $cotizacion))
        ->assertOk()
        ->assertSee('Desc. ley')
        ->assertSee('Tercera edad')
        ->assertSee('− 12.10', false)
        ->assertSee('25 %', false)
        ->assertSee('Total a pagar')
        ->assertSee('667.30')
        ->assertSee('Art. 30');
});

it('el papel con seguro dice cuánto pone el seguro y cuánto el paciente', function (): void {
    $sede = Sede::factory()->create();
    $seguro = unSeguroQueCubre('0.5000');
    $cotizacion = unaCotizacionConLey($seguro, sede: $sede);
    quienCotizaConLaLey('caja', $sede);

    $this->get(route('presupuestos.imprimir', $cotizacion))
        ->assertOk()
        ->assertSee('Cubre '.$seguro->nombre)
        ->assertSee('464.20')
        ->assertSee('Paga el paciente');
});

/*
|--------------------------------------------------------------------------
| Qué cubre el seguro, renglón por renglón (24-dic-2026)
|--------------------------------------------------------------------------
|
| El Militar cubre lo de su lista: HEMOGRAMA y ELECTROLITOS (580.00). El
| frasco y la observación (348.40) son del paciente.
*/

function elMilitarConSuLista(?string $fraccion = null): Convenio
{
    return Convenio::factory()->create([
        'tipo'                 => TipoConvenio::Institucional,
        'base_descuento_legal' => BaseDelDescuentoLegal::SobreElTotalFacturado,
        'cobertura_fraccion'   => $fraccion,
        'cubre_por_defecto'    => false,
    ]);
}

function cotizadoConLaListaDel(Convenio $convenio, ?RangoEdad $edad = null, ?Sede $sede = null): Presupuesto
{
    $cotizacion = unaCotizacionConLey($convenio, $edad, $sede);

    foreach ($cotizacion->detalle()->with('item')->whereIn('texto', ['HEMOGRAMA', 'ELECTROLITOS'])->get() as $linea) {
        Tarifario::factory()->delItem($linea->item)->a('100.0000')->create(['convenio_id' => $convenio->id]);
    }

    return $cotizacion;
}

it('🔴 el seguro cubre lo que esta en su lista y lo demas se dice y es del paciente', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = cotizadoConLaListaDel(elMilitarConSuLista(), sede: $sede);
    $proyeccion = loQueAdelanta($cotizacion);

    expect($proyeccion->seguro)->toBe(ProyeccionDeLaCotizacion::SEGURO_AL_AUTORIZAR)
        ->and($proyeccion->sinCubrir)->toHaveCount(2)
        ->and($proyeccion->notaDelSeguro())->toContain('lo define su autorización')->toContain('L 348.40');

    quienCotizaConLaLey('caja', $sede);
    $this->get(route('presupuestos.imprimir', $cotizacion))
        ->assertOk()
        ->assertSee('No lo cubre el seguro')
        ->assertSee('348.40')
        ->assertDontSee('no cubre nada');
});

it('con porcentaje, el seguro lo pone solo sobre lo que cubre', function (): void {
    $proyeccion = loQueAdelanta(cotizadoConLaListaDel(elMilitarConSuLista('0.5000')));

    expect($proyeccion->cubreElSeguro->redondeado(2))->toBe('290.00')
        ->and($proyeccion->pagaElPaciente->redondeado(2))->toBe('638.40');
});

it('si no cubre nada de lo cotizado, lo dice una vez y no en cada renglon', function (): void {
    $proyeccion = loQueAdelanta(unaCotizacionConLey(elMilitarConSuLista()));

    expect($proyeccion->seguro)->toBe(ProyeccionDeLaCotizacion::SEGURO_NO_CUBRE)
        ->and($proyeccion->notaDelSeguro())->toContain('no cubre nada de lo cotizado')
        ->and($proyeccion->noLoCubreElSeguro($proyeccion->sinCubrir[0]))->toBeFalse();
});

it('🔴 en la cuenta, lo que el seguro autoriza por la cotizacion lo pone el seguro', function (bool $enSuLista, string $pone): void {
    $militar = elMilitarConSuLista();
    $sede = Sede::factory()->create();
    $cotizacion = $enSuLista ? cotizadoConLaListaDel($militar, sede: $sede) : unaCotizacionConLey($militar, sede: $sede);
    $paciente = Persona::factory()->create(['fecha_nacimiento' => now()->subYears(40)->toDateString()]);

    $cargo = app(AgregadorDePresupuestoALaCuenta::class)->abrirCuentaYAgregar($cotizacion, $paciente, TipoEncuentro::Ambulatorio);

    $cuenta = app(RegistradorDeAutorizacion::class)->registrar(
        Cuenta::query()->findOrFail($cargo?->cuenta_id),
        null,
        Monto::de('500'),
    );

    expect($cargo?->elegible)->toBe($enSuLista)
        ->and($cuenta->total_aseguradora)->toBe($pone);
})->with([
    'trae cosas de su lista' => [true, '500.00'],
    'no trae ninguna'        => [false, '0.00'],
]);

it('🔴 con la factura emitida, rehacer el renglon no le pasa la cirugia al seguro', function (bool $facturada): void {
    $militar = elMilitarConSuLista();
    $sede = Sede::factory()->create();
    $cotizacion = unaCotizacionConLey($militar, sede: $sede);
    $paciente = Persona::factory()->create(['fecha_nacimiento' => now()->subYears(40)->toDateString()]);
    $agregador = app(AgregadorDePresupuestoALaCuenta::class);
    $cargo = $agregador->abrirCuentaYAgregar($cotizacion, $paciente, TipoEncuentro::Ambulatorio);

    if ($facturada) {
        Factura::factory()->create(['cuenta_id' => $cargo?->cuenta_id, 'sede_id' => $sede->id, 'lineas' => 0]);
    }

    /* El examen entra a la lista después, y el renglón se rehace porque cambió el monto. */
    $linea = $cotizacion->detalle()->where('texto', 'HEMOGRAMA')->with('item')->firstOrFail();
    Tarifario::factory()->delItem($linea->item)->a('100.0000')->create(['convenio_id' => $militar->id]);
    DB::table('presupuestos')->where('id', $cotizacion->id)->update(['total_bruto' => '900.00', 'total_exento' => '900.00', 'total' => '900.00']);

    expect($agregador->sincronizar(Presupuesto::query()->findOrFail($cotizacion->id))?->elegible)->toBe(! $facturada);
})->with(['facturada' => [true], 'abierta' => [false]]);

it('🔴 «cubre 100 %» no le pasa al seguro lo que la cotizacion dice que no cubre', function (string $fraccion, int $edad, string $total, string $pone): void {
    $militar = elMilitarConSuLista();
    $sede = Sede::factory()->create();
    $cotizacion = cotizadoConLaListaDel($militar, sede: $sede);
    $paciente = Persona::factory()->create(['fecha_nacimiento' => now()->subYears($edad)->subDay()->toDateString()]);
    $cargo = app(AgregadorDePresupuestoALaCuenta::class)->abrirCuentaYAgregar($cotizacion, $paciente, TipoEncuentro::Ambulatorio);
    $cuenta = Cuenta::query()->findOrFail($cargo?->cuenta_id);

    /* Lo que la pantalla muestra y lo que queda anotado: el mismo número. */
    $enPantalla = $cuenta->repartoConLaAutorizacion(
        Decimal::de($fraccion),
        null,
        app(ProyectorDeLaCotizacion::class)->loQueNoCubreAdentroDe($cuenta),
    );
    $cuenta = app(RegistradorDeAutorizacion::class)->registrar($cuenta, Decimal::de($fraccion), null);

    expect($cuenta->total)->toBe($total)
        ->and($cuenta->total_aseguradora)->toBe($pone)
        ->and($enPantalla['aseguradora']->valor())->toBe($pone)
        ->and(Decimal::de($cuenta->total_paciente)->sumar($cuenta->total_aseguradora)->redondeado(2))->toBe($total)
        ->and($cuenta->monto_autorizado)->toBe($pone);
})->with([
    '100 % con 40 años' => ['1', 40, '928.40', '580.00'],
    '50 % con 40 años'  => ['0.5', 40, '928.40', '290.00'],
    /* Los exámenes con 30 %: 580 − 174. */
    '100 % con 65 años' => ['1', 65, '667.30', '406.00'],
    'lo negó'           => ['0', 40, '928.40', '0.00'],
]);

it('el monto escrito si llega hasta el renglon entero: el Militar aprueba por cirugia', function (): void {
    $militar = elMilitarConSuLista();
    $sede = Sede::factory()->create();
    $paciente = Persona::factory()->create(['fecha_nacimiento' => now()->subYears(40)->toDateString()]);
    $cargo = app(AgregadorDePresupuestoALaCuenta::class)
        ->abrirCuentaYAgregar(cotizadoConLaListaDel($militar, sede: $sede), $paciente, TipoEncuentro::Ambulatorio);

    $cuenta = app(RegistradorDeAutorizacion::class)
        ->registrar(Cuenta::query()->findOrFail($cargo?->cuenta_id), null, Monto::de('900'));

    expect($cuenta->total_aseguradora)->toBe('900.00');
});

it('si la cotizacion trae solo cosas de su lista, el 100 % se queda como porcentaje', function (): void {
    $militar = elMilitarConSuLista();
    $sede = Sede::factory()->create();
    $cotizacion = cotizadoConLaListaDel($militar, sede: $sede);

    foreach ($cotizacion->detalle()->with('item')->whereNotIn('texto', ['HEMOGRAMA', 'ELECTROLITOS'])->get() as $linea) {
        Tarifario::factory()->delItem($linea->item)->a('100.0000')->create(['convenio_id' => $militar->id]);
    }

    $paciente = Persona::factory()->create(['fecha_nacimiento' => now()->subYears(40)->toDateString()]);
    $cargo = app(AgregadorDePresupuestoALaCuenta::class)->abrirCuentaYAgregar($cotizacion, $paciente, TipoEncuentro::Ambulatorio);
    $cuenta = app(RegistradorDeAutorizacion::class)
        ->registrar(Cuenta::query()->findOrFail($cargo?->cuenta_id), Decimal::de('1'), null);

    expect($cuenta->total_aseguradora)->toBe('928.40')
        ->and($cuenta->monto_autorizado)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| El seguro con porcentaje fijo (24-dic-2026)
|--------------------------------------------------------------------------
|
| Así están los del hospital: el Militar al 100 % y PALIG al 50 %. La
| cotización mezclada decía «paga el paciente L 140.25» y la caja le pedía
| L 322.25: el renglón entraba a la cuenta como «no lo cubre».
*/

it('🔴 con porcentaje fijo, la cuenta reparte lo mismo que dice la cotizacion', function (string $fraccion, int $edad, BaseDelDescuentoLegal $base): void {
    $militar = elMilitarConSuLista($fraccion);
    $militar->update(['base_descuento_legal' => $base]);
    $sede = Sede::factory()->create();
    $paciente = Persona::factory()->create(['fecha_nacimiento' => now()->subYears($edad)->subDay()->toDateString()]);
    $cotizacion = cotizadoConLaListaDel($militar, RangoEdad::paraEdad($edad), $sede);
    $papel = loQueAdelanta($cotizacion);

    $cargo = app(AgregadorDePresupuestoALaCuenta::class)->abrirCuentaYAgregar($cotizacion, $paciente, TipoEncuentro::Ambulatorio);
    $cuenta = Cuenta::query()->findOrFail($cargo?->cuenta_id);

    expect($cargo?->elegible)->toBeTrue()
        ->and($cuenta->total)->toBe($papel->aPagar->redondeado(2))
        ->and($cuenta->total_aseguradora)->toBe($papel->cubreElSeguro->redondeado(2))
        ->and($cuenta->total_paciente)->toBe($papel->pagaElPaciente->redondeado(2))
        ->and(Decimal::de($cuenta->total_aseguradora)->mayorQue('0'))->toBeTrue()
        ->and($cuenta->recalcular()['total_aseguradora'])->toBe($cuenta->total_aseguradora);
})->with(['100 %' => '1.0000', '50 %' => '0.5000', '33.33 %' => '0.3333'])
    ->with(['joven' => 40, 'tercera' => 65, 'cuarta' => 85])
    ->with(['sobre el total' => BaseDelDescuentoLegal::SobreElTotalFacturado, 'sobre lo del paciente' => BaseDelDescuentoLegal::SobreLoQuePagaElPaciente]);

it('🔴 con la factura emitida, rehacer el renglon conserva la parte que puso el seguro', function (): void {
    $militar = elMilitarConSuLista('1.0000');
    $sede = Sede::factory()->create();
    $cotizacion = cotizadoConLaListaDel($militar, sede: $sede);
    $paciente = Persona::factory()->create(['fecha_nacimiento' => now()->subYears(40)->toDateString()]);
    $agregador = app(AgregadorDePresupuestoALaCuenta::class);
    $cargo = $agregador->abrirCuentaYAgregar($cotizacion, $paciente, TipoEncuentro::Ambulatorio);
    Factura::factory()->create(['cuenta_id' => $cargo?->cuenta_id, 'sede_id' => $sede->id, 'lineas' => 0]);

    expect($cargo?->porcion_aseguradora)->toBe('580.00');

    /* El doble de monto, y mientras tanto el seguro cambió su lista. */
    Tarifario::query()->where('convenio_id', $militar->id)->delete();
    DB::table('presupuestos')->where('id', $cotizacion->id)->update(['total_bruto' => '1856.80', 'total_exento' => '1856.80', 'total' => '1856.80']);

    expect($agregador->sincronizar(Presupuesto::query()->findOrFail($cotizacion->id))?->porcion_aseguradora)->toBe('1160.00');
});

it('con porcentaje fijo y otro porcentaje autorizado, cae sobre lo que cubre', function (): void {
    $militar = elMilitarConSuLista('1.0000');
    $sede = Sede::factory()->create();
    $paciente = Persona::factory()->create(['fecha_nacimiento' => now()->subYears(40)->toDateString()]);
    $cargo = app(AgregadorDePresupuestoALaCuenta::class)
        ->abrirCuentaYAgregar(cotizadoConLaListaDel($militar, sede: $sede), $paciente, TipoEncuentro::Ambulatorio);
    $cuenta = app(RegistradorDeAutorizacion::class)
        ->registrar(Cuenta::query()->findOrFail($cargo?->cuenta_id), Decimal::de('0.8'), null);

    expect($cuenta->total_aseguradora)->toBe('464.00')->and($cuenta->total_paciente)->toBe('464.40');
});
