<?php

declare(strict_types=1);

use App\Domain\Enums\EstadoPresupuesto;
use App\Domain\Enums\TipoIdentificador;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\PresupuestoException;
use App\Domain\ValueObjects\DatosDePaciente;
use App\Domain\ValueObjects\DocumentoDeIdentidad;
use App\Filament\Resources\Presupuestos\Pages\CreatePresupuesto;
use App\Filament\Resources\Presupuestos\Pages\EditPresupuesto;
use App\Filament\Resources\Presupuestos\Pages\ListPresupuestos;
use App\Filament\Resources\Presupuestos\PresupuestoResource;
use App\Filament\Resources\Presupuestos\RelationManagers\RenglonesRelationManager;
use App\Filament\Resources\Presupuestos\Schemas\PresupuestoForm;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Encuentro;
use App\Models\Expediente;
use App\Models\Item;
use App\Models\Persona;
use App\Models\PlantillaPresupuesto;
use App\Models\Presupuesto;
use App\Models\PresupuestoLinea;
use App\Models\Sede;
use App\Models\Tarifario;
use App\Models\Unidad;
use App\Models\User;
use App\Services\AgregadorDePresupuestoALaCuenta;
use App\Services\CotizadorDePresupuesto;
use App\Services\RegistradorDePacientes;
use Database\Seeders\MatrizDePermisosSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/*
|--------------------------------------------------------------------------
| LA COTIZACIÓN (Mauricio, 3-dic-2026)
|--------------------------------------------------------------------------
|
| «Que se pueda crear la cotización a nombre de x paciente sin una
| plantilla y que se pueda imprimir… a veces piden cotización solo por
| exámenes… y que esté un toggle de vigente, enviado, anulado».
|
| Lo que este archivo cuida:
|
|   · que se cotice a nombre de alguien sin registrarlo, y que la base no
|     deje un presupuesto sin a nombre de quién, ni con los dos;
|   · que lo que no es de un paciente no llegue a una cuenta;
|   · Vigente ⇄ Enviado, y Anulado sin vuelta;
|   · que el papel salga y que lo abra solo quien puede;
|   · que caja, laboratorio y consulta externa coticen.
|
| ⚠️ Los ayudantes tienen nombres propios: con `--parallel` dos iguales en
| archivos distintos chocan (§9.M5).
*/

function contadoDeLaCotizacion(): Convenio
{
    $contado = Convenio::query()->where('codigo', Convenio::CODIGO_CONTADO)->first();

    return $contado instanceof Convenio ? $contado : Convenio::factory()->contado()->create();
}

function cotizacionAUnNombre(?Sede $sede = null, string $nombre = 'juan  perez', ?string $telefono = ' 9876-5432 '): Presupuesto
{
    return app(CotizadorDePresupuesto::class)->abrirBorrador(
        expediente: null,
        convenio: contadoDeLaCotizacion(),
        sede: $sede ?? Sede::factory()->create(),
        titulo: 'cotización',
        aNombreDe: $nombre,
        telefono: $telefono,
    );
}

function renglonDeLaCotizacion(Presupuesto $cotizacion, string $texto, string $monto): PresupuestoLinea
{
    $linea = PresupuestoLinea::factory()->create([
        'presupuesto_id'  => $cotizacion->id,
        'orden'           => 10,
        'texto'           => $texto,
        'precio_unitario' => $monto,
        'bruto'           => $monto,
        'subtotal'        => $monto,
        'base_exenta'     => $monto,
        'total'           => $monto,
    ]);

    app(CotizadorDePresupuesto::class)->recalcular($cotizacion);

    return $linea;
}

/**
 * @param numeric-string $precio
 * @param array<string, mixed> $atributos
 */
function itemCotizable(string $nombre, string $precio, array $atributos = []): Item
{
    $item = Item::factory()->create(['nombre' => $nombre, ...$atributos]);

    Tarifario::factory()->delItem($item)->a($precio)->create();

    return $item;
}

/**
 * La cotización se vuelve a leer de la base, como la abre la página: el
 * modelo que devuelve `create()` no trae los ceros que pone PostgreSQL
 * (`total_descuento`, `total`, `lineas`) y el panel los lee (§9.C6).
 */
function elModalDeRenglones(Presupuesto $cotizacion): mixed
{
    return Livewire::test(RenglonesRelationManager::class, [
        'ownerRecord' => $cotizacion->fresh(),
        'pageClass'   => EditPresupuesto::class,
    ])->mountTableAction('agregar_del_catalogo');
}

