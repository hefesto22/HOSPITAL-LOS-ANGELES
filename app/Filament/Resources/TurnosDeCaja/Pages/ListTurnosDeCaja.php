<?php

declare(strict_types=1);

namespace App\Filament\Resources\TurnosDeCaja\Pages;

use App\Domain\Enums\AccionDeLectura;
use App\Domain\Enums\EstadoTurnoDeCaja;
use App\Domain\Enums\RevisionDelCierre;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Exports\Cierres\CierresDeCaja;
use App\Filament\Resources\TurnosDeCaja\TurnoDeCajaResource;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Services\RevisorDeCierres;
use App\Support\BitacoraDeLectura;
use App\Support\NumeroDeFormulario;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View as Vista;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * ─────────────────────────────────────────────────────────────────────
 * LOS CORTES: VERLOS, DECIR SI ESTÁN BIEN Y BAJARLOS (2-ene-2027)
 * ─────────────────────────────────────────────────────────────────────
 *
 * La administración entra a «Por revisar» y cada corte trae «Bien» y
 * «Mal» a la par. Al que está mal le escribe qué, y a quien lo cerró le
 * llega el aviso, que abre acá mismo la ventana para corregirlo. Ver
 * `RevisorDeCierres`.
 *
 * La cajera ve la lista sin los botones, con lo que se dijo de cada uno.
 *
 * Las ventanas son acciones de la página y no de la fila porque se abren
 * también desde la campana y desde la franja roja, con el turno en el
 * enlace (`RevisorDeCierres::enlace`).
 */
class ListTurnosDeCaja extends ListRecords
{
    protected static string $resource = TurnoDeCajaResource::class;

    /**
     * @var array<string, int>|null
     */
    private ?array $cuantos = null;

    /**
     * «Turnos de caja» y no el «Turnos De Caja» que arma `Str::headline`
     * (§10.5).
     */
    public function getTitle(): string
    {
        return 'Turnos de caja';
    }

    // ── Las pestañas ──────────────────────────────────────────────────

    /**
     * Lo que hay que hacer primero: los cortes por revisar para la
     * administración; para la cajera, todos.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $porRevisar = [
            'por_revisar' => Tab::make('Por revisar')
                ->badge(fn (): int => $this->cuantos('por_revisar'))
                ->badgeColor(fn (): string => $this->cuantos('por_revisar') > 0 ? 'warning' : 'gray')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->where('estado', EstadoTurnoDeCaja::Cerrado->value)
                    ->where(fn (Builder $cual): Builder => $cual->whereNull('revision')->orWhere('revision', RevisionDelCierre::Corregido->value))),
        ];

        $todos = ['todos' => Tab::make('Todos')->badge(fn (): int => $this->cuantos('todos'))->badgeColor('gray')];

        $enMedio = [
            'por_corregir' => Tab::make('Por corregir')
                ->badge(fn (): int => $this->cuantos('por_corregir'))
                ->badgeColor(fn (): string => $this->cuantos('por_corregir') > 0 ? 'danger' : 'gray')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('revision', RevisionDelCierre::Mal->value)),

            'descuadrados' => Tab::make('No cuadraron')
                ->badge(fn (): int => $this->cuantos('descuadrados'))
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->where(fn (Builder $cual): Builder => $cual->where('diferencia', '<>', 0)->orWhere('tarjeta_diferencia', '<>', 0))),
        ];

        return self::revisa() ? [...$porRevisar, ...$enMedio, ...$todos] : [...$todos, ...$enMedio];
    }

    /**
     * Los números de las pestañas, en una sola consulta.
     */
    private function cuantos(string $cual): int
    {
        if ($this->cuantos === null) {
            $fila = TurnoDeCaja::query()
                ->toBase()
                ->selectRaw("count(*) AS todos,
                    count(*) FILTER (WHERE estado = 'cerrado' AND (revision IS NULL OR revision = 'corregido')) AS por_revisar,
                    count(*) FILTER (WHERE revision = 'mal') AS por_corregir,
                    count(*) FILTER (WHERE diferencia <> 0 OR tarjeta_diferencia <> 0) AS descuadrados,
                    count(*) FILTER (WHERE estado = 'cerrado' AND revision IS NULL AND diferencia = 0 AND COALESCE(tarjeta_diferencia, 0) = 0) AS cuadran")
                ->first();

            $this->cuantos = array_map(fn (mixed $n): int => is_numeric($n) ? (int) $n : 0, (array) $fila);
        }

        return $this->cuantos[$cual] ?? 0;
    }

    // ── Bien o mal ────────────────────────────────────────────────────

    public function marcarBienAction(): Action
    {
        return Action::make('marcarBien')
            ->visible(fn (): bool => self::revisa())
            ->action(function (array $arguments): void {
                $turno = self::turnoDe($arguments);
                $quien = Auth::user();

                if (! $turno instanceof TurnoDeCaja || ! $quien instanceof User) {
                    return;
                }

                $this->intentar('No se guardó', function () use ($turno, $quien): void {
                    app(RevisorDeCierres::class)->marcarBien($turno, $quien);
                    $this->cuantos = null;

                    Notification::make()->success()->title(RevisorDeCierres::cual($turno).': está bien')->send();
                });
            });
    }

    /**
     * «Marcar bien los 12 que cuadran»: arriba de la tabla, en «Por
     * revisar». Pregunta una vez, porque son varios de un solo.
     */
    public function marcarBienLosQueCuadranAction(): Action
    {
        return Action::make('marcarBienLosQueCuadran')
            ->label(fn (): string => 'Marcar bien los '.$this->cuantos('cuadran').' que cuadran')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('success')
            ->link()
            ->visible(fn (): bool => self::revisa()
                && $this->activeTab === 'por_revisar'
                && $this->cuantos('cuadran') > 1)
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedCheckCircle)
            ->modalHeading(fn (): string => '¿Marcar bien '.$this->cuantos('cuadran').' cortes?')
            ->modalDescription('Son los que nadie ha revisado y cuadraron exacto: la gaveta y el POS.')
            ->modalSubmitActionLabel('Sí, están bien')
            ->action(function (): void {
                $quien = Auth::user();

                if (! $quien instanceof User) {
                    return;
                }

                $cuantos = app(RevisorDeCierres::class)->marcarBienLosQueCuadran($quien);
                $this->cuantos = null;

                Notification::make()->success()->title($cuantos.' cortes marcados bien')->send();
            });
    }

