<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\Pages;

use App\Domain\Enums\EstadoPresupuesto;
use App\Filament\Resources\Presupuestos\PresupuestoResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListPresupuestos extends ListRecords
{
    protected static string $resource = PresupuestoResource::class;

    /**
     * @return array<int, mixed>
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nueva cotización'),
        ];
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * VIGENTES, ENVIADOS, EN LA CUENTA, ANULADOS (Mauricio, 3-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Los mismos tres estados que se cambian adentro de la cotización,
     * arriba y a la vista, más lo que ya se agregó a la cuenta. «Enviado»
     * no es un estado de la base: es la vigente que ya tiene marca de
     * entregada (`enviado_en`).
     *
     * Abre en «Vigentes», que es lo que se trabaja; «Todos» va al final
     * (Mauricio, 3-dic-2026).
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'vigentes' => Tab::make('Vigentes')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->where('estado', EstadoPresupuesto::Borrador->value)
                    ->whereNull('enviado_en')),

            'enviados' => Tab::make('Enviados')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->where('estado', EstadoPresupuesto::Borrador->value)
                    ->whereNotNull('enviado_en')),

            'en_la_cuenta' => Tab::make('En la cuenta')
                ->icon(Heroicon::OutlinedBanknotes)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('estado', EstadoPresupuesto::Agregado->value)),

            'anulados' => Tab::make('Anulados')
                ->icon(Heroicon::OutlinedXCircle)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('estado', EstadoPresupuesto::Anulado->value)),

            'todos' => Tab::make('Todos'),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'vigentes';
    }
}
