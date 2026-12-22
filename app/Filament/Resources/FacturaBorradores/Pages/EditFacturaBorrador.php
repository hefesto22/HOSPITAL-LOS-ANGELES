<?php

declare(strict_types=1);

namespace App\Filament\Resources\FacturaBorradores\Pages;

use App\Domain\Enums\FormaDePago;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\ResultadoDeCorreccion;
use App\Filament\Resources\FacturaBorradores\FacturaBorradorResource;
use App\Filament\Resources\Facturas\FacturaResource;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Factura;
use App\Models\FacturaBorrador;
use App\Models\User;
use App\Services\EmisorDeBorrador;
use App\Support\FormularioDeCorreccion;
use App\Support\PlazoDeBorradores;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;

/**
 * El borrador: se abre, se cambia y se guarda (ADR-0010).
 *
 * Esta página solo junta y muestra. Lo tecleado lo traduce
 * `FormularioDeCorreccion`, y lo guarda y emite `EmisorDeBorrador`.
 */
class EditFacturaBorrador extends EditRecord
{
    protected static string $resource = FacturaBorradorResource::class;

    /**
     * Los cargos que se vieron al abrir. Si al emitir hay otros, alguien
     * tocó la cuenta y no se factura a ciegas.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $cargosVistos = [];

    /** Lo que mostró el modal de emitir. */
    #[Locked]
    public ?string $faltaCobrar = null;

    #[Locked]
    public string $resumen = '';

    /** Lo que falta para poder emitir, dicho al guardar. */
    protected ?string $pendiente = null;

    public function getHeading(): string
    {
        return 'Borrador de factura';
    }