function quienCotiza(string $rol, Sede $sede): User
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

function errorDeLaBase(Closure $escritura): string
{
    try {
        $escritura();
    } catch (QueryException $e) {
        return $e->getMessage();
    }

    return 'no falló';
}

/*
|--------------------------------------------------------------------------
| A nombre de quién
|--------------------------------------------------------------------------
*/

it('se cotiza a nombre de alguien sin registrarlo, con su telefono', function (): void {
    $cotizacion = cotizacionAUnNombre();

    expect($cotizacion->expediente_id)->toBeNull()
        ->and($cotizacion->persona_id)->toBeNull()
        ->and($cotizacion->a_nombre_de)->toBe('JUAN PEREZ')
        ->and($cotizacion->telefono)->toBe('9876-5432')
        ->and($cotizacion->titulo)->toBe('COTIZACIÓN')
        ->and($cotizacion->nombreDelCliente())->toBe('JUAN PEREZ')
        ->and($cotizacion->esDeUnPaciente())->toBeFalse()
        ->and($cotizacion->etiquetaDelEstado())->toBe('Vigente');
});

it('nace con la fecha hasta la que vale el papel', function (): void {
    $this->travelTo(now()->setDate(2026, 12, 3)->setTime(10, 0));

    $cotizacion = cotizacionAUnNombre();

    expect($cotizacion->vence_el?->toDateString())->toBe('2026-12-18');
})->note('Quince días, los de `sihla.presupuesto.dias_vigencia_por_defecto`, si no hay plantilla que diga otra cosa.');

it('sin paciente y sin nombre no se abre', function (): void {
    expect(fn () => cotizacionAUnNombre(nombre: '  '))
        ->toThrow(PresupuestoException::class);

    expect(Presupuesto::query()->count())->toBe(0);
});

it('al elegir al paciente registrado se va el nombre suelto, y la persona sigue al expediente', function (): void {
    $cotizacion = cotizacionAUnNombre();
    $expediente = Expediente::factory()->create();

    $cotizacion = app(CotizadorDePresupuesto::class)->cambiarDatos(
        presupuesto: $cotizacion,
        expediente: $expediente,
        convenio: contadoDeLaCotizacion(),
        titulo: 'cotización de exámenes',
        aNombreDe: 'NO SE GUARDA',
        telefono: '0000-0000',
    );

    expect($cotizacion->expediente_id)->toBe($expediente->id)
        ->and($cotizacion->persona_id)->toBe($expediente->persona_id)
        ->and($cotizacion->a_nombre_de)->toBeNull()
        ->and($cotizacion->telefono)->toBeNull()
        ->and($cotizacion->titulo)->toBe('COTIZACIÓN DE EXÁMENES');
});

it('🔴 la base no deja un presupuesto sin a nombre de quien', function (): void {
    $cotizacion = cotizacionAUnNombre();

    expect(errorDeLaBase(fn () => DB::table('presupuestos')
        ->where('id', $cotizacion->id)
        ->update(['a_nombre_de' => '  '])))
        ->toContain('presupuestos_tiene_a_quien');
});

it('🔴 ni a nombre de un paciente y de un nombre suelto a la vez', function (): void {
    $presupuesto = Presupuesto::factory()->create();

    expect(errorDeLaBase(fn () => DB::table('presupuestos')
        ->where('id', $presupuesto->id)
        ->update(['a_nombre_de' => 'OTRA PERSONA'])))
        ->toContain('presupuestos_paciente_o_nombre');
});

it('🔴 lo que no es de un paciente no llega a una cuenta', function (): void {
    $cotizacion = cotizacionAUnNombre();

    expect(errorDeLaBase(fn () => DB::table('presupuestos')
        ->where('id', $cotizacion->id)
        ->update([
            'estado'     => EstadoPresupuesto::Agregado->value,
            'emitido_en' => now(),
            'vence_el'   => now()->addDays(15)->toDateString(),
        ])))
        ->toContain('presupuestos_a_la_cuenta_con_paciente');

    expect(fn () => app(AgregadorDePresupuestoALaCuenta::class)->sincronizar($cotizacion))
        ->toThrow(PresupuestoException::class, 'no es un paciente registrado');
})->note('El servicio dice qué hacer: registrarlo, abrirle la cuenta y elegirla en «Agregar a la cuenta».');

