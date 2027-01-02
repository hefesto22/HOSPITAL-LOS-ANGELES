<?php

declare(strict_types=1);

namespace App\Filament\Resources\TurnosDeCaja;

use App\Filament\Navegacion\GrupoDelMenu;
use App\Filament\Pages\Caja;
use App\Filament\Resources\TurnosDeCaja\Pages\ListTurnosDeCaja;
use App\Filament\Resources\TurnosDeCaja\Tables\TurnosDeCajaTable;
use App\Models\TurnoDeCaja;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Los turnos cerrados y sus arqueos.
 *
 * Es la pantalla de dirección: acá se ve quién cerró, con cuánto, y —lo
 * único que de verdad importa— **cuánto sobró o faltó**, y se dice si el
 * corte está bien o mal (2-ene-2027). La cajera entra a ver los turnos y
 * a corregir el suyo cuando se lo marcan mal.
 *
 * Abrir y cerrar se hace en la pantalla de Caja, que es donde está la
 * persona con los billetes en la mano.
 */
class TurnoDeCajaResource extends Resource
{
    protected static ?string $model = TurnoDeCaja::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?string $slug = 'turnos-de-caja';

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'numero';

    public static function getNavigationLabel(): string
    {
        return 'Turnos de caja';
    }

    public static function getBreadcrumb(): string
    {
        return 'Turnos de caja';
    }

    public static function getModelLabel(): string
    {
        return 'turno de caja';
    }

    public static function getPluralModelLabel(): string
    {
        return 'turnos de caja';
    }

    public static function getNavigationGroup(): ?string
    {
        return GrupoDelMenu::CuentasYCaja->value;
    }

    /**
     * Cuelga de «Caja» en el menú y se esconde con ella: aparece cuando se
     * está en Caja, en Abonos recibidos o en Turnos de caja, y fuera de ahí
     * el menú queda corto.
     *
     * Si un rol llegara a ver esto sin poder entrar a Caja, Filament botaría
     * el renglón entero (un hijo sin papá no se pinta); por eso, sin Caja,
     * queda suelto en el grupo.
     */
    public static function getNavigationParentItem(): ?string
    {
        return Caja::canAccess() ? Caja::getNavigationLabel() : null;
    }

    /**
     * @return Builder<TurnoDeCaja>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<TurnoDeCaja> $consulta */
        $consulta = parent::getEloquentQuery();

        return $consulta->with(['usuario:id,name', 'cerradoPor:id,name', 'corregidoPor:id,name']);
    }

    public static function table(Table $table): Table
    {
        return TurnosDeCajaTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(mixed $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getPages(): array
    {
        return [
            'index' => ListTurnosDeCaja::route('/'),
        ];
    }
}
