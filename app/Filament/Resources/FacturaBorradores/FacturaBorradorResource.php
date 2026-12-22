<?php

declare(strict_types=1);

namespace App\Filament\Resources\FacturaBorradores;

use App\Filament\Navegacion\GrupoDelMenu;
use App\Filament\Resources\FacturaBorradores\Actions\BorradorEnModal;
use App\Filament\Resources\FacturaBorradores\Pages\ListFacturaBorradores;
use App\Models\Factura;
use App\Models\FacturaBorrador;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Los borradores de factura (ADR-0010).
 *
 * No está en el menú: es temporal, y se llega desde Facturas o desde el
 * «⋯» de la cuenta. Vencido el plazo, la policy cierra también la URL.
 */
class FacturaBorradorResource extends Resource
{
    protected static ?string $model = FacturaBorrador::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static ?string $slug = 'borradores-de-factura';

    protected static bool $shouldRegisterNavigation = false;

    protected static bool $isGloballySearchable = false;

    public static function getNavigationGroup(): ?string
    {
        return GrupoDelMenu::CuentasYCaja->value;
    }

    public static function getModelLabel(): string
    {
        return 'borrador de factura';
    }

    public static function getPluralModelLabel(): string
    {
        return 'borradores de factura';
    }

    public static function getBreadcrumb(): string
    {
        return 'Borradores de factura';
    }

    /**
     * @return Builder<FacturaBorrador>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<FacturaBorrador> $consulta */
        $consulta = parent::getEloquentQuery();

        /* Sin los que se abrieron para mirar y nunca se guardaron. */
        return $consulta->whereNotNull('datos')->with(['cuenta.encuentro.persona', 'cuenta.convenio', 'factura']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('No hay borradores')
            ->emptyStateDescription('Se hacen desde una factura, o desde el menú «⋯» de una cuenta abierta.')
            ->columns([
                TextColumn::make('paciente')
                    ->label('Paciente')
                    ->state(fn (FacturaBorrador $record): string => self::paciente($record))
                    ->weight('medium')
                    ->description(fn (FacturaBorrador $record): string => $record->cuenta->numero),

                TextColumn::make('corrige')
                    ->label('Corrige la factura')
                    ->state(fn (FacturaBorrador $record): ?string => $record->factura instanceof Factura ? $record->factura->numero : null)
                    ->placeholder('Ninguna: es una cuenta sin facturar'),

                TextColumn::make('total')
                    ->label('Total')
                    ->formatStateUsing(fn (mixed $state): string => 'L '.number_format(is_numeric($state) ? (float) $state : 0.0, 2))
                    ->placeholder('Sin terminar')
                    ->alignEnd(),
            ])
            ->recordAction('abrir')
            ->recordActions([
                BorradorEnModal::vestir(
                    Action::make('abrir')->label('Abrir')->icon(Heroicon::OutlinedPencilSquare),
                    static fn (FacturaBorrador $record): FacturaBorrador => $record,
                )->visible(fn (FacturaBorrador $record): bool => Gate::allows('update', $record)),
            ]);
    }

    public static function paciente(FacturaBorrador $borrador): string
    {
        $persona = $borrador->cuenta->encuentro->persona ?? null;
        $nombre = $persona === null ? '' : trim($persona->nombreCompleto());

        return $nombre === '' ? 'Paciente sin nombre' : $nombre;
    }

    /** No hay alta suelta: un borrador siempre sale de una factura o de una cuenta. */
    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListFacturaBorradores::route('/'),
        ];
    }
}
