<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\Pages;

use App\Domain\Enums\EstadoPresupuesto;
use App\Domain\Exceptions\PresupuestoException;
use App\Domain\ValueObjects\Decimal;
use App\Filament\Resources\Presupuestos\Actions\AgregarALaCuentaAction;
use App\Filament\Resources\Presupuestos\Actions\AnularPresupuestoAction;
use App\Filament\Resources\Presupuestos\Actions\GuardarComoPlantillaAction;
use App\Filament\Resources\Presupuestos\Actions\ImprimirPresupuestoAction;
use App\Filament\Resources\Presupuestos\PresupuestoResource;
use App\Filament\Resources\Presupuestos\Schemas\PresupuestoForm;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Convenio;
use App\Models\Encuentro;
use App\Models\Expediente;
use App\Models\PlantillaPresupuesto;
use App\Models\Presupuesto;
use App\Models\PresupuestoLinea;
use App\Services\AgregadorDePresupuestoALaCuenta;
use App\Services\CotizadorDePresupuesto;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use RuntimeException;
use Throwable;

class EditPresupuesto extends EditRecord
{
    protected static string $resource = PresupuestoResource::class;

    /**
     * Guardar va arriba, con las demás acciones (12-oct-2026).
     *
     * Abajo quedaba suelto entre los datos —que al editar vienen
     * plegados— y los renglones: una fila entera para un botón que se usa
     * poco, porque lo que se hace en esta pantalla es trabajar los
     * renglones, y esos se guardan solos. Sigue respondiendo a ⌘S / Ctrl+S.
     *
     * @return array<int, mixed>
     */
    protected function getHeaderActions(): array
    {
        return [
            $this->getSaveFormAction()
                ->formId('form')
                ->label('Guardar datos')
                ->icon(Heroicon::OutlinedCheck)
                ->color('gray')
                ->visible(fn (): bool => $this->esBorrador()),
            ImprimirPresupuestoAction::make()->outlined(),
            AgregarALaCuentaAction::make(),
            GuardarComoPlantillaAction::make(),

            /*
             * Mientras es una cotización vigente, se anula con el botón
             * «Anulado» de la franja de arriba (`anularCotizacionAction`).
             * Acá queda para lo que ya está en la cuenta.
             */
            AnularPresupuestoAction::make()
                ->visible(fn (Presupuesto $record): bool => $record->estado === EstadoPresupuesto::Agregado),
        ];
    }

    /**
     * 🔴 UN EMITIDO SE VE, PERO NO SE TOCA.
     *
     * No se bloquea la PÁGINA —hay que poder abrir el papel que la
     * familia tiene en la mano, y el botón de revisarlo vive acá—: lo que
     * se bloquea es la EDICIÓN. El formulario entra deshabilitado y el
     * botón de guardar del encabezado no se dibuja.
     *
     * Las líneas ya las defiende un trigger de la base. El encabezado no
     * tiene trigger, y cambiarle el pagador a un presupuesto firmado
     * dejaría un documento que dice una cosa y se calculó con otra.
     */
    public function form(Schema $schema): Schema
    {
        return PresupuestoForm::configure($schema)->disabled(fn (): bool => ! $this->esBorrador());
    }

    /**
     * Sin botones al pie: guardar vive en el encabezado.
     *
     * @return array<int, mixed>
     */
    protected function getFormActions(): array
    {
        return [];
    }

    /**
     * El título del caso arriba, en grande: «APENDICECTOMIA» se reconoce
     * de un vistazo; «Editar PRE-HLA-2026-000001» obligaba a leer.
     */
    public function getHeading(): string
    {
        $registro = $this->getRecord();

        return $registro instanceof Presupuesto ? $registro->titulo : 'Presupuesto';
    }

    /**
     * El número y a quién se le cotiza. El tope y lo consumido ya no van
     * acá: viven en el resumen, a la derecha de los datos, con su barra
     * (12-oct-2026), y siguen a la vista mientras se agregan renglones.
     */
    public function getSubheading(): ?string
    {
        $registro = $this->getRecord();

        if (! $registro instanceof Presupuesto) {
            return null;
        }

        return $registro->numero.' · '.$registro->nombreDelCliente()
            .($registro->esDeUnPaciente() ? '' : ' · sin registrar');
    }