    public function marcarMalAction(): Action
    {
        return Action::make('marcarMal')
            ->visible(fn (): bool => self::revisa())
            ->modalHeading(fn (array $arguments): string => '¿Qué está mal en el '.self::cualDe($arguments).'?')
            ->modalDescription(fn (array $arguments): string => 'Le llega a '.(self::turnoDe($arguments)->cerradoPor->name ?? 'quien lo cerró').', que es quien lo cerró y lo corrige.')
            ->modalWidth(Width::TwoExtraLarge)
            /*
             * El botón va adentro de la vista: dice a quién le avisa y se
             * enciende al escribir, sin ir al servidor.
             */
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->fillForm(fn (array $arguments): array => ['nota' => self::turnoDe($arguments)?->revision_nota])
            ->schema(fn (array $arguments): array => [
                ViewField::make('nota')
                    ->hiddenLabel()
                    ->view('filament.turnos.marcar-mal')
                    ->viewData(['turno' => self::turnoDe($arguments)]),
            ])
            ->action(function (array $arguments, array $data, Action $action): void {
                $turno = self::turnoDe($arguments);
                $quien = Auth::user();

                if (! $turno instanceof TurnoDeCaja || ! $quien instanceof User) {
                    return;
                }

                $this->intentar('No se avisó', function () use ($turno, $data, $quien): void {
                    app(RevisorDeCierres::class)->marcarMal($turno, is_string($data['nota'] ?? null) ? $data['nota'] : null, $quien);
                    $this->cuantos = null;

                    Notification::make()->success()->title('Le avisamos a '.($turno->cerradoPor->name ?? 'quien lo cerró'))->send();
                }, $action);
            });
    }

    // ── Corregirlo ────────────────────────────────────────────────────