    public function getSubheading(): ?string
    {
        $borrador = $this->borrador();
        $factura = $this->anterior();

        return FacturaBorradorResource::paciente($borrador).' · '.$borrador->cuenta->numero
            .($factura instanceof Factura
                ? '. Corrige la factura '.$factura->numero.' de L '.number_format((float) $factura->total, 2)
                    .', que sigue igual hasta que emitas este borrador.'
                : '. Todavía sin número ni CAI.')
            .' Disponible hasta el '.PlazoDeBorradores::hasta()->format('d/m/Y').'.';
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $datos = FormularioDeCorreccion::llenar($this->borrador());
        $this->cargosVistos = is_array($datos['cargos_vistos']) ? $datos['cargos_vistos'] : [];

        return $datos;
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('descartar')
                ->label('Descartar')
                ->icon(Heroicon::OutlinedTrash)
                ->color('gray')
                ->requiresConfirmation()
                ->modalHeading('¿Descartar el borrador?')
                ->modalDescription('Se pierde lo que cambiaste acá. La cuenta y las facturas emitidas quedan como están.')
                ->modalSubmitActionLabel('Descartar')
                ->visible(fn (): bool => Gate::allows('delete', $this->borrador()))
                ->action(function (): void {
                    try {
                        app(EmisorDeBorrador::class)->descartar($this->borrador());
                    } catch (SihlaException $e) {
                        $this->avisarQueNo('No se descartó', $e);

                        return;
                    }

                    $this->redirect(FacturaResource::getUrl('index'));
                }),
        ];
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction()->label('Guardar'),
            $this->emitirAction(),
            $this->getCancelFormAction(),
        ];
    }

    public function emitirAction(): Action
    {
        return Action::make('emitir')
            ->label('Emitir la factura')
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('success')
            ->visible(fn (): bool => Gate::allows('emitir', $this->borrador()))
            ->modalHeading('Emitir la factura')
            ->modalDescription(fn (): string => $this->resumen)
            ->modalWidth('xl')
            /* Primero guarda lo que está en pantalla: se emite lo que se ve. */
            ->mountUsing(function (Action $action, ?Schema $schema): void {
                if (! $this->guardarYCalcular()) {
                    $action->cancel();
                }

                $schema?->fill();
            })
            ->schema([
                CampoMayusculas::area('motivo')
                    ->label('¿Por qué se anula la factura anterior?')
                    ->helperText('Queda en la factura anulada, como en cualquier anulación.')
                    ->default('SE CORRIGE CON UNA FACTURA NUEVA')
                    ->required()
                    ->minLength(10)
                    ->maxLength(200)
                    ->rows(2)
                    ->visible(fn (): bool => $this->anterior()?->estaViva() === true),

                Select::make('cobrar_con')
                    ->label(fn (): string => 'El paciente paga L '.$this->faltaCobrar.' con')
                    ->options(FormaDePago::paraSelector())
                    ->native(false)
                    ->required()
                    ->live()
                    ->visible(fn (): bool => $this->faltaCobrar !== null),

                Select::make('banco')
                    ->label('¿A qué banco?')
                    ->options(FormularioDeCorreccion::bancos())
                    ->native(false)
                    ->required()
                    ->visible(fn (Get $get): bool => $get('cobrar_con') === FormaDePago::Transferencia->value),
            ])
            /* Un cobro nunca se hace sin que el botón lo diga (§9.M14). */
            ->modalSubmitActionLabel(fn (): string => match (true) {
                $this->faltaCobrar !== null             => 'Cobrar L '.$this->faltaCobrar.' y emitir',
                $this->anterior()?->estaViva() === true => 'Anular la anterior y emitir',
                default                                 => 'Emitir',
            })
            ->action(fn (array $data) => $this->emitir($data));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function emitir(array $data): void
    {
        Gate::authorize('emitir', $this->borrador());

        try {
            $resultado = app(EmisorDeBorrador::class)->emitir(
                borrador: $this->borrador(),
                quien: $this->quien(),
                motivo: is_string($data['motivo'] ?? null) ? $data['motivo'] : '',
                cobrarCon: FormaDePago::tryFrom(is_string($data['cobrar_con'] ?? null) ? $data['cobrar_con'] : ''),
                banco: is_string($data['banco'] ?? null) ? $data['banco'] : null,
            );
        } catch (SihlaException $e) {
            $this->avisarQueNo('No se emitió la factura', $e);

            return;
        }

        $sobra = $resultado->hayQueDevolver();

        Notification::make()
            ->success()
            ->title('Factura '.$resultado->factura?->numero)
            ->body('L '.number_format((float) $resultado->total->redondeado(2), 2).'.'.($sobra === null
                ? ''
                : ' Al paciente le quedan L '.number_format((float) $sobra->redondeado(2), 2).' a favor: hay que devolvérselos.'))
            ->persistent()
            ->send();

        /* Emitir abre el papel, como desde la cuenta (Mauricio, 11-oct-2026). */
        $this->redirect(FacturaResource::getUrl('index', [
            'tableAction'       => 'imprimir',
            'tableActionRecord' => $resultado->factura?->getKey(),
        ]));
    }

    private function guardarYCalcular(): bool
    {
        $this->authorizeAccess();

        try {
            $servicio = app(EmisorDeBorrador::class);
            $servicio->guardar($this->borrador(), $this->conLosCargos($this->form->getState()), $this->quien());
            $resultado = $servicio->simular($this->borrador(), $this->quien());
        } catch (SihlaException $e) {
            $this->avisarQueNo('Todavía no se puede emitir', $e);

            return false;
        }

        $this->faltaCobrar = $resultado->faltaCobrar()
            ? number_format((float) $resultado->saldoDelPaciente->redondeado(2), 2)
            : null;

        $this->resumen = $this->enPalabras($resultado);

        return true;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws Halt
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $this->pendiente = app(EmisorDeBorrador::class)->guardar(
                $this->borrador(),
                $this->conLosCargos($data),
                $this->quien(),
            );
        } catch (SihlaException $e) {
            $this->avisarQueNo('No se guardó', $e);

            throw new Halt;
        }

        return $record->refresh();
    }

    protected function getSavedNotification(): ?Notification
    {
        if ($this->pendiente !== null) {
            return Notification::make()->warning()->title('Guardado. Para emitirlo falta algo')->body($this->pendiente)->persistent();
        }

        return Notification::make()
            ->success()
            ->title('Guardado')
            ->body('Total: L '.number_format((float) ($this->borrador()->total ?? '0'), 2));
    }

    private function enPalabras(ResultadoDeCorreccion $resultado): string
    {
        $lempiras = static fn (string $monto): string => 'L '.number_format((float) $monto, 2);
        $factura = $this->anterior();

        $partes = ['Sale por '.$lempiras($resultado->total->redondeado(2)).', con número nuevo y fecha de hoy.'];

        if ($factura instanceof Factura && $factura->estaViva()) {
            $partes[] = 'La '.$factura->numero.' queda anulada y su número no se libera. Si ya se entregó el papel, '
                .'no sigas: eso es una nota de crédito.';
        }

        if ($resultado->aCargoDelSeguro->mayorQue('0')) {
            $partes[] = 'El seguro pone '.$lempiras($resultado->aCargoDelSeguro->redondeado(2)).'.';
        }

        $sobra = $resultado->hayQueDevolver();

        if ($sobra !== null) {
            $partes[] = 'Al paciente le quedan '.$lempiras($sobra->redondeado(2)).' a favor.';
        }

        return implode(' ', $partes);
    }

    /**
     * Los cargos vistos salen de la página y no del formulario: el
     * navegador no los toca.
     *
     * @param array<string, mixed> $datos
     *
     * @return array<string, mixed>
     */
    private function conLosCargos(array $datos): array
    {
        return array_merge($datos, ['cargos_vistos' => $this->cargosVistos]);
    }

    private function avisarQueNo(string $titulo, SihlaException $e): void
    {
        Notification::make()->danger()->title($titulo)->body($e->getMessage())->persistent()->send();
    }

    private function anterior(): ?Factura
    {
        $borrador = $this->borrador();

        return $borrador->factura_id === null ? null : $borrador->factura;
    }

    private function borrador(): FacturaBorrador
    {
        $registro = $this->getRecord();

        abort_unless($registro instanceof FacturaBorrador, 404);

        return $registro;
    }

    private function quien(): User
    {
        $usuario = auth()->user();

        abort_unless($usuario instanceof User, 403);

        return $usuario;
    }
}
