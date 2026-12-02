<?php

declare(strict_types=1);

namespace App\Filament\Resources\MargenesObjetivo\Tables;

use App\Domain\ValueObjects\Decimal;
use App\Filament\Resources\MargenesObjetivo\Actions\FijarMargenAction;
use App\Models\MargenObjetivo;
use App\Support\LoQueCubreElPrecio;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Una fila por tipo —medicamentos, insumos—, con lo que rige hoy
 * (2-dic-2026).
 *
 * Mauricio: «no debe crearse uno nuevo, debe reemplazarse el existente»
 * y «se ve horrible». La fila se cambia en su lugar con «Cambiar», así
 * que la tabla es la configuración tal cual está: primero lo que más se
 * mira —el descuento de ley dentro del precio—, después los recargos y
 * al final el margen, que en farmacia casi no cuenta. Las filas que se
 * cerraron antes de esa fecha no se muestran: ya no rigen.
 */
final class MargenesObjetivoTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereNull('vigencia_hasta'))
            ->columns([
                /*
                 * ⚠️ `->state()` y NO `formatStateUsing()`: con `tipo_item`
                 * nulo —la fila del default— Filament corta antes de
                 * formatear y pinta la celda vacía.
                 */
                TextColumn::make('tipo_item')
                    ->label('Productos')
                    ->state(fn (MargenObjetivo $record): string => $record->tipo_item?->etiqueta() ?? 'Todo lo demás')
                    ->weight('bold')
                    ->wrap()
                    ->description(fn (MargenObjetivo $record): string => 'Rige desde el '
                        .$record->vigencia_desde->format('d/m/Y')),

                TextColumn::make('cubre_descuento')
                    ->label('Descuento de ley dentro del precio')
                    ->state(fn (MargenObjetivo $record): string => LoQueCubreElPrecio::rotulo($record->cubreDescuento()))
                    ->badge()
                    ->color(function (MargenObjetivo $record): string {
                        $cubre = $record->cubreDescuento();

                        return match (true) {
                            ! $cubre instanceof Decimal => 'gray',
                            $cubre->esCero()            => 'success',
                            default                     => 'warning',
                        };
                    })
                    ->description(function (MargenObjetivo $record): string {
                        $cubre = $record->cubreDescuento();

                        return match (true) {
                            ! $cubre instanceof Decimal => 'El precio sube; la cuarta edad paga lo escrito',
                            $cubre->esCero()            => 'Lo escrito es el precio de todos',
                            default                     => 'El resto es descuento real',
                        };
                    }),

                TextColumn::make('recargo_envase')
                    ->label('Al fraccionar')
                    ->state(fn (MargenObjetivo $record): string => 'Blíster +'.$record->recargoEnvase()->comoPorcentaje())
                    ->description(fn (MargenObjetivo $record): string => 'Suelta +'.$record->recargoSuelta()->comoPorcentaje()),

                TextColumn::make('porcentaje')
                    ->label('Margen sobre el costo')
                    ->state(fn (MargenObjetivo $record): string => $record->fraccion()->comoPorcentaje())
                    ->color('gray')
                    ->description('Solo con costo de compra'),
            ])
            ->defaultSort('tipo_item', 'desc')
            ->paginated(false)
            ->recordActions([FijarMargenAction::cambiar()])
            ->toolbarActions([])
            ->emptyStateHeading('Todavía no hay ningún margen definido')
            ->emptyStateDescription('Con «Fijar un margen nuevo» se define el de medicamentos y el de insumos.');
    }
}
