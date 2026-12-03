<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\Actions;

use App\Models\Presupuesto;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;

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
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar');
    }
}