    public function corregirCierreAction(): Action
    {
        return Action::make('corregirCierre')
            ->modalHeading(fn (array $arguments): string => 'Corregir el cierre del '.self::cualDe($arguments))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            /*
             * El aviso se puede abrir tarde: si ya lo corrigió, o no es
             * quien lo cerró, la ventana no se abre y dice por qué.
             */
            ->mountUsing(function (array $arguments, Action $action, ?Schema $schema): void {
                $turno = self::turnoDe($arguments);

                if (! $turno instanceof TurnoDeCaja || Gate::denies('corregirCierre', $turno)) {
                    Notification::make()
                        ->info()
                        ->title($turno?->revision === RevisionDelCierre::Mal ? 'Ese cierre lo corrige quien lo cerró' : 'Ese cierre ya no está por corregir')
                        ->send();

                    $action->cancel();
                }

                $schema?->fill(['correccion' => [
                    'contado' => $turno->efectivo_contado,
                    'pos'     => $turno->tarjeta_pos,
                    'notas'   => $turno->notas_cierre,
                ]]);
            })
            ->schema(fn (array $arguments): array => [
                ViewField::make('correccion')
                    ->hiddenLabel()
                    ->view('filament.turnos.corregir-cierre')
                    ->viewData(['turno' => self::turnoDe($arguments)]),
            ])
            ->action(function (array $arguments, array $data, Action $action): void {
                $turno = self::turnoDe($arguments);
                $quien = Auth::user();

                if (! $turno instanceof TurnoDeCaja || ! $quien instanceof User || Gate::denies('corregirCierre', $turno)) {
                    Notification::make()->warning()->title('Ese cierre ya no está por corregir')->send();

                    return;
                }

                $dijo = is_array($data['correccion'] ?? null) ? $data['correccion'] : [];
                $contado = NumeroDeFormulario::aDecimal($dijo['contado'] ?? null, 2);

                if (! $contado instanceof Decimal) {
                    Notification::make()->warning()->title('Escribí cuánto se contó, con números')->send();
                    $action->halt();

                    return;
                }

                $this->intentar('No se guardó la corrección', function () use ($turno, $contado, $dijo, $quien): void {
                    $corregido = app(RevisorDeCierres::class)->corregir(
                        turno: $turno,
                        contado: $contado,
                        pos: NumeroDeFormulario::aDecimal($dijo['pos'] ?? null, 2),
                        notas: is_string($dijo['notas'] ?? null) ? $dijo['notas'] : null,
                        quien: $quien,
                    );

                    $this->cuantos = null;
                    $this->dispatch('cierre-corregido', turno: $corregido->id);

                    Notification::make()
                        ->success()
                        ->title('Cierre corregido')
                        ->body(($corregido->revisadoPor->name ?? 'La administración').' ya recibió el aviso. Imprimí la copia nueva y firmala.')
                        ->send();

                    $this->replaceMountedAction('imprimirCierre', ['turno' => $corregido->id]);
                }, $action);
            });
    }