/*
|--------------------------------------------------------------------------
| Vigente · Enviado · Anulado
|--------------------------------------------------------------------------
*/

it('enviado guarda cuando y quien, y volver a vigente lo borra', function (): void {
    $cotizacion = cotizacionAUnNombre();
    $cajera = User::factory()->create();
    $cotizador = app(CotizadorDePresupuesto::class);

    $cotizacion = $cotizador->marcarEnviado($cotizacion, $cajera->id, now());

    expect($cotizacion->fueEnviado())->toBeTrue()
        ->and($cotizacion->enviado_por)->toBe($cajera->id)
        ->and($cotizacion->estado)->toBe(EstadoPresupuesto::Borrador)
        ->and($cotizacion->etiquetaDelEstado())->toBe('Enviado')
        ->and($cotizacion->colorDelEstado())->toBe('info');

    $cotizacion = $cotizador->volverAVigente($cotizacion);

    expect($cotizacion->fueEnviado())->toBeFalse()
        ->and($cotizacion->enviado_por)->toBeNull()
        ->and($cotizacion->etiquetaDelEstado())->toBe('Vigente');
})->note('Enviado es una marca sobre la vigente: se sigue corrigiendo y se puede agregar a la cuenta igual.');

it('una anulada no se marca enviada ni vuelve a vigente', function (): void {
    $cotizacion = cotizacionAUnNombre();
    $cotizacion->update([
        'estado'           => EstadoPresupuesto::Anulado,
        'anulado_en'       => now(),
        'motivo_anulacion' => 'LA PERSONA NO VOLVIÓ',
    ]);
    $cotizador = app(CotizadorDePresupuesto::class);

    expect(fn () => $cotizador->marcarEnviado($cotizacion, null, now()))->toThrow(PresupuestoException::class)
        ->and(fn () => $cotizador->volverAVigente($cotizacion))->toThrow(PresupuestoException::class);
});

it('los botones de la cotizacion marcan enviada y anulan con motivo', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = cotizacionAUnNombre($sede);
    quienCotiza('caja', $sede);

    Livewire::test(EditPresupuesto::class, ['record' => $cotizacion->getRouteKey()])
        ->callAction('marcarEnviado')
        ->assertHasNoActionErrors();

    expect($cotizacion->refresh()->fueEnviado())->toBeTrue();

    Livewire::test(EditPresupuesto::class, ['record' => $cotizacion->getRouteKey()])
        ->callAction('anularCotizacion', data: ['motivo_anulacion' => 'la persona no volvió'])
        ->assertHasNoActionErrors();

    $cotizacion->refresh();

    expect($cotizacion->estado)->toBe(EstadoPresupuesto::Anulado)
        ->and($cotizacion->motivo_anulacion)->toBe('LA PERSONA NO VOLVIÓ');
});

/*
|--------------------------------------------------------------------------
| Desde la pantalla
|--------------------------------------------------------------------------
*/

