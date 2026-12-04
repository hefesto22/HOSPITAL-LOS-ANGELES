<?php

declare(strict_types=1);

namespace App\Filament\Resources\TurnosDeCaja\Actions;

use App\Domain\Enums\EstadoTurnoDeCaja;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\TurnoDeCaja;
use App\Services\AbridorDeTurnoDeCaja;
use App\Support\NumeroDeFormulario;
use App\Support\UsuarioAutenticado;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Corregir el fondo con que se abrió un turno (Mauricio, 4-dic-2026: «se
 * les olvidó colocarlo»). Solo el super administrador
 * (`TurnoDeCajaPolicy::corregirFondo`), con motivo; el servicio deja el
 * antes y el después en el registro de actividad.
 *
 * La misma acción va en «Caja», junto al fondo del turno abierto, y en
 * cada fila de «Turnos de caja».
 */
final class CorregirFondoAction
{
    public static function make(string $nombre = 'corregirFondo'): Action
    {
        return Action::make($nombre)
            ->label('Corregir fondo')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('warning')
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->modalIconColor('warning')
            ->modalHeading(fn (?TurnoDeCaja $record): string => 'Corregir el fondo del '.($record?->etiquetaCorta() ?? 'turno'))
            ->modalDescription(fn (?TurnoDeCaja $record): string => $record?->estado === EstadoTurnoDeCaja::Cerrado
                ? 'El turno ya se cerró: el arqueo se rehace con el fondo nuevo. Lo que se contó no cambia.'
                : 'El efectivo que había en la gaveta antes de cobrarle a nadie.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Corregir')
            ->visible(fn (?TurnoDeCaja $record): bool => $record instanceof TurnoDeCaja
                && Gate::allows('corregirFondo', $record))
            ->fillForm(fn (?TurnoDeCaja $record): array => [
                'fondo_inicial' => $record?->fondo_inicial,
            ])
            ->schema([
                TextInput::make('fondo_inicial')
                    ->label('Fondo con que se abrió')
                    ->required()
                    ->prefix('L')
                    ->inputMode('decimal'),

                CampoMayusculas::area('motivo')
                    ->label('Motivo')
                    ->required()
                    ->minLength(10)
                    ->maxLength(250)
                    ->rows(2)
                    ->placeholder('EJ.: SE ABRIÓ SIN ESCRIBIR EL FONDO; EN LA GAVETA HABÍA L 1,000'),
            ])
            ->action(function (?TurnoDeCaja $record, array $data): void {
                if (! $record instanceof TurnoDeCaja || Gate::denies('corregirFondo', $record)) {
                    return;
                }

                $fondo = NumeroDeFormulario::aDecimal($data['fondo_inicial'] ?? null, 2);

                if (! $fondo instanceof Decimal) {
                    Notification::make()->danger()->title('Escribí el fondo con números.')->send();

                    return;
                }

                try {
                    $turno = app(AbridorDeTurnoDeCaja::class)->corregirFondo(
                        turno: $record,
                        fondo: $fondo,
                        motivo: is_string($data['motivo'] ?? null) ? $data['motivo'] : null,
                        quien: UsuarioAutenticado::id(),
                    );
                } catch (SihlaException $e) {
                    Notification::make()->danger()->title('No se corrigió el fondo')->body($e->getMessage())->persistent()->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Fondo corregido')
                    ->body($turno->etiquetaCorta().' ahora arranca con L '.number_format((float) $turno->fondo_inicial, 2).'.')
                    ->send();
            });
    }
}
