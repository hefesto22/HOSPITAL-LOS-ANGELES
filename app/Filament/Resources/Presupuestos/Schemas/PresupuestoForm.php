<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\Schemas;

use App\Domain\Enums\EstadoCuenta;
use App\Domain\Enums\EstadoPresupuesto;
use App\Domain\Enums\RangoEdad;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\ProyeccionDeLaCotizacion;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Encuentro;
use App\Models\Expediente;
use App\Models\Persona;
use App\Models\PlantillaPresupuesto;
use App\Models\Presupuesto;
use App\Models\PresupuestoLinea;
use App\Models\User;
use App\Services\ProyectorDeLaCotizacion;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * Formulario de creación del presupuesto.
 *
 * ⚠️ Los closures de Filament reciben sus argumentos POR NOMBRE
 * (`$get`, `$set`, `$state`, `$record`). Con otro nombre reciben un
 * objeto vacío del contenedor y fallan EN SILENCIO.
 *
 * Lo que se llena acá es el ENCABEZADO. Los renglones los arma
 * `CotizadorDePresupuesto` al guardar, y después se editan uno por uno
 * en el panel de abajo.
 *
 * ─────────────────────────────────────────────────────────────────────
 * EL RESUMEN ARRIBA, LOS DATOS PLEGADOS, LOS RENGLONES A LA VISTA
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio, 12-oct-2026: «que se vea más profesional y fácil de usar»,
 * y después: «se desperdicia mucho espacio». Lo que se hace en esta
 * pantalla es trabajar los renglones; los datos del encabezado se llenan
 * una vez al crear. Así que:
 *
 *   · arriba, una franja con lo que importa mientras se cotiza —estado,
 *     total, tope de la plantilla y, ya en la cuenta, lo consumido—;
 *   · los datos en una sección PLEGADA al editar, que en su título dice
 *     pagador, ingreso y plantilla sin abrirla; abierta, en tres columnas
 *     y con la explicación de cada campo en el ⓘ;
 *   · y los renglones quedan a la vista sin bajar.
 */
class PresupuestoForm
{
    /** Lo que dice el papel si nadie escribe otra cosa (3-dic-2026). */
    public const string TITULO_POR_DEFECTO = 'COTIZACIÓN';

    public const string A_UN_NOMBRE = 'nombre';

    public const string A_UN_PACIENTE = 'paciente';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Placeholder::make('resumen_del_presupuesto')
                    ->hiddenLabel()
                    ->visible(fn (mixed $record): bool => self::existe($record))
                    ->content(fn (mixed $record): HtmlString => self::resumen($record)),

