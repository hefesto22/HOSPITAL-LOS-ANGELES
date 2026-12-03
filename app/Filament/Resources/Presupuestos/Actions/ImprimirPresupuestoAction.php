<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\Actions;

use App\Domain\Enums\EstadoPresupuesto;
use App\Models\Presupuesto;
use App\Services\CotizadorDePresupuesto;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Imprimir la cotización (Mauricio, 3-dic-2026).
 *
 * Abre el papel en un modal, igual que la factura desde su lista: quien
 * cotiza mira la hoja, la manda a la impresora y sigue. Adentro va un
 * iframe con la página de `presupuestos.imprimir` —ver
 * `resources/views/presupuestos/modal.blade.php`—.
 *
 * Lo ve quien puede ver el presupuesto: la ruta vuelve a preguntarle a
 * la policy.
 *
 * ─────────────────────────────────────────────────────────────────────
 * IMPRIMIR LA MARCA COMO ENVIADA (Mauricio, 3-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «Una vez se imprima, cambia a estado enviada». El botón «Imprimir» es
 * el del pie del modal: primero marca —si sigue vigente, todavía no
 * estaba marcada y quien imprime puede editarla— y después le pide al
 * iframe que imprima. El modal se queda abierto (`halt()`): cerrarlo
 * se llevaría el iframe antes de que salga el diálogo de impresión.
 *
 * Quien solo puede VER la cotización la imprime igual, sin marcar nada.
 */
final class ImprimirPresupuestoAction
{
    public static function make(): Action
    {
        return Action::make('imprimir')
            ->label('Imprimir')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->modalHeading(fn (Presupuesto $record): string => $record->titulo.' · '.$record->numero)
            ->modalDescription(fn (Presupuesto $record): string => 'A nombre de '.$record->nombreDelCliente().'. Así sale el papel que se le entrega.')
            ->modalWidth('7xl')
            ->modalContent(fn (Presupuesto $record): View => view('presupuestos.modal', [
                'presupuesto' => $record,
            ]))
            ->modalSubmitActionLabel('Imprimir')
            ->modalSubmitAction(fn (Action $action): Action => $action->icon(Heroicon::OutlinedPrinter))
            ->modalCancelActionLabel('Cerrar')
            ->action(function (Presupuesto $record, Component $livewire, Action $action): void {
                self::marcarComoEnviada($record);

                $livewire->js("document.querySelector('[data-papel-de-la-cotizacion]')?.contentWindow?.focus(); document.querySelector('[data-papel-de-la-cotizacion]')?.contentWindow?.print()");

                $action->halt();
            });
    }

    private static function marcarComoEnviada(Presupuesto $presupuesto): void
    {
        if ($presupuesto->estado !== EstadoPresupuesto::Borrador
            || $presupuesto->fueEnviado()
            || ! Gate::allows('update', $presupuesto)) {
            return;
        }

        $quien = auth()->id();

        app(CotizadorDePresupuesto::class)->marcarEnviado(
            $presupuesto,
            is_numeric($quien) ? (int) $quien : null,
            now(),
        );

        Notification::make()
            ->success()
            ->title('Marcada como enviada')
            ->send();
    }
}
