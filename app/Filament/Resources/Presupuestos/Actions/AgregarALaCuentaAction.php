<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\Actions;

use App\Domain\Enums\EstadoCuenta;
use App\Domain\Enums\EstadoPresupuesto;
use App\Domain\Enums\SexoBiologico;
use App\Domain\Enums\TipoEncuentro;
use App\Domain\Enums\TipoIdentificador;
use App\Domain\Exceptions\PosibleDuplicadoException;
use App\Domain\Exceptions\ValueObjectInvalidoException;
use App\Domain\ValueObjects\Coincidencia;
use App\Domain\ValueObjects\DatosDePaciente;
use App\Domain\ValueObjects\DocumentoDeIdentidad;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Cuenta;
use App\Models\Persona;
use App\Models\Presupuesto;
use App\Services\AgregadorDePresupuestoALaCuenta;
use App\Support\FichaDelPaciente;
use App\Support\NombreEscrito;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

/**
 * Pone el paquete en la cuenta del paciente (ADR-0009).
 *
 * A partir de acá la cuenta muestra «APENDICECTOMIA · L 40,000» y ese
 * monto sigue al presupuesto: cada vez que se toca un renglón, el cargo
 * se vuelve a asentar con el total nuevo.
 *
 * ─────────────────────────────────────────────────────────────────────
 * SIN INGRESO, PREGUNTA A QUÉ CUENTA VA (Mauricio, 3-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * La cotización que se hizo a nombre de alguien —nombre y teléfono,
 * nada más— llega acá sin paciente. El modal ofrece tres caminos, y los
 * tres terminan con la cotización en la cuenta en el mismo paso:
 *
 *   · «Tiene cuenta abierta»: se elige la cuenta.
 *   · «Está registrado»: se elige al paciente y se le abre la cuenta.
 *   · «Registrarlo»: nombres, apellidos, nacimiento y sexo —el nombre de
 *     la cotización ya viene repartido—, y se registra y se le abre la
 *     cuenta. «Si no está registrado debería poder registrarse de forma
 *     rápida ahí.» Pasa por el mismo detector de duplicados que
 *     «Pacientes»: si se parece a alguien, avisa y no lo crea.
 *
 * La cuenta nueva se abre con el pagador de la cotización: los precios
 * se cotizaron con ese. Se cambia después en «Cuentas abiertas».
 *
 * Si la cotización ya era de un paciente, no se registra a nadie: se
 * elige una de sus cuentas o se le abre una.
 */
class AgregarALaCuentaAction
{
    private const TIENE_CUENTA = 'cuenta';

    private const REGISTRADO = 'registrado';

    private const NUEVO = 'nuevo';

