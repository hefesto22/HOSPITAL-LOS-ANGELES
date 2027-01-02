<?php

declare(strict_types=1);

namespace App\Filament\Resources\TurnosDeCaja\Tables;

use App\Domain\ValueObjects\Decimal;
use App\Filament\Resources\TurnosDeCaja\Actions\CorregirFondoAction;
use App\Filament\Resources\TurnosDeCaja\Pages\ListTurnosDeCaja;
use App\Models\TurnoDeCaja;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class TurnosDeCajaTable
{
    public static function configure(Table $table): Table
    {
        $pagina = $table->getLivewire();

        return $table
            ->defaultSort('id', 'desc')
            ->stackedOnMobile()
            /*
             * ─────────────────────────────────────────────────────────
             * UN TURNO SE LEE COMO UN ARQUEO (12-oct-2026, 2-ene-2027)
             * ─────────────────────────────────────────────────────────
             *
             * Cuándo, quién lo contó, si cuadró la gaveta y si cuadró el
             * POS, y al final cómo está el corte: la administración lo
             * dice ahí mismo con «Bien» o «Mal» (`RevisorDeCierres`).
             *
             * La diferencia no es un «-20,00 HNL» que hay que interpretar:
             * dice «Cuadró», «Faltan L 20.00» o «Sobran L 5.00», y debajo
             * va lo que explicó quien cerró.
             *
             * Las pestañas y las ventanas están en `ListTurnosDeCaja`.
             */
            ->columns([
                ViewColumn::make('nombre')
                    ->label('Turno')
                    ->view('filament.turnos.turno')
                    ->searchable(['numero', 'nombre']),

                /*
                 * Quién abrió y quién contó pueden ser personas distintas
                 * (13-oct-2026). El que contó responde por el arqueo y es
                 * quien lo corrige, así que va primero.
                 */
                TextColumn::make('cerradoPor.name')
                    ->label('Lo cerró')
                    ->wrap()
                    ->placeholder('—')
                    ->description(fn (TurnoDeCaja $record): ?string => self::quienAbrio($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->whereHas('cerradoPor', fn (Builder $quien): Builder => $quien->where('name', 'ilike', "%{$search}%"))
                        ->orWhereHas('usuario', fn (Builder $quien): Builder => $quien->where('name', 'ilike', "%{$search}%"))),

                TextColumn::make('fondo_inicial')
                    ->label('Fondo')
                    ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),

                /*
                 * Esperado y contado se escriben al cerrar. Con el turno
                 * abierto todavía no existen: el esperado en vivo está
                 * en «Caja», que es donde se lo necesita.
                 */
                TextColumn::make('efectivo_esperado')
                    ->label('Tenía que haber')
                    ->wrapHeader()
                    ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))
                    ->alignEnd()
                    ->placeholder('—'),

                TextColumn::make('efectivo_contado')
                    ->label('Se contó')
                    ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))
                    ->weight('semibold')
                    ->alignEnd()
                    ->placeholder('—'),

                /*
                 * 🔴 LAS COLUMNAS QUE JUSTIFICAN LA PANTALLA.
                 *
                 * Verde si cuadró, roja si falta, amarilla si sobra: un
                 * sobrante también es un error —casi siempre un vuelto
                 * mal dado— y esconderlo enseña a no reportarlo.
                 */
                TextColumn::make('diferencia')
                    ->label('Gaveta')
                    ->wrap()
                    ->extraCellAttributes(['class' => 'ct-celda'])
                    ->weight('semibold')
                    ->formatStateUsing(fn (TurnoDeCaja $record): string => self::resultado($record->diferencia))
                    ->color(fn (TurnoDeCaja $record): string => self::colorDelResultado($record->diferencia))
                    ->placeholder('—')
                    ->description(fn (TurnoDeCaja $record): ?string => self::noCuadra($record->diferencia) ? self::queExplico($record) : null)
                    ->tooltip(fn (TurnoDeCaja $record): ?string => self::noCuadra($record->diferencia) ? $record->notas_cierre : null),

                /*
                 * El cierre del POS (8-dic-2026): si el total de su papel
                 * cuadró con lo cobrado con tarjeta. Los turnos de antes
                 * no lo tienen.
                 */
                TextColumn::make('tarjeta_diferencia')
                    ->label('POS')
                    ->wrap()
                    ->extraCellAttributes(['class' => 'ct-celda'])
                    ->weight('semibold')
                    ->formatStateUsing(fn (TurnoDeCaja $record): string => self::resultado($record->tarjeta_diferencia))
                    ->color(fn (TurnoDeCaja $record): string => self::colorDelResultado($record->tarjeta_diferencia))
                    ->placeholder('—')
                    ->description(fn (TurnoDeCaja $record): ?string => self::noCuadra($record->tarjeta_diferencia) && ! self::noCuadra($record->diferencia)
                        ? self::queExplico($record)
                        : null)
                    ->tooltip(fn (TurnoDeCaja $record): ?string => $record->tarjeta_pos === null
                        ? null
                        : 'Su papel dice '.self::lempiras($record->tarjeta_pos).' y se cobró '.self::lempiras($record->tarjeta_esperada).' con tarjeta'),

                ViewColumn::make('revision')
                    ->label('¿Cómo está el corte?')
                    ->view('filament.turnos.revision'),
            ])
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle)
            ->emptyStateHeading(fn (ListTurnosDeCaja $livewire): string => match ($livewire->activeTab) {
                'por_revisar'  => 'Todos los cortes están revisados',
                'por_corregir' => 'No hay cortes por corregir',
                'descuadrados' => 'Todos los turnos cuadraron',
                default        => 'Todavía no hay turnos de caja',
            })
            ->toolbarActions($pagina instanceof ListTurnosDeCaja ? [$pagina->marcarBienLosQueCuadranAction()] : [])
            /*
             * El super administrador corrige el fondo que se olvidó
             * escribir al abrir (4-dic-2026). Imprimir el cierre va en el
             * turno, a la izquierda.
             */
            ->recordActions([
                CorregirFondoAction::make()->iconButton()->tooltip('Corregir el fondo'),
            ]);
    }

    /**
     * «Lo abrió Rosa», cuando la que abrió no es quien contó o cuando
     * sigue abierto.
     */
    private static function quienAbrio(TurnoDeCaja $turno): ?string
    {
        return $turno->cerrado_por === $turno->usuario_id ? null : 'Lo abrió '.($turno->usuario->name ?? 'otra persona');
    }

    private static function queExplico(TurnoDeCaja $turno): ?string
    {
        return $turno->notas_cierre === null ? null : Str::limit($turno->notas_cierre, 45);
    }

    private static function noCuadra(?string $diferencia): bool
    {
        return $diferencia !== null && ! Decimal::de($diferencia)->esCero();
    }

    private static function resultado(?string $diferencia): string
    {
        if ($diferencia === null) {
            return '—';
        }

        $diferencia = Decimal::de($diferencia);

        if ($diferencia->esCero()) {
            return 'Cuadró';
        }

        $monto = $diferencia->esNegativo() ? Decimal::cero()->restar($diferencia) : $diferencia;

        /* Con espacios que no cortan: «Faltan L» en un renglón y «500.00» en otro se lee mal. */
        return str_replace(' ', "\u{00A0}", ($diferencia->esNegativo() ? 'Faltan ' : 'Sobran ').self::lempiras($monto->redondeado(2)));
    }

    private static function colorDelResultado(?string $diferencia): string
    {
        if ($diferencia === null) {
            return 'gray';
        }

        $diferencia = Decimal::de($diferencia);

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
