<?php

declare(strict_types=1);

namespace App\Filament\Resources\MargenesObjetivo\Tables;

use App\Domain\ValueObjects\Decimal;
use App\Filament\Resources\MargenesObjetivo\Actions\FijarMargenAction;
use App\Models\MargenObjetivo;
use App\Support\LoQueCubreElPrecio;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * El historial completo, con el vigente arriba.
 *
 * Se muestran también los cerrados: son la explicación de los precios de
 * ayer, y esconderlos convertiría la tabla en un valor de configuración
 * con pasos de más.
 */
final class MargenesObjetivoTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                /*
                 * ⚠️ `->state()` y NO `formatStateUsing()`.
                 *
                 * Con `tipo_item` nulo —la fila del default— Filament
                 * corta antes de formatear y pinta la celda vacía. En
                 * pantalla se veía una fila de margen que no decía para
                 * qué era, y la descripción tampoco salía. El cierre
                 * estaba bien escrito y nunca se ejecutaba.
                 *
                 * `->state()` reemplaza el estado resuelto y devuelve
                 * SIEMPRE una cadena, así que no queda nulo que cortar.
                 */
                TextColumn::make('tipo_item')
                    ->label('Se aplica a')
                    ->state(fn (MargenObjetivo $record): string => $record->tipo_item?->etiqueta() ?? 'Todo lo demás')
                    ->badge()
                    ->color(fn (MargenObjetivo $record): string => $record->esElDefault() ? 'gray' : 'primary')
                    ->description(fn (MargenObjetivo $record): ?string => $record->esElDefault()
                        ? 'Cualquier tipo que no tenga margen propio'
                        : null),

                TextColumn::make('porcentaje')
                    ->label('Margen sobre el costo')
                    ->weight('bold')
                    ->formatStateUsing(fn (MargenObjetivo $record): string => $record->fraccion()->comoPorcentaje())
                    ->description(fn (MargenObjetivo $record): string => 'L 100 de costo se venden dejando L '
                        .Decimal::de('100')->por($record->fraccion())->redondeado(2)),

                /*
                 * Cuánto más se cobra por unidad al fraccionar: el
                 * blíster sacado de la caja y la tableta suelta
                 * (Mauricio, 11-oct-2026).
                 */
                TextColumn::make('recargo_envase')
                    ->label('Al fraccionar')
                    ->state(fn (MargenObjetivo $record): string => 'Envase chico +'
                        .$record->recargoEnvase()->comoPorcentaje())
                    ->description(fn (MargenObjetivo $record): string => 'Suelta +'
                        .$record->recargoSuelta()->comoPorcentaje()),

                /*
                 * Cuánto del descuento de ley va dentro del precio de
                 * farmacia (2-dic-2026). `->state()` por la misma razón
                 * que la primera columna: vacío es un valor —«todo el de
                 * ley»—, no una celda en blanco.
                 */
                TextColumn::make('cubre_descuento')
                    ->label('Descuento de ley en el precio')
                    ->state(fn (MargenObjetivo $record): string => LoQueCubreElPrecio::rotulo($record->cubreDescuento()))
                    ->description(function (MargenObjetivo $record): string {
                        $cubre = $record->cubreDescuento();

                        return match (true) {
                            ! $cubre instanceof Decimal => 'La cuarta edad paga lo escrito',
                            $cubre->esCero()            => 'Lo escrito es el precio de todos',
                            default                     => 'El resto es descuento real',
                        };
                    }),

                TextColumn::make('vigencia_desde')
                    ->label('Desde')
                    ->date('d/m/Y')
                    ->sortable(),

                /*
                 * El color se decide con `$record` y no con `$state`: la
                 * columna tiene cast de fecha, así que lo que llega al
                 * cierre es un Carbon, no la cadena que uno esperaría.
                 */
                TextColumn::make('vigencia_hasta')
                    ->label('Hasta')
                    ->date('d/m/Y')
                    ->placeholder('Vigente')
                    ->badge()
                    ->color(fn (MargenObjetivo $record): string => $record->vigencia_hasta === null
                        ? 'success'
                        : 'gray'),

                /*
                 * Corto en la tabla y entero al pasar el mouse: con la
                 * columna del descuento de ley, el texto completo
                 * apretaba la fila a una palabra por renglón.
                 */
                TextColumn::make('motivo')
                    ->label('Por qué')
                    ->limit(60)
                    ->tooltip(fn (MargenObjetivo $record): string => $record->motivo)
                    ->wrap()
                    ->toggleable(),
            ])
            /*
             * El vigente arriba, y dentro de cada fecha el específico
             * antes que el default: es el orden en que el resolutor los
             * consulta, así que la tabla se lee igual que la decisión.
             */
            ->defaultSort('vigencia_desde', 'desc')
            ->paginated([25, 50])
            ->recordActions([FijarMargenAction::cambiar()])
            ->toolbarActions([])
            ->emptyStateHeading('Todavía no hay ningún margen definido')
            ->emptyStateDescription(
                'Sin margen no hay precio que calcular: la calculadora se niega a inventar uno.'
            );
    }
}