    public static function make(): Action
    {
        return Action::make('agregar_a_la_cuenta')
            ->label(fn (Presupuesto $record): string => $record->estado === EstadoPresupuesto::Borrador
                ? 'Agregar a la cuenta'
                : 'Reponer en la cuenta')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            /*
             * 🔴 LA VERDAD ES EL CARGO, NO EL ESTADO.
             *
             * Preguntar por `estado === Borrador` esconde el botón en dos
             * casos donde SÍ hace falta: un presupuesto que quedó marcado
             * como agregado sin que exista el cargo (dato heredado del
             * rename de «emitido»), y uno cuyo cargo alguien anuló.
             *
             * En los dos, la cuenta no tiene el paquete y no habría forma
             * de ponerlo. Se pregunta por lo que se puede verificar: si
             * hay un cargo vivo de este presupuesto.
             */
            ->visible(fn (Presupuesto $record): bool => $record->estado->esEditable()
                && app(AgregadorDePresupuestoALaCuenta::class)->cargoVigente($record) === null)
            ->modalHeading(fn (Presupuesto $record): string => self::pideLaCuenta($record)
                ? '¿A qué cuenta va?'
                : 'Agregar el paquete a la cuenta del paciente')
            ->modalDescription(fn (Presupuesto $record): string => self::pideLaCuenta($record)
                ? 'Elegí su cuenta abierta, abrísela o registralo acá mismo.'
                : 'La cuenta va a mostrar un solo renglón con el nombre y el total. Lo que se consuma y esté presupuestado no se le vuelve a cobrar; lo que no estaba, se cobra aparte y avisa.')
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->modalWidth(fn (Presupuesto $record): string => self::pideLaCuenta($record) ? '3xl' : '2xl')
            ->modalSubmitActionLabel('Agregar')
            ->fillForm(fn (Presupuesto $record): array => self::pideLaCuenta($record) ? [
                'como'     => self::caminoInicial($record),
                'tipo'     => TipoEncuentro::Ambulatorio->value,
                'telefono' => $record->telefono,
                ...NombreEscrito::enPartes($record->a_nombre_de),
            ] : [])
            ->schema(fn (Presupuesto $record): array => self::pideLaCuenta($record) ? self::preguntas($record) : [])
            ->action(function (Presupuesto $record, array $data, Action $action): void {
                abort_unless(Gate::allows('update', $record), 403);

                $agregador = app(AgregadorDePresupuestoALaCuenta::class);

                try {
                    $como = $data['como'] ?? null;

                    $cargo = match (true) {
                        ! self::pideLaCuenta($record) => $agregador->sincronizar($record),
                        $como === self::NUEVO         => $agregador->registrarYAgregar($record, self::datosDelPaciente($data), self::tipoDe($data)),
                        $como === self::REGISTRADO    => $agregador->abrirCuentaYAgregar($record, self::pacienteElegido($record, $data), self::tipoDe($data)),
                        default                       => $agregador->agregarEn($record, self::cuentaElegida($data)),
                    };
                } catch (PosibleDuplicadoException $e) {
                    /*
                     * No es un error: es información para decidir. Se
                     * dicen los candidatos y el modal se queda abierto
                     * para elegirlo en «Está registrado».
                     */
                    Notification::make()
                        ->warning()
                        ->persistent()
                        ->title('Ya parece estar registrado')
                        ->body(
                            $e->coincidencias->map(fn (Coincidencia $c): string => $c->resumen())->implode(' | ')
                            .'  ·  Si es esa persona, elegila en «Está registrado».'
                        )
                        ->send();

                    $action->halt();

                    return;
                } catch (ValueObjectInvalidoException $e) {
                    Notification::make()
                        ->danger()
                        ->title('El DNI no es válido')
                        ->body($e->getMessage())
                        ->send();

                    $action->halt();

                    return;
                } catch (Throwable $e) {
                    /*
                     * El mensaje del Service ya dice qué hacer —elegir
                     * otra cuenta, cerrar la que tiene—. Mostrarlo tal cual
                     * es más útil que un «ocurrió un error».
                     */
                    Notification::make()
                        ->danger()
                        ->title('No se pudo agregar')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();

                    return;
                }

                if ($cargo === null) {
                    Notification::make()
                        ->warning()
                        ->title('El presupuesto no tiene nada que cobrar')
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Agregado a la cuenta')
                    ->body('Desde ahora el monto de la cuenta sigue a este presupuesto: si cambiás un renglón, se actualiza solo.')
                    ->send();
            });
    }

    /**
     * ¿Hay que elegir la cuenta? Cuando el presupuesto no está amarrado a
     * un ingreso con su cuenta abierta: la cotización sin paciente, la del
     * paciente que todavía no estaba internado, o la de un ingreso que ya
     * se cerró.
     */
    private static function pideLaCuenta(Presupuesto $presupuesto): bool
    {
        return app(AgregadorDePresupuestoALaCuenta::class)->cuentaAbiertaDelIngreso($presupuesto) === null;
    }

    /**
     * @return array<int, mixed>
     */
    private static function preguntas(Presupuesto $presupuesto): array
    {
        $esDeUnPaciente = $presupuesto->persona_id !== null;

        $caminos = $esDeUnPaciente
            ? [self::TIENE_CUENTA => 'Tiene cuenta abierta', self::REGISTRADO => 'Abrirle la cuenta']
            : [self::TIENE_CUENTA => 'Tiene cuenta abierta', self::REGISTRADO => 'Está registrado', self::NUEVO => 'Registrarlo'];

        $abrirCuenta = fn (Get $get): bool => in_array($get('como'), [self::REGISTRADO, self::NUEVO], true);

        return [
            ToggleButtons::make('como')
                ->hiddenLabel()
                ->options($caminos)
                ->icons([
                    self::TIENE_CUENTA => Heroicon::OutlinedFolderOpen,
                    self::REGISTRADO   => Heroicon::OutlinedUser,
                    self::NUEVO        => Heroicon::OutlinedUserPlus,
                ])
                ->grouped()
                ->required()
                ->live(),

            Select::make('cuenta_id')
                ->label('Cuenta abierta')
                ->required()
                ->searchable()
                ->native(false)
                ->placeholder('Buscá por nombre, cuenta o expediente')
                ->noSearchResultsMessage('No hay una cuenta abierta así. Abrísela o registralo con los botones de arriba.')
                ->options(fn (): array => self::cuentasAbiertasPara($presupuesto))
                ->in(fn (): array => array_keys(self::cuentasAbiertasPara($presupuesto)))
                ->validationMessages([
                    'required' => 'Elegí la cuenta del paciente.',
                    'in'       => 'Esa cuenta ya no está abierta.',
                ])
                ->visible(fn (Get $get): bool => $get('como') === self::TIENE_CUENTA),

            Placeholder::make('el_paciente')
                ->label('Paciente')
                ->content($presupuesto->nombreDelCliente())
                ->visible(fn (Get $get): bool => $esDeUnPaciente && $get('como') === self::REGISTRADO),

            /*
             * Los dos homónimos se distinguen por la fecha de nacimiento y
             * el documento, que salen debajo de cada nombre (§9.D3).
             */
            Select::make('persona_id')
                ->label('Paciente')
                ->required()
                ->searchable()
                ->native(false)
                ->allowHtml()
                ->placeholder('Buscá por nombre, apellido o número de expediente')
                ->searchPrompt('Escribí el nombre, el apellido o el número de expediente')
                ->noSearchResultsMessage('No aparece nadie así. Revisá cómo se escribe; si de verdad no está, usá «Registrarlo».')
                ->getSearchResultsUsing(fn (string $search): array => self::pacientesQueSeLlaman($search))
                ->getOptionLabelUsing(fn (mixed $value): ?string => is_numeric($value)
                    ? e((string) Persona::query()->find((int) $value)?->nombreCompleto())
                    : null)
                ->visible(fn (Get $get): bool => ! $esDeUnPaciente && $get('como') === self::REGISTRADO),

            Grid::make(['default' => 1, 'sm' => 2])
                ->visible(fn (Get $get): bool => $get('como') === self::NUEVO)
                ->schema([
                    CampoMayusculas::make('primer_nombre')
                        ->label('Primer nombre')
                        ->required()
                        ->maxLength(60),

                    CampoMayusculas::make('segundo_nombre')
                        ->label('Segundo nombre')
                        ->maxLength(60),

                    CampoMayusculas::make('primer_apellido')
                        ->label('Primer apellido')
                        ->required()
                        ->maxLength(60),

                    CampoMayusculas::make('segundo_apellido')
                        ->label('Segundo apellido')
                        ->maxLength(60),

                    /*
                     * Nativo: deja teclear la fecha de corrido, como en
                     * «Pacientes». La fecha decide el descuento de ley de
                     * la tercera y cuarta edad, por eso es obligatoria.
                     */
                    DatePicker::make('fecha_nacimiento')
                        ->label('Fecha de nacimiento')
                        ->native()
                        ->required()
                        ->maxDate(now())
                        ->minDate(now()->subYears(130)),

                    ToggleButtons::make('sexo_biologico')
                        ->label('Sexo')
                        ->options([
                            SexoBiologico::Femenino->value  => 'Femenino',
                            SexoBiologico::Masculino->value => 'Masculino',
                        ])
                        ->grouped()
                        ->required(),

                    TextInput::make('dni')
                        ->label('DNI')
                        ->hint('Opcional')
                        ->placeholder('0801-1990-12345')
                        ->mask('9999-9999-99999')
                        ->maxLength(20),

                    TextInput::make('telefono')
                        ->label('Teléfono')
                        ->tel()
                        ->placeholder('9999-9999')
                        ->maxLength(30),
                ]),

            Select::make('tipo')
                ->label('Tipo de atención')
                ->options(TipoEncuentro::opciones())
                ->required()
                ->native(false)
                ->selectablePlaceholder(false)
                ->helperText('La cuenta se abre con el pagador de la cotización ('.$presupuesto->convenio->nombre.'). Si hace falta, se cambia después en «Cuentas abiertas».')
                ->visible($abrirCuenta),
        ];
    }

    /**
     * Si la cotización ya es de un paciente: su cuenta abierta, o
     * abrírsela. Si no: elegir su cuenta, que es lo más común cuando
     * vuelve a hacerse lo cotizado.
     */
    private static function caminoInicial(Presupuesto $presupuesto): string
    {
        if ($presupuesto->persona_id !== null && self::cuentasAbiertasPara($presupuesto) === []) {
            return self::REGISTRADO;
        }

        return self::TIENE_CUENTA;
    }

    /**
     * Las cuentas abiertas de la sede de la cotización —solo las de su
     * paciente, si ya tiene uno—, las más recientes primero. Son pocas
     * (las de quienes están en el hospital ahora), así que van todas y se
     * buscan en el navegador.
     *
     * El rótulo lleva el nombre, la cuenta y el expediente: dos homónimos
     * no se ven iguales (§9.D3).
     *
     * @return array<int, string>
     */
    private static function cuentasAbiertasPara(Presupuesto $presupuesto): array
    {
        $cuentas = Cuenta::query()
            ->where('estado', EstadoCuenta::Abierta->value)
            ->where('sede_id', $presupuesto->sede_id)
            ->when(
                $presupuesto->persona_id !== null,
                fn (Builder $consulta): Builder => $consulta->whereHas(
                    'encuentro',
                    fn (Builder $ingreso): Builder => $ingreso->where('persona_id', $presupuesto->persona_id),
                ),
            )
            /*
             * Con los dados de baja: una fusión de duplicados no puede
             * dejar sin nombre a quien sigue internado (§9.M33).
             */
            ->with([
                'encuentro.persona'    => fn ($relacion) => $relacion->withTrashed(),
                'encuentro.expediente' => fn ($relacion) => $relacion->withTrashed(),
            ])
            ->orderByDesc('abierta_en')
            ->limit(300)
            ->get();

        $opciones = [];

        foreach ($cuentas as $cuenta) {
            $ingreso = $cuenta->encuentro;

            $opciones[(int) $cuenta->id] = $ingreso->persona->nombreCompleto()
                .' · Cuenta '.$cuenta->numero
                .' · Exp. '.$ingreso->expediente->numero;
        }

        return $opciones;
    }

    /**
     * El mismo buscador de pacientes que «Abrir cuenta»: nombre, apellido
     * o expediente, con la fecha de nacimiento y el documento debajo.
     *
     * @return array<int|string, string>
     */
    private static function pacientesQueSeLlaman(string $buscado): array
    {
        $encontrados = Persona::buscar($buscado);

        /*
         * Los documentos de todos de una vez: leídos renglón por renglón
         * serían veinte consultas por tecla (§13.2).
         */
        $encontrados->load('identificadores');

        $hoy = now();
        $opciones = [];

        foreach ($encontrados as $persona) {
            $opciones[(int) $persona->id] = FichaDelPaciente::opcionDelBuscador($persona, $hoy);
        }

        return $opciones;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function cuentaElegida(array $data): Cuenta
    {
        $cuenta = is_numeric($data['cuenta_id'] ?? null) ? Cuenta::query()->find((int) $data['cuenta_id']) : null;

        if (! $cuenta instanceof Cuenta) {
            throw new RuntimeException('Elegí la cuenta abierta del paciente.');
        }

        return $cuenta;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function pacienteElegido(Presupuesto $presupuesto, array $data): Persona
    {
        $persona = $presupuesto->persona_id !== null
            ? Persona::query()->find($presupuesto->persona_id)
            : (is_numeric($data['persona_id'] ?? null) ? Persona::query()->find((int) $data['persona_id']) : null);

        if (! $persona instanceof Persona) {
            throw new RuntimeException('Elegí al paciente.');
        }

        return $persona;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function tipoDe(array $data): TipoEncuentro
    {
        return TipoEncuentro::tryFrom(is_string($data['tipo'] ?? null) ? $data['tipo'] : '') ?? TipoEncuentro::Ambulatorio;
    }

    /**
     * Lo mínimo para registrarlo bien: nombres, apellidos, nacimiento y
     * sexo. El DNI y el teléfono, si se tienen. El resto —dirección,
     * contacto— se completa después en «Pacientes».
     *
     * @param array<string, mixed> $data
     */
    private static function datosDelPaciente(array $data): DatosDePaciente
    {
        $dni = self::texto($data, 'dni');
        $nacimiento = self::texto($data, 'fecha_nacimiento');

        return new DatosDePaciente(
            primerNombre: (string) self::texto($data, 'primer_nombre'),
            primerApellido: self::texto($data, 'primer_apellido'),
            segundoNombre: self::texto($data, 'segundo_nombre'),
            segundoApellido: self::texto($data, 'segundo_apellido'),
            sexoBiologico: SexoBiologico::tryFrom((string) self::texto($data, 'sexo_biologico')) ?? SexoBiologico::Desconocido,
            fechaNacimiento: $nacimiento === null ? null : Carbon::parse($nacimiento),
            documentos: $dni === null ? [] : [new DocumentoDeIdentidad(TipoIdentificador::Dni, $dni, esPrincipal: true)],
            telefono: self::texto($data, 'telefono'),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function texto(array $data, string $clave): ?string
    {
        $valor = $data[$clave] ?? null;

        if (! is_string($valor)) {
            return null;
        }

        $valor = trim($valor);

        return $valor === '' ? null : $valor;
    }
}
