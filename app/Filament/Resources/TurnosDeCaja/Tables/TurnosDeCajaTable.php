<?php

declare(strict_types=1);

namespace App\Filament\Resources\TurnosDeCaja\Tables;

use App\Domain\Enums\EstadoTurnoDeCaja;
use App\Domain\ValueObjects\Decimal;
use App\Filament\Resources\TurnosDeCaja\Actions\CorregirFondoAction;
use App\Models\TurnoDeCaja;
use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class TurnosDeCajaTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            /*
             * ─────────────────────────────────────────────────────────
             * UN TURNO SE LEE COMO UN ARQUEO (12-oct-2026)
             * ─────────────────────────────────────────────────────────
             *
             * Quién, cuándo, y si cuadró. La diferencia ya no es un
             * «-20,00 HNL» que hay que interpretar: dice «Cuadró»,
             * «Faltan L 20.00» o «Sobran L 5.00». Las horas dicen
             * «Cerró 18:05» o «Sigue abierto», no «13:17 →».
             *
             * Abiertos / No cuadraron son pestañas en «ListTurnosDeCaja».
             */
            ->columns([
                TextColumn::make('nombre')
                    ->label('Turno')
                    ->state(fn (TurnoDeCaja $record): string => filled($record->nombre) ? (string) $record->nombre : $record->numero)
                    ->description(fn (TurnoDeCaja $record): ?string => filled($record->nombre) ? $record->numero : null)
                    ->weight('medium')
                    ->searchable(['numero', 'nombre']),

                /*
                 * Quién abrió y quién contó pueden ser personas distintas
                 * (13-oct-2026): la administración abre y la cajera del
                 * turno cierra. El que contó es el que responde por el
                 * arqueo, así que va debajo cuando no es el mismo.
                 */
                TextColumn::make('usuario.name')
                    ->label('Abrió')
                    ->description(fn (TurnoDeCaja $record): ?string => self::quienCerro($record))
                    ->searchable(),

                TextColumn::make('abierto_en')
                    ->label('Cuándo')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->description(fn (TurnoDeCaja $record): string => self::cierre($record)),

                TextColumn::make('fondo_inicial')
                    ->label('Fondo')
                    ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))
                    ->alignEnd()
                    ->toggleable(),

                /*
                 * Esperado y contado se escriben al cerrar. Con el turno
                 * abierto todavía no existen: el esperado en vivo está
                 * en «Caja», que es donde se lo necesita.
                 */
                TextColumn::make('efectivo_esperado')
                    ->label('Tenía que haber')
                    ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))
                    ->alignEnd()
                    ->placeholder('—'),

                TextColumn::make('efectivo_contado')
                    ->label('Se contó')
                    ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))
                    ->alignEnd()
                    ->placeholder('—'),

                /*
                 * 🔴 LA COLUMNA QUE JUSTIFICA LA PANTALLA.
                 *
                 * Verde si cuadró, roja si falta, amarilla si sobra: un
                 * sobrante también es un error —casi siempre un vuelto
                 * mal dado— y esconderlo enseña a no reportarlo.
                 */
                TextColumn::make('diferencia')
                    ->label('Resultado')
                    ->badge()
                    ->formatStateUsing(fn (TurnoDeCaja $record): string => self::resultado($record))
                    ->color(fn (TurnoDeCaja $record): string => self::colorDelResultado($record))
                    ->placeholder('—')
                    ->description(fn (TurnoDeCaja $record): ?string => $record->notas_cierre === null
                        ? null
                        : Str::limit($record->notas_cierre, 40))
                    ->tooltip(fn (TurnoDeCaja $record): ?string => $record->notas_cierre),

                /*
                 * El cierre del POS (8-dic-2026): el total del papel y,
                 * debajo, si cuadró con lo cobrado con tarjeta. Los turnos
                 * de antes no lo tienen.
                 */
                TextColumn::make('tarjeta_pos')
                    ->label('POS')
                    ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))
                    ->description(fn (TurnoDeCaja $record): ?string => self::resultadoDelPos($record))
                    ->alignEnd()
                    ->placeholder('—'),

                TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (EstadoTurnoDeCaja $state): string => $state->etiqueta())
                    ->color(fn (EstadoTurnoDeCaja $state): string => $state->color()),
            ])
            /*
             * Mauricio, 4-dic-2026: «debe poder imprimirse el cierre de
             * acá también», y el super administrador corrige el fondo
             * que se olvidó escribir al abrir.
             */
            ->recordActions([
                Action::make('imprimirCierre')
                    ->label('Imprimir cierre')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->color('gray')
                    ->visible(fn (TurnoDeCaja $record): bool => $record->estado === EstadoTurnoDeCaja::Cerrado
                        && Gate::allows('view', $record))
                    ->modalHeading(fn (TurnoDeCaja $record): string => 'Cierre del '.$record->etiquetaCorta())
                    ->modalIcon(Heroicon::OutlinedPrinter)
                    ->modalIconColor('warning')
                    ->modalWidth(Width::SevenExtraLarge)
                    ->modalContent(fn (TurnoDeCaja $record): View => view('turnos.modal', ['turno' => $record]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Listo'),

                CorregirFondoAction::make(),
            ]);
    }

    /**
     * «Cerró Rosa» cuando la que contó no es quien abrió; nada si es la
     * misma persona o si sigue abierto.
     */
    private static function quienCerro(TurnoDeCaja $turno): ?string
    {
        if ($turno->cerrado_por === null || $turno->cerrado_por === $turno->usuario_id) {
            return null;
        }

        return 'Cerró '.($turno->cerradoPor->name ?? 'otra persona');
    }

    /**
     * «Cerró 18:05», «Cerró el 10/09 a las 07:12» o «Sigue abierto».
     */
    private static function cierre(TurnoDeCaja $turno): string
    {
        if ($turno->cerrado_en === null) {
            return 'Sigue abierto';
        }

        return $turno->cerrado_en->isSameDay($turno->abierto_en)
            ? 'Cerró '.$turno->cerrado_en->format('H:i')
            : 'Cerró el '.$turno->cerrado_en->format('d/m').' a las '.$turno->cerrado_en->format('H:i');
    }

    private static function resultado(TurnoDeCaja $turno): string
    {
        if ($turno->diferencia === null) {
            return '—';
        }

        $diferencia = Decimal::de($turno->diferencia);

        if ($diferencia->esCero()) {
            return 'Cuadró';
        }

        $monto = $diferencia->esNegativo() ? Decimal::cero()->restar($diferencia) : $diferencia;

        return ($diferencia->esNegativo() ? 'Faltan ' : 'Sobran ').self::lempiras($monto->redondeado(2));
    }

    private static function resultadoDelPos(TurnoDeCaja $turno): ?string
    {
        if ($turno->tarjeta_diferencia === null) {
            return null;
        }

        $diferencia = Decimal::de($turno->tarjeta_diferencia);

        if ($diferencia->esCero()) {
            return 'Cuadró';
        }

        $monto = $diferencia->esNegativo() ? Decimal::cero()->restar($diferencia) : $diferencia;

        return ($diferencia->esNegativo() ? 'Faltan ' : 'Sobran ').self::lempiras($monto->redondeado(2));
    }

    private static function colorDelResultado(TurnoDeCaja $turno): string
    {
        if ($turno->diferencia === null) {
            return 'gray';
        }

        $diferencia = Decimal::de($turno->diferencia);

        return match (true) {
            $diferencia->esCero()     => 'success',
            $diferencia->esNegativo() => 'danger',
            default                   => 'warning',
        };
    }

    /**
     * «L 1,250.00», como el resto del sistema (§8.6.2-6), y no el
     * «1.250,00 HNL» de `money('HNL')` con el idioma del panel.
     */
    private static function lempiras(mixed $monto): string
    {
        return 'L '.number_format(is_numeric($monto) ? (float) $monto : 0.0, 2);
    }
}