it('se crea desde la pantalla con solo el nombre, sin plantilla', function (): void {
    $sede = Sede::factory()->create();
    $contado = contadoDeLaCotizacion();
    quienCotiza('laboratorio', $sede);

    Livewire::test(CreatePresupuesto::class)
        ->fillForm([
            'para_quien'  => PresupuestoForm::A_UN_NOMBRE,
            'a_nombre_de' => 'maria lopez',
            'telefono'    => '9988-7766',
            'convenio_id' => $contado->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $cotizacion = Presupuesto::query()->latest('id')->first();

    expect($cotizacion)->toBeInstanceOf(Presupuesto::class);

    assert($cotizacion instanceof Presupuesto);

    expect($cotizacion->a_nombre_de)->toBe('MARIA LOPEZ')
        ->and($cotizacion->expediente_id)->toBeNull()
        ->and($cotizacion->telefono)->toBe('9988-7766')
        ->and($cotizacion->titulo)->toBe(PresupuestoForm::TITULO_POR_DEFECTO)
        ->and($cotizacion->plantilla_id)->toBeNull();
});

/*
|--------------------------------------------------------------------------
| Agregar como en la cuenta
|--------------------------------------------------------------------------
*/

it('se agrega con el buscador: tres letras, Agregar, y el modal se queda abierto para el siguiente', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = cotizacionAUnNombre($sede);
    itemCotizable('ELECTROCARDIOGRAMA EN REPOSO', '650.0000');
    quienCotiza('laboratorio', $sede);

    $modal = elModalDeRenglones($cotizacion)
        ->setTableActionData(['escaneo' => 'electrocardiograma'])
        ->callMountedTableAction();

    $cotizacion->refresh();

    expect($cotizacion->lineas)->toBe(1)
        ->and($cotizacion->total)->toBe('650.00')
        ->and($cotizacion->detalle()->first()?->texto)->toBe('ELECTROCARDIOGRAMA EN REPOSO')
        ->and($modal->get('mountedActions'))->not->toBeEmpty();
})->note('Mauricio, 3-dic-2026: «que sea más rápido y eficiente, así como el agregar a cuenta». Con un solo resultado se elige solo, y «Agregar» deja el modal abierto.');

it('🔴 un medicamento con stock infinito se cotiza aunque no tenga existencia', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = cotizacionAUnNombre($sede);
    $medicamento = itemCotizable('AMOXICILINA 500MG CAPSULA', '15.0000', [
        'tipo'                   => TipoItem::Medicamento,
        'se_almacena'            => true,
        'stock_infinito'         => true,
        'unidad_dispensacion_id' => Unidad::factory(),
    ]);
    quienCotiza('caja', $sede);

    elModalDeRenglones($cotizacion)
        ->setTableActionData(['escaneo' => $medicamento->codigo])
        ->setTableActionData(['cantidad' => 3])
        ->callMountedTableAction();

    $cotizacion->refresh();

    expect($cotizacion->lineas)->toBe(1)
        ->and($cotizacion->total)->toBe('45.00');
})->note('El tope en la existencia (26-ago-2026) es para lo que lleva existencia de verdad. Con stock infinito no hay existencia que contar, y el tope no dejaba cotizar ningún medicamento en producción.');

/*
|--------------------------------------------------------------------------
| Pasarla a la cuenta (Mauricio, 3-dic-2026)
|--------------------------------------------------------------------------
|
| «El botón de guardar datos es solo cuando la cotización se pasa a
| cuenta, y ahí sí pide que registre correctamente al paciente». El
| paciente se registra y la cuenta se abre donde siempre; «Agregar a la
| cuenta» pide su cuenta abierta y amarra la cotización en el mismo paso.
*/

it('al pasarla a la cuenta pide la cuenta abierta y la amarra al paciente en el mismo paso', function (): void {
    $cuenta = unaCuentaCon(contadoDeLaCotizacion());
    $sede = Sede::query()->findOrFail($cuenta->sede_id);
    $cotizacion = cotizacionAUnNombre($sede, 'juan perez');
    renglonDeLaCotizacion($cotizacion, 'HEMOGRAMA', '380.00');
    quienCotiza('caja', $sede);

    Livewire::test(EditPresupuesto::class, ['record' => $cotizacion->getRouteKey()])
        ->callAction('agregar_a_la_cuenta', data: ['cuenta_id' => $cuenta->id])
        ->assertHasNoActionErrors();

    $cotizacion->refresh();
    $ingreso = Encuentro::query()->findOrFail($cuenta->encuentro_id);

    expect($cotizacion->estado)->toBe(EstadoPresupuesto::Agregado)
        ->and($cotizacion->encuentro_id)->toBe($ingreso->id)
        ->and($cotizacion->persona_id)->toBe($ingreso->persona_id)
        ->and($cotizacion->expediente_id)->toBe($ingreso->expediente_id)
        ->and($cotizacion->a_nombre_de)->toBeNull()
        ->and(app(AgregadorDePresupuestoALaCuenta::class)->cargoVigente($cotizacion)?->cuenta_id)->toBe($cuenta->id);
});

it('🔴 la cotizacion de un paciente no se pasa a la cuenta de otro', function (): void {
    $cuentaDeOtro = unaCuentaCon(contadoDeLaCotizacion());
    $sede = Sede::query()->findOrFail($cuentaDeOtro->sede_id);
    $cotizacion = app(CotizadorDePresupuesto::class)->abrirBorrador(
        expediente: Expediente::factory()->create(['sede_id' => $sede->id]),
        convenio: contadoDeLaCotizacion(),
        sede: $sede,
        titulo: 'cotización',
    );
    renglonDeLaCotizacion($cotizacion, 'HEMOGRAMA', '380.00');

    expect(fn () => app(AgregadorDePresupuestoALaCuenta::class)->agregarEn($cotizacion, $cuentaDeOtro))
        ->toThrow(PresupuestoException::class, 'Elegí una cuenta de ese paciente');

    $cotizacion->refresh();

    expect($cotizacion->encuentro_id)->toBeNull()
        ->and($cotizacion->estado)->toBe(EstadoPresupuesto::Borrador);
});

