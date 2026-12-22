<?php

declare(strict_types=1);

namespace App\Filament\Resources\FacturaBorradores\Pages;

use App\Filament\Resources\FacturaBorradores\FacturaBorradorResource;
use App\Support\PlazoDeBorradores;
use Filament\Resources\Pages\ListRecords;

class ListFacturaBorradores extends ListRecords
{
    protected static string $resource = FacturaBorradorResource::class;

    public function getSubheading(): ?string
    {
        return 'Disponible hasta el '.PlazoDeBorradores::hasta()->format('d/m/Y').'. Un borrador no tiene número ni CAI.';
    }
}