    /**
     * ⚠️ El encabezado no se guarda con un `update($data)` a secas: la
     * persona tiene que seguir al expediente, y el paciente y el nombre
     * escrito a mano no pueden quedar los dos (3-dic-2026). Lo arma
     * `CotizadorDePresupuesto::cambiarDatos()`.
     *
     * Lo que está escondido no llega en `$data` (§9.M15): con «Escribir
     * el nombre» no viene el paciente, y con «Paciente registrado» no
     * viene el nombre.
     *
     * @param array<string, mixed> $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof Presupuesto) {
            return $record;
        }

        abort_unless(Gate::allows('update', $record), 403);

        $deUnPaciente = ($data['para_quien'] ?? null) === PresupuestoForm::A_UN_PACIENTE;

        $expediente = $deUnPaciente && is_numeric($data['expediente_id'] ?? null)
            ? Expediente::query()->find((int) $data['expediente_id'])
            : null;

        $encuentro = is_numeric($data['encuentro_id'] ?? null)
            ? Encuentro::query()->find((int) $data['encuentro_id'])
            : null;

        $plantilla = is_numeric($data['plantilla_id'] ?? null)
            ? PlantillaPresupuesto::query()->find((int) $data['plantilla_id'])
            : null;

        $convenio = is_numeric($data['convenio_id'] ?? null)
            ? Convenio::query()->find((int) $data['convenio_id'])
            : null;

        try {
            if (! $convenio instanceof Convenio) {
                throw new RuntimeException('Elegí el pagador: de ahí salen los precios.');
            }

            return app(CotizadorDePresupuesto::class)->cambiarDatos(
                presupuesto: $record,
                expediente: $expediente instanceof Expediente ? $expediente : null,
                convenio: $convenio,
                titulo: is_string($data['titulo'] ?? null) ? $data['titulo'] : PresupuestoForm::TITULO_POR_DEFECTO,
                encuentro: $encuentro instanceof Encuentro ? $encuentro : null,
                plantilla: $plantilla instanceof PlantillaPresupuesto ? $plantilla : null,
                notas: is_string($data['notas'] ?? null) ? $data['notas'] : null,
                aNombreDe: is_string($data['a_nombre_de'] ?? null) ? $data['a_nombre_de'] : null,
                telefono: is_string($data['telefono'] ?? null) ? $data['telefono'] : null,
            );
        } catch (RuntimeException $e) {
            Notification::make()
                ->danger()
                ->title('No se guardó')
                ->body($e->getMessage())
                ->persistent()
                ->send();

            $this->halt();
        }

        return $record;
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * VIGENTE · ENVIADO · ANULADO (Mauricio, 3-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Los abren los tres botones de la franja de arriba
     * (`PresupuestoForm::seguimiento()`) con `mountAction()`, igual que
     * «Fijar cuánto se le cobra»: por eso viven en métodos `…Action` y no
     * en el encabezado.
     *
     * Enviado es una marca de cuándo y quién la entregó; volver a vigente
     * la borra. Anulado pide el motivo y no tiene vuelta.
     */
    public function marcarEnviadoAction(): Action
    {
        return Action::make('marcarEnviado')
            ->visible(fn (): bool => $this->puedeSeguirLaCotizacion() && $this->presupuesto()?->fueEnviado() === false)
            ->action(function (): void {
                $presupuesto = $this->presupuesto();

                if (! $presupuesto instanceof Presupuesto) {
                    return;
                }

                abort_unless(Gate::allows('update', $presupuesto), 403);

                try {
                    app(CotizadorDePresupuesto::class)->marcarEnviado($presupuesto, self::quienOpera(), now());
                } catch (PresupuestoException $e) {
                    Notification::make()->danger()->title('No se marcó')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('Marcada como enviada')->send();
            });
    }

    public function marcarVigenteAction(): Action
    {
        return Action::make('marcarVigente')
            ->visible(fn (): bool => $this->puedeSeguirLaCotizacion() && $this->presupuesto()?->fueEnviado() === true)
            ->action(function (): void {
                $presupuesto = $this->presupuesto();

                if (! $presupuesto instanceof Presupuesto) {
                    return;
                }

                abort_unless(Gate::allows('update', $presupuesto), 403);

                try {
                    app(CotizadorDePresupuesto::class)->volverAVigente($presupuesto);
                } catch (PresupuestoException $e) {
                    Notification::make()->danger()->title('No se marcó')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('De vuelta a vigente')->send();
            });
    }

    /**
     * La misma anulación del encabezado, con otro nombre. Después se
     * vuelve a abrir la página: los renglones viven en su propio
     * componente y seguirían mostrando «Agregar» sobre algo ya anulado.
     */
    public function anularCotizacionAction(): Action
    {
        return AnularPresupuestoAction::make('anularCotizacion')
            ->visible(fn (): bool => $this->puedeSeguirLaCotizacion())
            ->after(function (): void {
                $this->redirect(PresupuestoResource::getUrl('edit', ['record' => $this->getRecord()]));
            });
    }

    /**
     * Los renglones viven en su propio componente (`RenglonesRelationManager`):
     * cuando agrega, ajusta o quita uno, avisa, y acá se relee el
     * presupuesto para que el resumen —total, tope, consumo— diga el
     * número nuevo sin recargar la página.
     */
    #[On('renglones-del-presupuesto-cambiaron')]
    public function alCambiarLosRenglones(): void
    {
        $registro = $this->getRecord();

        if ($registro instanceof Presupuesto) {
            $registro->refresh();
        }
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * CUÁNTO SE LE COBRA A LA FAMILIA (12-oct-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Lo que contó el doctor: los renglones suman L 645, a la familia se
     * le cobran L 1,000, y el resto va en holgura o agregando más cosas.
     * Se fija acá y la holgura completa sola la diferencia
     * (`CotizadorDePresupuesto::acordarMonto()`).
     *
     * Se abre desde el botón del resumen de arriba —`mountAction()`—, por
     * eso vive en un método `…Action` de la página y no en el encabezado,
     * que ya lleva cuatro botones.
     */
    public function acordarMontoAction(): Action
    {
        return Action::make('acordarMonto')
            ->modalHeading('¿Cuánto se le cobra?')
            ->modalDescription(fn (): string => $this->explicacionDelAcuerdo())
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Guardar')
            ->visible(fn (): bool => $this->puedeAcordar())
            ->fillForm(function (): array {
                $presupuesto = $this->presupuesto();

                return [
                    'monto'  => $presupuesto?->monto_acordado,
                    'nombre' => $this->nombreDeLaHolguraQueCompleta(),
                ];
            })
            ->schema([
                TextInput::make('monto')
                    ->label('Se le cobrará')
                    ->numeric()
                    ->minValue(0)
                    ->prefix('L')
                    ->autofocus()
                    ->helperText('Vacío o en cero: sin monto acordado. La holgura se queda como está y ya no se ajusta sola.'),

                CampoMayusculas::make('nombre')
                    ->label('Nombre de la holgura que completa')
                    ->required()
                    ->minLength(2)
                    ->maxLength(200)
                    ->helperText('Como sale en el papel: IMPREVISTOS, MARGEN POR COMPLICACIONES.'),
            ])
            ->action(function (array $data): void {
                $presupuesto = $this->presupuesto();

                if (! $presupuesto instanceof Presupuesto) {
                    return;
                }

                abort_unless(Gate::allows('update', $presupuesto), 403);

                try {
                    app(CotizadorDePresupuesto::class)->acordarMonto(
                        presupuesto: $presupuesto,
                        monto: self::montoDe($data['monto'] ?? null),
                        nombre: is_string($data['nombre'] ?? null) ? $data['nombre'] : null,
                    );
                } catch (Throwable $e) {
                    Notification::make()
                        ->danger()
                        ->title('No se guardó')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();

                    return;
                }

                $presupuesto->refresh();
                $this->dispatch('lo-que-se-cobra-cambio');
                $this->seguirLaCuenta($presupuesto);
            });
    }

    private function presupuesto(): ?Presupuesto
    {
        $registro = $this->getRecord();

        return $registro instanceof Presupuesto ? $registro : null;
    }

    private function puedeAcordar(): bool
    {
        $presupuesto = $this->presupuesto();

        return $presupuesto instanceof Presupuesto
            && $presupuesto->estado->esEditable()
            && Gate::allows('update', $presupuesto);
    }

    private function explicacionDelAcuerdo(): string
    {
        $presupuesto = $this->presupuesto();

        if (! $presupuesto instanceof Presupuesto) {
            return '';
        }

        $complemento = $presupuesto->complemento();
        $renglones = Decimal::de($presupuesto->total)
            ->restar($complemento instanceof PresupuestoLinea ? $complemento->total : '0');

        return 'Los renglones suman L '.number_format((float) $renglones->redondeado(2), 2).'. '
            .'La diferencia hasta lo que se le cobra la completa una holgura que se ajusta sola: '
            .'si agregás renglones se achica, si quitás crece.';
    }

    /**
     * El nombre que propone el formulario: el de la holgura que ya
     * completa, o el de la que puso la plantilla, o el de siempre.
     */
    private function nombreDeLaHolguraQueCompleta(): string
    {
        $presupuesto = $this->presupuesto();

        if (! $presupuesto instanceof Presupuesto) {
            return CotizadorDePresupuesto::HOLGURA_POR_DEFECTO;
        }

        $holgura = $presupuesto->complemento()
            ?? $presupuesto->detalle()->where('origen', 'holgura')->reorder()->orderByDesc('orden')->first();

        return $holgura instanceof PresupuestoLinea ? $holgura->texto : CotizadorDePresupuesto::HOLGURA_POR_DEFECTO;
    }

    /**
     * 🔴 Si el paquete ya está en la cuenta, el monto de la cuenta sigue
     * al presupuesto en el acto (ADR-0009). El Service no hace nada si el
     * total no cambió.
     */
    private function seguirLaCuenta(Presupuesto $presupuesto): void
    {
        if ($presupuesto->estado !== EstadoPresupuesto::Agregado) {
            return;
        }

        try {
            app(AgregadorDePresupuestoALaCuenta::class)->sincronizar($presupuesto);
        } catch (Throwable $e) {
            Notification::make()
                ->danger()
                ->title('Se guardó, pero la cuenta no se pudo actualizar')
                ->body($e->getMessage())
                ->persistent()
                ->send();
        }
    }

    /**
     * ⚠️ Un `<input type="number">` llega por Livewire como float o como
     * texto: se normaliza a texto numérico, o nulo si no dice nada.
     *
     * @return numeric-string|null
     */
    private static function montoDe(mixed $valor): ?string
    {
        $texto = match (true) {
            is_int($valor)    => (string) $valor,
            is_float($valor)  => number_format($valor, 2, '.', ''),
            is_string($valor) => trim($valor),
            default           => '',
        };

        return is_numeric($texto) ? $texto : null;
    }

    /**
     * ¿Se le pueden cambiar Vigente y Enviado? Solo a la cotización que
     * sigue en pie, y solo quien puede editarla.
     */
    private function puedeSeguirLaCotizacion(): bool
    {
        $presupuesto = $this->presupuesto();

        return $presupuesto instanceof Presupuesto
            && $presupuesto->estado === EstadoPresupuesto::Borrador
            && Gate::allows('update', $presupuesto);
    }

    /**
     * `auth()->id()` es `int|string|null` (§9.A8).
     */
    private static function quienOpera(): ?int
    {
        $id = auth()->id();

        return is_numeric($id) ? (int) $id : null;
    }

    private function esBorrador(): bool
    {
        $registro = $this->getRecord();

        return $registro instanceof Presupuesto
            && $registro->estado === EstadoPresupuesto::Borrador;
    }
}