it('si no esta registrado, se registra ahi mismo con el nombre de la cotizacion y se le abre la cuenta', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = cotizacionAUnNombre($sede, 'juan perez');
    renglonDeLaCotizacion($cotizacion, 'HEMOGRAMA', '380.00');
    quienCotiza('caja', $sede);

    /*
     * Los nombres no se escriben: vienen repartidos del nombre de la
     * cotización. Solo se completa lo que falta.
     */
    Livewire::test(EditPresupuesto::class, ['record' => $cotizacion->getRouteKey()])
        ->callAction('agregar_a_la_cuenta', data: [
            'como'             => 'nuevo',
            'fecha_nacimiento' => '1990-05-10',
            'sexo_biologico'   => 'masculino',
            'tipo'             => 'ambulatorio',
        ])
        ->assertHasNoActionErrors();

    $cotizacion->refresh();
    $persona = Persona::query()->findOrFail($cotizacion->persona_id);
    $cuenta = Cuenta::query()->where('encuentro_id', $cotizacion->encuentro_id)->firstOrFail();

    expect($cotizacion->estado)->toBe(EstadoPresupuesto::Agregado)
        ->and($persona->nombreCompleto())->toBe('JUAN PEREZ')
        ->and($persona->fecha_nacimiento?->toDateString())->toBe('1990-05-10')
        ->and($cuenta->sede_id)->toBe($sede->id)
        ->and($cuenta->convenio_id)->toBe($cotizacion->convenio_id)
        ->and(app(AgregadorDePresupuestoALaCuenta::class)->cargoVigente($cotizacion)?->cuenta_id)->toBe($cuenta->id);
})->note('Mauricio, 3-dic-2026: «si no está registrado debería poder registrarse de forma rápida ahí».');

it('si ya esta registrado y no tiene cuenta, se le abre ahi mismo', function (): void {
    $sede = Sede::factory()->create();
    $persona = Persona::factory()->create();
    $cotizacion = cotizacionAUnNombre($sede);
    renglonDeLaCotizacion($cotizacion, 'HEMOGRAMA', '380.00');
    quienCotiza('caja', $sede);

    Livewire::test(EditPresupuesto::class, ['record' => $cotizacion->getRouteKey()])
        ->callAction('agregar_a_la_cuenta', data: [
            'como'       => 'registrado',
            'persona_id' => $persona->id,
            'tipo'       => 'ambulatorio',
        ])
        ->assertHasNoActionErrors();

    $cotizacion->refresh();

    expect($cotizacion->estado)->toBe(EstadoPresupuesto::Agregado)
        ->and($cotizacion->persona_id)->toBe($persona->id)
        ->and($cotizacion->expediente_id)->not->toBeNull()
        ->and($cotizacion->a_nombre_de)->toBeNull();
});

it('🔴 registrarlo no crea un duplicado: si el DNI ya existe, avisa y no toca nada', function (): void {
    $sede = Sede::factory()->create();
    app(RegistradorDePacientes::class)->registrar(new DatosDePaciente(
        primerNombre: 'Juan',
        primerApellido: 'Perez',
        fechaNacimiento: now()->setDate(1990, 5, 10),
        documentos: [new DocumentoDeIdentidad(TipoIdentificador::Dni, '0801199012345', esPrincipal: true)],
    ), $sede);
    $cotizacion = cotizacionAUnNombre($sede);
    renglonDeLaCotizacion($cotizacion, 'HEMOGRAMA', '380.00');
    quienCotiza('caja', $sede);
    $antes = Persona::query()->count();

    Livewire::test(EditPresupuesto::class, ['record' => $cotizacion->getRouteKey()])
        ->callAction('agregar_a_la_cuenta', data: [
            'como'             => 'nuevo',
            'fecha_nacimiento' => '1990-05-10',
            'sexo_biologico'   => 'masculino',
            'dni'              => '0801-1990-12345',
            'tipo'             => 'ambulatorio',
        ])
        ->assertActionMounted('agregar_a_la_cuenta');

    $cotizacion->refresh();

    expect(Persona::query()->count())->toBe($antes)
        ->and($cotizacion->estado)->toBe(EstadoPresupuesto::Borrador)
        ->and($cotizacion->persona_id)->toBeNull()
        ->and(Cuenta::query()->count())->toBe(0);
})->note('Pasa por el mismo detector de duplicados que «Pacientes» (§8.2-5): el modal se queda abierto para elegirlo en «Está registrado».');

