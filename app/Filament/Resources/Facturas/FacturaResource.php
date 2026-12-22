<?php

declare(strict_types=1);

namespace App\Filament\Resources\Facturas;

use App\Filament\Navegacion\GrupoDelMenu;
use App\Filament\Resources\Facturas\Pages\EditFactura;
use App\Filament\Resources\Facturas\Pages\ListFacturas;
use App\Filament\Resources\Facturas\Schemas\FacturaForm;
use App\Filament\Resources\Facturas\Tables\FacturasTable;
use App\Models\Factura;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Las facturas emitidas.
 *
 * Una factura no se crea desde acá: se emite desde la cuenta del paciente,
 * que es donde están los cargos. Sí se consulta, se anula y, mientras no
 * se haya entregado ni declarado, se corrige con historial (ADR-0010).
 */
class FacturaResource extends Resource
{
    protected static ?string $model = Factura::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?string $slug = 'facturas';

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'numero';

    public static function getNavigationLabel(): string
    {
        return 'Facturas';
    }

    public static function getModelLabel(): string
    {
        return 'factura';
    }

    public static function getPluralModelLabel(): string
    {
        return 'facturas';
    }

    public static function getNavigationGroup(): ?string
    {
        return GrupoDelMenu::CuentasYCaja->value;
    }

    /**
     * @return Builder<Factura>
     */
    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Factura> $consulta */
        $consulta = parent::getEloquentQuery();

        return $consulta
            ->with(['cuenta:id,numero', 'persona:id,primer_nombre,primer_apellido'])
            ->withCount('ediciones');
    }

    public static function form(Schema $schema): Schema
    {
        return FacturaForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FacturasTable::configure($table);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /**
     * Corregir es `editar` y no `update`: `Update:Factura` es el permiso
     * de anular, y caja lo tiene (ver `FacturaPolicy::editar()`).
     */
    public static function canEdit(mixed $record): bool
    {
        return $record instanceof Factura && Gate::allows('editar', $record);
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
            'index' => ListFacturas::route('/'),
            'edit'  => EditFactura::route('/{record}/editar'),
        ];
    }
}