    /**
     * El papel del cierre, el mismo que sale al cerrar el turno.
     */
    public function imprimirCierreAction(): Action
    {
        return Action::make('imprimirCierre')
            ->mountUsing(function (array $arguments, Action $action): void {
                $turno = self::turnoDe($arguments);

                if (! $turno instanceof TurnoDeCaja || $turno->estaAbierto() || Gate::denies('view', $turno)) {
                    $action->cancel();
                }
            })
            ->modalHeading(fn (array $arguments): string => 'Cierre del '.self::cualDe($arguments))
            ->modalIcon(Heroicon::OutlinedPrinter)
            ->modalIconColor('warning')
            ->modalWidth(Width::SevenExtraLarge)
            ->modalContent(fn (array $arguments): View => view('turnos.modal', ['turno' => self::turnoDe($arguments)]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Listo');
    }

    // ── El Excel ──────────────────────────────────────────────────────

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('descargarExcel')
                ->label('Descargar en Excel')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => self::revisa())
                ->modalHeading('Descargar los cierres en Excel')
                ->modalWidth(Width::Large)
                ->modalSubmitActionLabel('Descargar')
                ->fillForm(fn (): array => ['rango' => 'semana', ...self::fechasDe('semana')])
                ->schema([
                    ToggleButtons::make('rango')
                        ->hiddenLabel()
                        ->options(['ayer' => 'Ayer', 'semana' => 'Esta semana', 'mes' => 'Este mes', 'mes_pasado' => 'Mes pasado'])
                        ->inline()
                        ->live()
                        ->afterStateUpdated(function (mixed $state, Set $set): void {
                            foreach (self::fechasDe(is_string($state) ? $state : '') as $campo => $fecha) {
                                $set($campo, $fecha);
                            }
                        }),

                    Grid::make(2)->schema([
                        DatePicker::make('desde')
                            ->label('Desde')
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set): mixed => $set('rango', null)),
                        DatePicker::make('hasta')
                            ->label('Hasta')
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set): mixed => $set('rango', null)),
                    ]),

                    Vista::make('filament.turnos.cuantos-cierres')
                        ->viewData(fn (Get $get): array => self::cuantosBaja($get('desde'), $get('hasta'))),
                ])
                ->action(function (array $data, Action $action): ?BinaryFileResponse {
                    [$desde, $hasta] = [self::fecha($data['desde'] ?? null), self::fecha($data['hasta'] ?? null)];

                    if ($desde === null || $hasta === null || ! self::cuantosBaja($desde, $hasta)['sePuede']) {
                        Notification::make()->warning()->title(self::cuantosBaja($desde, $hasta)['dice'])->send();
                        $action->halt();

                        return null;
                    }

                    $archivo = CierresDeCaja::entre($desde, $hasta);

                    /*
                     * Lleva los nombres de los pacientes de cada recibo:
                     * queda en la bitácora quién lo bajó y de qué días
                     * (§9.L12).
                     */
                    BitacoraDeLectura::registrar(
                        recursoTipo: TurnoDeCaja::class,
                        accion: AccionDeLectura::Exportar,
                        motivoTexto: 'CIERRES DE CAJA EN EXCEL DEL '.$desde->format('d/m/Y').' AL '.$hasta->format('d/m/Y'),
                    );

                    return Excel::download($archivo, CierresDeCaja::nombreDelArchivo($desde, $hasta));
                }),
        ];
    }

    /**
     * @return array{desde?: string, hasta?: string}
     */
    private static function fechasDe(string $rango): array
    {
        $hoy = CarbonImmutable::now();

        [$desde, $hasta] = match ($rango) {
            'ayer'       => [$hoy->subDay(), $hoy->subDay()],
            'semana'     => [$hoy->startOfWeek(CarbonImmutable::MONDAY), $hoy],
            'mes'        => [$hoy->startOfMonth(), $hoy],
            'mes_pasado' => [$hoy->subMonthNoOverflow()->startOfMonth(), $hoy->subMonthNoOverflow()->endOfMonth()],
            default      => [null, null],
        };

        return $desde === null || $hasta === null ? [] : ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()];
    }

    /**
     * Lo que va a traer el archivo, antes de bajarlo.
     *
     * @return array{dice: string, sePuede: bool}
     */
    private static function cuantosBaja(mixed $desde, mixed $hasta): array
    {
        [$desde, $hasta] = [self::fecha($desde), self::fecha($hasta)];

        if ($desde === null || $hasta === null || $desde->isAfter($hasta)) {
            return ['dice' => 'Elegí desde qué día y hasta qué día', 'sePuede' => false];
        }

        $hay = CierresDeCaja::turnos($desde, $hasta)->count();

        return match (true) {
            $hay === 0                   => ['dice' => 'No hay turnos cerrados en esas fechas', 'sePuede' => false],
            $hay > CierresDeCaja::tope() => ['dice' => "Son {$hay} cierres y caben ".CierresDeCaja::tope().': elegí menos días', 'sePuede' => false],
            $hay === 1                   => ['dice' => '1 cierre: un resumen y su hoja', 'sePuede' => true],
            default                      => ['dice' => "{$hay} cierres: un resumen y {$hay} hojas, una por turno", 'sePuede' => true],
        };
    }

    private static function fecha(mixed $fecha): ?CarbonImmutable
    {
        if ($fecha instanceof CarbonImmutable) {
            return $fecha;
        }

        return is_string($fecha) && preg_match('/^\d{4}-\d{2}-\d{2}/', $fecha) === 1
            ? CarbonImmutable::parse(substr($fecha, 0, 10))
            : null;
    }

    // ── De apoyo ──────────────────────────────────────────────────────

    private static function revisa(): bool
    {
        return Gate::allows('revisar', TurnoDeCaja::class);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function turnoDe(array $arguments): ?TurnoDeCaja
    {
        $id = $arguments['turno'] ?? null;

        return is_numeric($id) ? TurnoDeCaja::query()->with(['cerradoPor:id,name', 'revisadoPor:id,name'])->find((int) $id) : null;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function cualDe(array $arguments): string
    {
        $turno = self::turnoDe($arguments);

        return $turno instanceof TurnoDeCaja ? RevisorDeCierres::cual($turno) : 'turno';
    }

    /**
     * Lo que el servicio rechaza se dice y la ventana queda abierta, con
     * lo que ya se escribió.
     *
     * @param callable(): void $hacer
     */
    private function intentar(string $siFalla, callable $hacer, ?Action $ventana = null): void
    {
        try {
            $hacer();
        } catch (SihlaException $e) {
            Notification::make()->danger()->title($siFalla)->body($e->getMessage())->persistent()->send();
            $ventana?->halt();
        }
    }
}