it('🔴 ni a una cuenta que ya se cerro', function (): void {
    $cuenta = unaCuentaCon(contadoDeLaCotizacion());
    $sede = Sede::query()->findOrFail($cuenta->sede_id);
    $cotizacion = cotizacionAUnNombre($sede);
    renglonDeLaCotizacion($cotizacion, 'HEMOGRAMA', '380.00');
    DB::table('cuentas')->where('id', $cuenta->id)->update(['estado' => 'cerrada', 'cerrada_en' => now()]);

    expect(fn () => app(AgregadorDePresupuestoALaCuenta::class)->agregarEn($cotizacion, $cuenta))
        ->toThrow(PresupuestoException::class, 'ya no está abierta');

    expect($cotizacion->refresh()->a_nombre_de)->toBe('JUAN PEREZ');
});

/*
|--------------------------------------------------------------------------
| El papel
|--------------------------------------------------------------------------
*/

it('se imprime con el nombre, los renglones y el total', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = cotizacionAUnNombre($sede);
    renglonDeLaCotizacion($cotizacion, 'HEMOGRAMA', '380.00');
    quienCotiza('laboratorio', $sede);

    $this->get(route('presupuestos.imprimir', $cotizacion))
        ->assertOk()
        ->assertSee('COTIZACIÓN')
        ->assertSee('JUAN PEREZ')
        ->assertSee('9876-5432')
        ->assertSee('HEMOGRAMA')
        ->assertSee('380.00')
        ->assertSee('ESTE DOCUMENTO NO ES UNA FACTURA');
});

it('🔴 el papel lo abre solo quien puede ver el presupuesto', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = cotizacionAUnNombre($sede);
    quienCotiza('bodega', $sede);

    $this->get(route('presupuestos.imprimir', $cotizacion))->assertForbidden();
});

it('imprimirla la marca como enviada', function (): void {
    $sede = Sede::factory()->create();
    $cotizacion = cotizacionAUnNombre($sede);
    $cajera = quienCotiza('caja', $sede);

    /*
     * El modal se queda abierto para que salga el diálogo de impresión
     * (`halt()`). No tiene formulario: `assertHasNoActionErrors()`
     * buscaría uno y revienta.
     */
    Livewire::test(EditPresupuesto::class, ['record' => $cotizacion->getRouteKey()])
        ->callAction('imprimir')
        ->assertActionMounted('imprimir');

    $cotizacion->refresh();

    expect($cotizacion->fueEnviado())->toBeTrue()
        ->and($cotizacion->enviado_por)->toBe($cajera->id);
})->note('Mauricio, 3-dic-2026: «una vez se imprima, cambia a estado enviada».');

it('la lista abre en Vigentes', function (): void {
    quienCotiza('caja', Sede::factory()->create());

    Livewire::test(ListPresupuestos::class)->assertSet('activeTab', 'vigentes');
});

/*
|--------------------------------------------------------------------------
| Quién cotiza
|--------------------------------------------------------------------------
*/

it('caja, laboratorio y consulta externa cotizan; bodega no', function (string $rol, bool $cotiza): void {
    quienCotiza($rol, Sede::factory()->create());

    expect(PresupuestoResource::canAccess())->toBe($cotiza, "{$rol} y Presupuestos")
        ->and(Gate::allows('create', Presupuesto::class))->toBe($cotiza, "{$rol} crea cotizaciones");
})->with([
    'caja'             => ['caja', true],
    'laboratorio'      => ['laboratorio', true],
    'consulta externa' => ['consulta_externa', true],
    'bodega'           => ['bodega', false],
]);

it('las plantillas siguen siendo de direccion', function (string $rol): void {
    quienCotiza($rol, Sede::factory()->create());

    expect(Gate::allows('create', PlantillaPresupuesto::class))->toBeFalse();
})->with(['caja', 'laboratorio', 'consulta_externa'])
    ->note('«Guardar como plantilla» se esconde para ellos: un botón que se ve y contesta 403 es peor que no verlo.');