                Section::make('Datos del presupuesto')
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->description(fn (mixed $record): ?string => self::enUnaLinea($record))
                    ->compact()
                    ->collapsible()
                    ->collapsed(fn (mixed $record): bool => self::existe($record))
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema([
                        /*
                         * ─────────────────────────────────────────────
                         * A NOMBRE DE QUIÉN (Mauricio, 3-dic-2026)
                         * ─────────────────────────────────────────────
                         *
                         * «A veces piden cotización solo por exámenes»:
                         * quien solo pregunta no se registra como
                         * paciente. Se escribe su nombre —y el teléfono si
                         * lo deja— y sale el papel. Si después se queda,
                         * se elige acá al paciente registrado para poder
                         * agregarlo a su cuenta.
                         *
                         * No es una columna: se deduce de si hay
                         * expediente, y lo que no se ve no se guarda.
                         */
                        ToggleButtons::make('para_quien')
                            ->label('A nombre de')
                            ->inline()
                            ->grouped()
                            ->options([
                                self::A_UN_NOMBRE   => 'Escribir el nombre',
                                self::A_UN_PACIENTE => 'Paciente registrado',
                            ])
                            ->default(self::A_UN_NOMBRE)
                            ->required()
                            ->live()
                            ->afterStateHydrated(function (ToggleButtons $component, mixed $record): void {
                                if (self::existe($record) && $record instanceof Presupuesto) {
                                    $component->state($record->esDeUnPaciente() ? self::A_UN_PACIENTE : self::A_UN_NOMBRE);
                                }
                            })
                            ->hintIcon(Heroicon::OutlinedInformationCircle, 'Para quien solo pregunta cuánto le sale, basta con el nombre. Para agregarlo a una cuenta hace falta el paciente registrado.'),

                        CampoMayusculas::make('a_nombre_de')
                            ->label('Nombre')
                            ->visible(fn (Get $get): bool => ! self::esDeUnPaciente($get))
                            ->required(fn (Get $get): bool => ! self::esDeUnPaciente($get))
                            ->minLength(3)
                            ->maxLength(150)
                            ->placeholder('QUIEN PIDE LA COTIZACIÓN'),

                        TextInput::make('telefono')
                            ->label('Teléfono')
                            ->visible(fn (Get $get): bool => ! self::esDeUnPaciente($get))
                            ->tel()
                            ->maxLength(30)
                            ->placeholder('Opcional'),

                        /*
                         * ─────────────────────────────────────────────
                         * LA EDAD DE QUIEN PREGUNTA (Mauricio, 21-dic-2026)
                         * ─────────────────────────────────────────────
                         *
                         * Con ella la cotización adelanta el descuento
                         * del Art. 30, renglón por renglón. Con paciente
                         * registrado no se pregunta: sale de su fecha de
                         * nacimiento. Se cambia después con un clic en la
                         * franja de arriba.
                         */
                        ToggleButtons::make('rango_edad')
                            ->label('Edad')
                            ->inline()
                            ->grouped()
                            ->options(self::opcionesDeEdad())
                            ->default(RangoEdad::Normal->value)
                            ->formatStateUsing(fn (mixed $state): mixed => $state instanceof RangoEdad ? $state->value : ($state ?? RangoEdad::Normal->value))
                            ->visible(fn (Get $get): bool => ! self::esDeUnPaciente($get))
                            ->hintIcon(Heroicon::OutlinedInformationCircle, 'A la tercera y cuarta edad la cotización les rebaja su descuento de ley (Art. 30), cada renglón con su porcentaje.'),

                        Select::make('expediente_id')
                            ->label('Paciente')
                            ->visible(fn (Get $get): bool => self::esDeUnPaciente($get))
                            ->required(fn (Get $get): bool => self::esDeUnPaciente($get))
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => Expediente::query()
                                ->with('persona')
                                ->where(function (Builder $sub) use ($search): void {
                                    $sub->where('numero', 'ilike', "%{$search}%")
                                        ->orWhereHas(
                                            'persona',
                                            fn (Builder $p): Builder => $p->where('nombre_busqueda', 'ilike', "%{$search}%")
                                        );
                                })
                                ->limit(20)
                                ->get()
                                ->mapWithKeys(fn (Expediente $e): array => [
                                    $e->id => $e->numero.' — '.($e->persona?->nombreCompleto() ?? 'SIN NOMBRE'),
                                ])
                                ->all())
                            ->getOptionLabelUsing(function (mixed $value): ?string {
                                $expediente = Expediente::query()->with('persona')->find($value);

                                if (! $expediente instanceof Expediente) {
                                    return null;
                                }

                                return $expediente->numero.' — '.($expediente->persona?->nombreCompleto() ?? 'SIN NOMBRE');
                            })
                            /*
                         * 🔴 SI EL PACIENTE YA TIENE CUENTA ABIERTA, EL
                         * INGRESO Y EL PAGADOR SE TOMAN DE AHÍ.
                         *
                         * No es comodidad: es el caso del §1.5. Si se
                         * cotiza bajo CONTADO mientras la cuenta está
                         * abierta con PALIG, los precios del papel salen
                         * de otro tarifario y nadie lo nota hasta que la
                         * familia compara.
                         */
                            ->afterStateUpdated(function (Set $set, mixed $state): void {
                                $set('encuentro_id', null);

                                if (! is_numeric($state)) {
                                    return;
                                }

                                $cuenta = Cuenta::query()
                                    ->where('estado', EstadoCuenta::Abierta->value)
                                    ->whereHas(
                                        'encuentro',
                                        fn (Builder $e): Builder => $e->where('expediente_id', (int) $state)
                                    )
                                    ->with('encuentro:id,numero')
                                    ->first();

                                if (! $cuenta instanceof Cuenta) {
                                    return;
                                }

                                $set('encuentro_id', $cuenta->encuentro_id);
                                $set('convenio_id', $cuenta->convenio_id);

                                Notification::make()
                                    ->info()
                                    ->title("Tomado de la cuenta {$cuenta->numero}")
                                    ->body('El ingreso y el pagador se llenaron con los de la cuenta abierta. Podés cambiarlos si este presupuesto es para otra cosa.')
                                    ->send();
                            })
                            ->live()
                            ->placeholder('Expediente o nombre')
                            ->hintIcon(Heroicon::OutlinedInformationCircle, 'El paciente ya registrado. Si tiene una cuenta abierta, el ingreso y el pagador se toman de ahí.'),

                        /*
                     * Nullable a propósito: mucha gente llega solo a
                     * preguntar cuánto le sale y todavía no ha ingresado.
                     * Se amarra después, al abrir la cuenta.
                     */
                        Select::make('encuentro_id')
                            ->label('Ingreso (opcional)')
                            ->visible(fn (Get $get): bool => self::esDeUnPaciente($get))
                            ->searchable()
                            ->options(function (Get $get): array {
                                $expediente = $get('expediente_id');

                                if (! is_numeric($expediente)) {
                                    return [];
                                }

                                return Encuentro::query()
                                    ->vivos()
                                    ->where('expediente_id', (int) $expediente)
                                    ->pluck('numero', 'id')
                                    ->all();
                            })
                            ->placeholder('Todavía no ingresa')
                            ->hintIcon(Heroicon::OutlinedInformationCircle, 'Solo si el paciente ya ingresó. Sin ingreso el presupuesto igual se cotiza — el medidor empieza a correr cuando se amarre.'),

                        Select::make('convenio_id')
                            ->label('Pagador')
                            ->required()
                            ->relationship('convenio', 'nombre')
                            ->searchable()
                            ->preload()
                            ->default(fn (): ?int => Convenio::query()->where('codigo', 'CONTADO')->value('id'))
                            ->hintIcon(Heroicon::OutlinedInformationCircle, 'Con qué tarifario se cotiza. Si el caso es PALIG, salen los precios de PALIG.'),

                        Select::make('plantilla_id')
                            ->label('Plantilla')
                            ->searchable()
                            ->preload()
                            ->options(fn (): array => PlantillaPresupuesto::query()
                                ->vigentesEn(now())
                                ->orderBy('nombre')
                                ->get()
                                ->mapWithKeys(fn (PlantillaPresupuesto $p): array => [$p->id => $p->etiqueta()])
                                ->all())
                            ->live()
                            /*
                         * ⚠️ La plantilla PROPONE el título; no lo impone.
                         * Solo lo escribe si el campo está vacío o con el
                         * «COTIZACIÓN» que trae de entrada: pisarlo
                         * siempre no dejaba escribir «APENDICECTOMIA
                         * COMPLICADA» ni «CESAREA + SALPINGECTOMIA», que
                         * es justo cuando el título importa.
                         */
                            ->afterStateUpdated(function (Set $set, Get $get, mixed $state): void {
                                if (! is_numeric($state)) {
                                    return;
                                }

                                $titulo = $get('titulo');

                                if (is_string($titulo) && trim($titulo) !== '' && trim($titulo) !== self::TITULO_POR_DEFECTO) {
                                    return;
                                }

                                $plantilla = PlantillaPresupuesto::query()->find((int) $state);

                                if ($plantilla instanceof PlantillaPresupuesto) {
                                    $set('titulo', $plantilla->nombre);
                                }
                            })
                            ->placeholder('Sin plantilla, se arma a mano')
                            ->hintIcon(Heroicon::OutlinedInformationCircle, 'Trae los renglones típicos ya cotizados. Después se ajustan uno por uno. Sin plantilla, el presupuesto nace vacío y se arma a mano.'),

                        CampoMayusculas::make('titulo')
                            ->label('Título')
                            ->default(self::TITULO_POR_DEFECTO)
                            ->required()
                            ->maxLength(150)
                            ->columnSpan(['default' => 1, 'md' => 2, 'xl' => 2])
                            ->placeholder('Lo que va a decir el papel: APENDICECTOMIA'),

                        CampoMayusculas::area('notas')
                            ->label('Notas')
                            ->maxLength(500)
                            ->rows(1)
                            ->autosize()
                            ->columnSpanFull()
                            ->placeholder('Qué NO incluye, qué se acordó con la familia'),
                    ]),
            ]);
    }

    /**
     * @return array<string, string>
     */
    public static function opcionesDeEdad(): array
    {
        $opciones = [];

        foreach (RangoEdad::cases() as $rango) {
            $opciones[$rango->value] = ProyeccionDeLaCotizacion::etiquetaDe($rango);
        }

        return $opciones;
    }

    /**
     * ¿Se eligió un paciente registrado, o se escribe el nombre a mano?
     */
    private static function esDeUnPaciente(Get $get): bool
    {
        return $get('para_quien') === self::A_UN_PACIENTE;
    }

    /**
     * Lo que dice el título de la sección plegada: pagador, ingreso y
     * plantilla, para no tener que abrirla a ver con qué se cotizó.
     */
    private static function enUnaLinea(mixed $record): ?string
    {
        if (! self::existe($record) || ! $record instanceof Presupuesto) {
            return null;
        }

        $partes = [$record->convenio->nombre];

        if (! $record->esDeUnPaciente()) {
            $partes[] = 'Sin registrar'.(filled($record->telefono) ? ' · Tel. '.$record->telefono : '');
        } else {
            $encuentro = $record->encuentro;
            $partes[] = $encuentro instanceof Encuentro ? 'Ingreso '.$encuentro->numero : 'Sin ingreso';
        }

        $rango = $record->rangoDeEdad(now());

        if ($rango->tieneDescuentoLegal()) {
            $partes[] = ProyeccionDeLaCotizacion::etiquetaDe($rango);
        }

        $plantilla = $record->plantilla;
        $partes[] = $plantilla instanceof PlantillaPresupuesto ? 'Plantilla '.$plantilla->codigo : 'Sin plantilla';

        return implode(' · ', $partes);
    }

    /**
     * ⚠️ En CREAR el schema recibe un modelo VACÍO, no nulo (§9.A2): sin
     * `exists` el resumen se dibujaría con ceros antes de que el
     * presupuesto exista.
     */
    private static function existe(mixed $record): bool
    {
        return $record instanceof Presupuesto && $record->exists;
    }

    /**
     * Lo que se mira mientras se cotiza: el estado, cuánto va, contra qué
     * tope de la plantilla y —ya en la cuenta— cuánto se consumió.
     *
     * Se relee del registro en cada pintada: la página escucha a los
     * renglones (`EditPresupuesto::alCambiarLosRenglones`) y refresca el
     * presupuesto cada vez que se agrega, ajusta o quita uno.
     */
    private static function resumen(mixed $record): HtmlString
    {
        if (! self::existe($record) || ! $record instanceof Presupuesto) {
            return new HtmlString('');
        }

        $total = Decimal::de($record->total);
        $plantilla = $record->plantilla instanceof PlantillaPresupuesto ? $record->plantilla : null;
        $tope = $record->topeDeReferencia();

        $tramoDelTope = null;

        if ($tope instanceof Decimal && $tope->mayorQue('0')) {
            $fraccion = $total->entre($tope);

            $tramoDelTope = [
                'plantilla'  => $plantilla instanceof PlantillaPresupuesto ? $plantilla->nombre : 'la plantilla',
                'tope'       => number_format((float) $tope->redondeado(2), 2),
                'porcentaje' => min(100, (int) round((float) $fraccion->por('100')->redondeado(0))),
                'excede'     => $total->mayorQue($tope),
                'exceso'     => number_format((float) $total->restar($tope)->redondeado(2), 2),
            ];
        }

        $consumo = null;

        if ($record->estado === EstadoPresupuesto::Agregado) {
            $consumido = $record->consumido();
            $fraccion = $total->esCero() ? Decimal::cero() : $consumido->entre($total);
            $cuenta = $record->cuentaViva();

            $consumo = [
                'consumido'  => number_format((float) $consumido->redondeado(2), 2),
                'porcentaje' => min(100, (int) round((float) $fraccion->por('100')->redondeado(0))),
                'color'      => self::colorDe($record->semaforo()),
                'cuenta'     => $cuenta instanceof Cuenta ? $cuenta->numero : null,
            ];
        }

        $acuerdo = self::acuerdo($record);
        $proyeccion = app(ProyectorDeLaCotizacion::class)->de($record, now());

        return new HtmlString(view('filament.presupuestos.resumen', [
            'estado'       => $record->etiquetaDelEstado(),
            'colorEstado'  => self::colorDe($record->colorDelEstado()),
            'seguimiento'  => self::seguimiento($record),
            'rotulo'       => $acuerdo !== null && ! $acuerdo['pasa'] && $acuerdo['falta'] === null ? 'Se le cobrará' : 'Total',
            'total'        => number_format((float) $total->redondeado(2), 2),
            'renglones'    => $record->lineas,
            'acuerdo'      => $acuerdo,
            'puedeAcordar' => $record->estado->esEditable() && Gate::allows('update', $record),
            'tope'         => $tramoDelTope,
            'consumo'      => $consumo,
            'vence'        => $record->vence_el?->format('d/m/Y'),
            'edad'         => self::edad($record, $proyeccion),
            'aPagar'       => self::aPagar($proyeccion),
        ])->render());
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * VIGENTE · ENVIADO · ANULADO (Mauricio, 3-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Los tres botones de la cotización, en la franja de arriba. Cada uno
     * abre la acción de la página que hace el cambio
     * (`EditPresupuesto::marcarVigenteAction()` y sus hermanas); el que
     * está puesto no hace nada, y una anulada ya no se mueve —se anula
     * con motivo y queda así—.
     *
     * Ya agregado a la cuenta no hay botones: lo que pasa ahí lo manda la
     * cuenta, y el estado se lee como siempre.
     *
     * @return array{opciones: list<array{etiqueta: string, color: string, actual: bool, accion: string|null}>, nota: string|null}|null
     */
    private static function seguimiento(Presupuesto $presupuesto): ?array
    {
        $anulado = $presupuesto->estado === EstadoPresupuesto::Anulado;

        if (! $anulado && $presupuesto->estado !== EstadoPresupuesto::Borrador) {
            return null;
        }

        $actual = match (true) {
            $anulado                   => 'anulado',
            $presupuesto->fueEnviado() => 'enviado',
            default                    => 'vigente',
        };

        $puede = ! $anulado && Gate::allows('update', $presupuesto);

        $botones = [
            'vigente' => ['Vigente', '#16a34a', 'marcarVigente'],
            'enviado' => ['Enviado', '#0284c7', 'marcarEnviado'],
            'anulado' => ['Anulado', '#dc2626', 'anularCotizacion'],
        ];

        $opciones = [];

        foreach ($botones as $clave => [$etiqueta, $color, $accion]) {
            $opciones[] = [
                'etiqueta' => $etiqueta,
                'color'    => $color,
                'actual'   => $clave === $actual,
                'accion'   => $puede && $clave !== $actual ? $accion : null,
            ];
        }

        return [
            'opciones' => $opciones,
            'nota'     => self::notaDelSeguimiento($presupuesto, $actual),
        ];
    }

    /**
     * Debajo de los botones: cuándo y quién la entregó, o por qué se anuló.
     */
    private static function notaDelSeguimiento(Presupuesto $presupuesto, string $actual): ?string
    {
        if ($actual === 'anulado') {
            return filled($presupuesto->motivo_anulacion) ? 'Anulado: '.$presupuesto->motivo_anulacion : null;
        }

        $enviadoEn = $presupuesto->enviado_en;

        if ($actual !== 'enviado' || $enviadoEn === null) {
            return null;
        }

        $usuario = $presupuesto->enviado_por === null ? null : $presupuesto->enviadoPor;

        return 'Enviado el '.$enviadoEn->format('d/m/Y H:i')
            .($usuario instanceof User ? ' por '.$usuario->name : '');
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * LA EDAD, EN LA FRANJA (Mauricio, 21-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Tres botones pegados, como los del estado: «¿y si es de la tercera
     * edad?» se contesta con un clic (`EditPresupuesto::cambiarEdadAction`).
     * Con paciente registrado no hay botones: su edad sale de la fecha de
     * nacimiento y es la que va a usar la cuenta.
     *
     * @return array{etiqueta: string, nota: string|null, opciones: list<array{etiqueta: string, valor: string, actual: bool, accion: bool}>|null}
     */
    private static function edad(Presupuesto $presupuesto, ProyeccionDeLaCotizacion $proyeccion): array
    {
        $nota = $proyeccion->elPagadorNoAceptaLaLey()
            ? $proyeccion->pagador.' no acepta el descuento de ley'
            : null;

        if ($proyeccion->edadDelPaciente) {
            $persona = $presupuesto->persona;
            $anios = $persona instanceof Persona ? $persona->fecha_nacimiento?->diffInYears(now()) : null;

            return [
                'etiqueta' => $proyeccion->etiquetaDeLaEdad(),
                'nota'     => $nota ?? (is_numeric($anios) ? (int) $anios.' años, según su ficha' : null),
                'opciones' => null,
            ];
        }

        $puede = $presupuesto->estado === EstadoPresupuesto::Borrador && Gate::allows('update', $presupuesto);
        $opciones = [];

        foreach (self::opcionesDeEdad() as $valor => $etiqueta) {
            $opciones[] = [
                'etiqueta' => $etiqueta,
                'valor'    => $valor,
                'actual'   => $valor === $proyeccion->rango->value,
                'accion'   => $puede && $valor !== $proyeccion->rango->value,
            ];
        }

        return [
            'etiqueta' => $proyeccion->etiquetaDeLaEdad(),
            'nota'     => $nota,
            'opciones' => $opciones,
        ];
    }

    /**
     * Lo que se va a pagar de verdad, cuando no es el total de lista: con
     * el descuento de ley encima, o con un seguro que pone su parte.
     *
     * @return array{rotulo: string, monto: string, ley: string|null, edad: string, seguro: string|null, cubre: string|null, paciente: string|null, nota: string|null}|null
     */
    private static function aPagar(ProyeccionDeLaCotizacion $proyeccion): ?array
    {
        if (! $proyeccion->llevaDescuentoDeLey() && $proyeccion->seguro === null) {
            return null;
        }

        $porPorcentaje = $proyeccion->seguro === ProyeccionDeLaCotizacion::SEGURO_POR_PORCENTAJE;

        return [
            'rotulo'   => $porPorcentaje ? 'Paga el paciente' : 'A pagar',
            'monto'    => self::lempiras($porPorcentaje ? $proyeccion->pagaElPaciente : $proyeccion->aPagar),
            'ley'      => $proyeccion->llevaDescuentoDeLey() ? self::lempiras($proyeccion->descuentoDeLey) : null,
            'edad'     => mb_strtolower($proyeccion->etiquetaDeLaEdad()),
            'seguro'   => $porPorcentaje ? $proyeccion->pagador.' ('.$proyeccion->fraccionDelSeguro->comoPorcentaje().')' : null,
            'cubre'    => $porPorcentaje ? self::lempiras($proyeccion->cubreElSeguro) : null,
            'paciente' => $porPorcentaje ? self::lempiras($proyeccion->pagaElPaciente) : null,
            'nota'     => $porPorcentaje ? null : $proyeccion->notaDelSeguro(),
        ];
    }

    /**
     * Lo acordado con la familia y cómo se llega: cuánto ponen los
     * renglones, cuánto la holgura que completa, o cuánto se pasan.
     *
     * @return array{monto: string, renglones: string, nombre: string|null, complemento: string|null, pasa: bool, exceso: string, falta: string|null}|null
     */
    private static function acuerdo(Presupuesto $presupuesto): ?array
    {
        if ($presupuesto->monto_acordado === null) {
            return null;
        }

        $acordado = Decimal::de($presupuesto->monto_acordado);
        $total = Decimal::de($presupuesto->total);
        $complemento = $presupuesto->complemento();
        $completa = $complemento instanceof PresupuestoLinea ? Decimal::de($complemento->total) : Decimal::cero();

        return [
            'monto'       => self::lempiras($acordado),
            'renglones'   => self::lempiras($total->restar($completa)),
            'nombre'      => $complemento instanceof PresupuestoLinea ? $complemento->texto : null,
            'complemento' => $complemento instanceof PresupuestoLinea ? self::lempiras($completa) : null,
            'pasa'        => $total->mayorQue($acordado),
            'exceso'      => self::lempiras($total->restar($acordado)),
            'falta'       => $acordado->mayorQue($total) ? self::lempiras($acordado->restar($total)) : null,
        ];
    }

    private static function lempiras(Decimal $monto): string
    {
        return number_format((float) $monto->redondeado(2), 2);
    }

    /**
     * Los colores de Filament en hexadecimal: el resumen trae su propio
     * CSS, porque el del panel viene precompilado (§9.A7).
     */
    private static function colorDe(string $color): string
    {
        return match ($color) {
            'success' => '#16a34a',
            'warning' => '#d97706',
            'danger'  => '#dc2626',
            'info'    => '#0284c7',
            default   => '#71717a',
        };
    }
}
