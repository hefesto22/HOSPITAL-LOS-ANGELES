<?php

declare(strict_types=1);

namespace App\Filament\Resources\Facturas\Pages;

use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\ResultadoDeCorreccion;
use App\Filament\Resources\Facturas\FacturaResource;
use App\Models\Factura;
use App\Models\User;
use App\Services\EditorDeFactura;
use App\Support\FormularioDeCorreccion;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

/**
 * Corregir una factura emitida (ADR-0010).
 *
 * Esta página solo junta y muestra. Lo que se tecleó lo traduce
 * `FormularioDeCorreccion`, y lo aplica `EditorDeFactura` en su
 * transacción: si algo falla, no se guarda nada y el aviso dice por qué.
 */
class EditFactura extends EditRecord
{
    protected static string $resource = FacturaResource::class;

    /**
     * Cuántas correcciones tenía al abrirla. Si al guardar tiene más,
     * alguien la corrigió mientras tanto y no se le pisa el cambio.
     */
    #[Locked]
    public int $versionVista = 0;

    /** Lo que dio el último «Calcular», o nulo si después se cambió algo. */
    #[Locked]
    public ?string $faltaCobrar = null;

    protected ?ResultadoDeCorreccion $resultado = null;

    public function getHeading(): string
    {
        return 'Editar la factura '.$this->factura()->numero;
    }

    public function getSubheading(): ?string
    {
        $factura = $this->factura();

        return $factura->paciente_nombre.' · emitida el '.$factura->emitida_en->format('d/m/Y H:i')
            .' · L '.number_format((float) $factura->total, 2)
            .'. Conserva su número, su CAI y su fecha.';
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $this->versionVista = (int) $this->factura()->ediciones()->max('version');

        return FormularioDeCorreccion::llenar($this->factura());
    }

    /**
     * Livewire lo llama con cada cambio del formulario: el cálculo de
     * antes ya no vale.
     */
    public function updatedData(): void
    {
        $this->faltaCobrar = null;
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('calcular')
                ->label('Calcular')
                ->icon(Heroicon::OutlinedCalculator)
                ->color('gray')
                ->action(fn () => $this->calcular()),

            /* Un cobro nunca se hace sin que el botón lo diga. */
            $this->getSaveFormAction()
                ->label(fn (): string => match (true) {
                    blank($this->data['cobrar_con'] ?? null) => 'Guardar la corrección',
                    $this->faltaCobrar === null              => 'Guardar y cobrar la diferencia',
                    default                                  => 'Guardar y cobrar L '.$this->faltaCobrar,
                }),

            $this->getCancelFormAction(),
        ];
    }

    public function calcular(): void
    {
        $this->authorizeAccess();

        try {
            $resultado = app(EditorDeFactura::class)->simular(
                $this->factura(),
                FormularioDeCorreccion::leer($this->factura(), $this->form->getRawState(), $this->versionVista),
                $this->quien(),
            );
        } catch (SihlaException $e) {
            $this->avisarQueNo('Así no se puede guardar', $e);

            return;
        }

        $this->faltaCobrar = $resultado->faltaCobrar()
            ? number_format((float) $resultado->saldoDelPaciente->redondeado(2), 2)
            : null;

        Notification::make()
            ->info()
            ->title('Quedaría en L '.number_format((float) $resultado->totalAhora->redondeado(2), 2))
            ->body($this->enPalabras($resultado).' Todavía no se guardó nada.')
            ->persistent()
            ->send();
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws Halt
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            $this->resultado = app(EditorDeFactura::class)->editar(
                $this->factura(),
                FormularioDeCorreccion::leer($this->factura(), $data, $this->versionVista),
                $this->quien(),
            );
        } catch (SihlaException $e) {
            $this->avisarQueNo('No se guardó la corrección', $e);

            throw new Halt;
        }

        return $record->refresh();
    }

    protected function getSavedNotification(): ?Notification
    {
        $aviso = Notification::make()->success()->title('Factura corregida');

        return $this->resultado instanceof ResultadoDeCorreccion
            ? $aviso->body($this->enPalabras($this->resultado).' El cambio quedó en su historial.')
            : $aviso;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    private function enPalabras(ResultadoDeCorreccion $resultado): string
    {
        $lempiras = static fn (string $monto): string => 'L '.number_format((float) $monto, 2);

        $partes = ['Antes '.$lempiras($resultado->totalAntes->redondeado(2)).', ahora '.$lempiras($resultado->totalAhora->redondeado(2)).'.'];

        if ($resultado->aCargoDelSeguro->mayorQue('0')) {
            $partes[] = 'El seguro pone '.$lempiras($resultado->aCargoDelSeguro->redondeado(2)).'.';
        }

        if ($resultado->recibo !== null) {
            $partes[] = 'Se le cobraron '.$lempiras($resultado->recibo->total).' al paciente, recibo '.$resultado->recibo->numero.'.';
        }

        if ($resultado->faltaCobrar()) {
            $partes[] = 'Al paciente le falta pagar '.$lempiras($resultado->saldoDelPaciente->redondeado(2)).'.';
        }

        $sobra = $resultado->hayQueDevolver();

        if ($sobra !== null) {
            $partes[] = 'Al paciente le quedan '.$lempiras($sobra->redondeado(2)).' a favor: hay que devolvérselos.';
        }

        return implode(' ', $partes);
    }

    private function avisarQueNo(string $titulo, SihlaException $e): void
    {
        Notification::make()->danger()->title($titulo)->body($e->getMessage())->persistent()->send();
    }

    private function factura(): Factura
    {
        $registro = $this->getRecord();

        abort_unless($registro instanceof Factura, 404);

        return $registro;
    }

    private function quien(): User
    {
        $usuario = auth()->user();

        abort_unless($usuario instanceof User, 403);

        return $usuario;
    }
}
