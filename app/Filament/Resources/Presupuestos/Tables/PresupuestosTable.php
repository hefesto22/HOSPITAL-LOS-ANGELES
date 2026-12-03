<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\Tables;

use App\Domain\Enums\EstadoPresupuesto;
use App\Filament\Resources\Presupuestos\Actions\ImprimirPresupuestoAction;
use App\Models\Presupuesto;
use Filament\Actions\EditAction;
use Filament\Support\Enums\Size;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PresupuestosTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('numero')
                    ->label('Número')
                    ->badge()
                    ->color('warning')
                    ->searchable()
                    ->sortable(),

                /*
                 * A nombre de quién: el paciente registrado, o el nombre
                 * escrito a mano de quien solo pidió la cotización
                 * (3-dic-2026). Se busca por los dos.
                 */
                TextColumn::make('a_nombre_de')
                    ->label('A nombre de')
                    ->weight('bold')
                    ->state(fn (Presupuesto $record): string => $record->nombreDelCliente())
                    ->description(fn (Presupuesto $record): string => self::debajoDelNombre($record))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(
                        fn (Builder $donde): Builder => $donde
                            ->where('a_nombre_de', 'ilike', "%{$search}%")
                            ->orWhereHas(
                                'persona',
                                fn (Builder $persona): Builder => $persona->where('nombre_busqueda', 'ilike', "%{$search}%")
                            )
                    )),

                TextColumn::make('titulo')
                    ->label('Concepto')
                    ->wrap()
                    ->searchable(),

                TextColumn::make('convenio.nombre')
                    ->label('Pagador')
                    ->badge()
                    ->color('gray'),

                TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (Presupuesto $record): string => $record->etiquetaDelEstado())
                    ->color(fn (Presupuesto $record): string => $record->colorDelEstado()),

                TextColumn::make('total')
                    ->label('Presupuestado')
                    ->alignEnd()
                    ->money('HNL')
                    ->weight('bold')
                    ->sortable(),

                /*
                 * ⚠️ OCULTA POR DEFECTO Y NO ES CAPRICHO: el consumo se
                 * lee de las cuentas del encuentro, así que esta columna
                 * cuesta UNA CONSULTA POR FILA. En la bandeja no hace
                 * falta —el medidor que importa está en la pantalla de
                 * cuentas, que es donde la cajera lo mira— pero quien
                 * quiera revisar de un vistazo la enciende.
                 */
                TextColumn::make('consumido')
                    ->label('Consumido')
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->state(fn (Presupuesto $record): string => $record->encuentro_id === null
                        ? '—'
                        : 'L '.number_format((float) $record->consumido()->redondeado(2), 2))
                    ->badge()
                    ->color(fn (Presupuesto $record): string => $record->encuentro_id === null
                        ? 'gray'
                        : $record->semaforo()),

                TextColumn::make('vence_el')
                    ->label('Vence')
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->color(fn (Presupuesto $record): string => $record->estado->esEditable()
                        && $record->estaVencido(now())
                            ? 'danger'
                            : 'gray')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options(fn (): array => collect(EstadoPresupuesto::cases())
                        ->mapWithKeys(fn (EstadoPresupuesto $e): array => [$e->value => $e->etiqueta()])
                        ->all()),
            ])
            ->recordActions([
                ImprimirPresupuestoAction::make()
                    ->button()
                    ->outlined()
                    ->size(Size::Small),
                EditAction::make()->label('Abrir'),
            ])
            ->emptyStateHeading('Todavía no hay presupuestos')
            ->emptyStateDescription('Una cotización de exámenes o el presupuesto de una cirugía: lo que se le dice a la persona que va a costar. Muchas solo cuentan con ese número.');
    }

    /**
     * Debajo del nombre: el expediente del paciente, o que no está
     * registrado y su teléfono si lo dejó.
     */
    private static function debajoDelNombre(Presupuesto $presupuesto): string
    {
        if ($presupuesto->esDeUnPaciente() && $presupuesto->expediente !== null) {
            return $presupuesto->expediente->numero;
        }

        return 'Sin registrar'.(filled($presupuesto->telefono) ? ' · Tel. '.$presupuesto->telefono : '');
    }
}
