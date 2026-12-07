<?php

declare(strict_types=1);

namespace App\Filament\Resources\MargenesObjetivo\Tables;

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\RangoEdad;
use App\Domain\ValueObjects\Decimal;
use App\Filament\Resources\MargenesObjetivo\Actions\FijarMargenAction;
use App\Models\MargenObjetivo;
use App\Services\FijadorDeMargenObjetivo;
use App\Services\PoliticaDeDescuentoComercial;
use App\Support\LoQueCubreElPrecio;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Una sola fila: medicamentos y materiales, con lo que rige hoy
 * (2-dic-2026).
 *
 * Mauricio: «no debe crearse uno nuevo, debe reemplazarse el existente»,
 * «se ve horrible» y «medicamento o material es el mismo descuento, así
 * que en vez de dos solo uno». Cada tipo sigue teniendo su fila en la
 * base —el margen y los recargos son de cada uno—, pero lo que se usa, el
 * descuento de ley dentro del precio, es uno para toda la farmacia: se
 * muestra una de las filas y «Cambiar» les escribe a todas
 * (`FijadorDeMargenObjetivo::cambiarLoQueCubreEnFarmacia`). Los recargos y
 * el margen no se muestran (Mauricio: «no los estamos utilizando»).
 */
final class MargenesObjetivoTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->whereIn(
                'id',
                MargenObjetivo::query()
                    ->select('id')
                    ->whereNull('vigencia_hasta')
                    ->whereIn('tipo_item', FijadorDeMargenObjetivo::tiposDeFarmacia())
                    ->orderBy('id')
                    ->limit(1),
            ))
            ->columns([
                TextColumn::make('tipo_item')
                    ->label('Productos')
                    ->state('Medicamentos y materiales')
                    ->weight('bold')
                    ->wrap()
                    ->description('Todo lo de farmacia: medicamentos, insumos y material quirúrgico'),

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

                /*
                 * Cuánto puede rebajar el hospital en farmacia con lo que
                 * cubre el precio hoy (7-dic-2026): se decide acá, así
                 * que se lee acá. Lo calcula la misma política que usan
                 * la cuenta y el cargo.
                 */
                TextColumn::make('descuento_del_hospital')
                    ->label('Descuento del hospital')
                    ->state(fn (): string => 'Hasta '.self::topeEnFarmacia(null)->comoPorcentaje())
                    ->badge()
                    ->color(fn (): string => self::topeEnFarmacia(null)->esCero() ? 'gray' : 'info')
                    ->description(fn (): string => self::topeEnFarmacia(null)->esCero()
                        ? 'Sin descuento del hospital en farmacia'
                        : 'Tercera edad: hasta '.self::topeEnFarmacia(RangoEdad::Tercera)->comoPorcentaje()
                            .' encima del de ley'),
            ])
            ->paginated(false)
            ->recordActions([FijarMargenAction::cambiar()])
            ->toolbarActions([])
            ->emptyStateHeading('Todavía no hay ningún margen definido')
            ->emptyStateDescription('Con «Fijar un margen nuevo» se define el de la farmacia.');
    }

    private static function topeEnFarmacia(?RangoEdad $rango): Decimal
    {
        return app(PoliticaDeDescuentoComercial::class)
            ->topeDeLaCategoria($rango, CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico, now());
    }
}
