<?php

declare(strict_types=1);

namespace App\Filament\Resources\MargenesObjetivo\Pages;

use App\Domain\Enums\TipoItem;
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
        return 'Cómo sale el precio de farmacia. Con el descuento de ley dentro del precio en 0 %, lo escrito '
            .'en cada producto es el precio de todos y la tercera y la cuarta edad reciben su descuento de verdad.';
    }

    /**
     * ¿Algún tipo que se compra no tiene todavía su fila? Con las dos
     * puestas, «Fijar un margen nuevo» sobra: cada fila se cambia en su
     * lugar con «Cambiar» (Mauricio, 2-dic-2026).
     */
    private static function faltaAlguno(): bool
    {
        $tipos = array_map(
            static fn (TipoItem $tipo): string => $tipo->value,
            array_values(array_filter(TipoItem::cases(), static fn (TipoItem $tipo): bool => $tipo->precioDerivadoDelCosto())),
        );

        $conFila = MargenObjetivo::query()
            ->whereNull('vigencia_hasta')
            ->whereIn('tipo_item', $tipos)
            ->distinct()
            ->count('tipo_item');

        return $conFila < count($tipos);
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
                ->visible(fn (): bool => Gate::allows('create', MargenObjetivo::class) && self::faltaAlguno()),
        ];
    }
}
