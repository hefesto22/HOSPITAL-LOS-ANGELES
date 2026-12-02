<?php

declare(strict_types=1);

namespace App\Filament\Resources\MargenesObjetivo\Pages;

use App\Filament\Resources\MargenesObjetivo\Actions\FijarMargenAction;
use App\Filament\Resources\MargenesObjetivo\MargenObjetivoResource;
use App\Models\MargenObjetivo;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Gate;

class ListMargenesObjetivo extends ListRecords
{
    protected static string $resource = MargenObjetivoResource::class;

    public function getSubheading(): string
    {
        return 'El precio de farmacia es el que se escribe en cada producto, dividido por (1 − el descuento '
            .'de ley dentro del precio) y redondeado hacia arriba. Con 0 %, lo escrito es el precio de todos y '
            .'la tercera y la cuarta edad reciben su descuento de verdad; cambiarlo recalcula solos los precios. '
            .'Los recargos dicen cuánto más se cobra por unidad el blíster y la tableta suelta que la caja. El '
            .'margen sobre el costo solo cuenta cuando una compra trae costo y el producto aún no tiene precio.';
    }

    /**
     * @return array<int, mixed>
     */
    protected function getHeaderActions(): array
    {
        return [
            /*
             * Auditoría llega a esta pantalla —lee el margen porque es la
             * mitad de la explicación de cada precio— pero no lo fija. Se
             * pide `create` y no `update` a propósito: fijar un margen
             * nuevo es insertar una fila, no editar la vigente. La policy
             * niega `update` para todo el mundo justamente por eso.
             */
            FijarMargenAction::make()
                ->visible(fn (): bool => Gate::allows('create', MargenObjetivo::class)),
        ];
    }
}
