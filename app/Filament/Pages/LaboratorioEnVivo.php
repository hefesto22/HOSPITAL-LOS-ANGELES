<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Navegacion\GrupoDelMenu;
use App\Services\ExistenciasDelLaboratorio;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * ─────────────────────────────────────────────────────────────────────
 * LABORATORIO EN VIVO (21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «un módulo que sea laboratorio en tiempo real, que lo verán
 * la doctora Angela y el doctor Cardona». Lo que quieren ver: las
 * existencias en vivo de lo que maneja laboratorio. Se refresca sola cada
 * 30 segundos (`wire:poll` en la vista); con la pestaña escondida,
 * Livewire la pregunta mucho menos.
 *
 * Solo lectura. La arma `ExistenciasDelLaboratorio` con tres consultas,
 * cualquiera sea el tamaño del catálogo del laboratorio.
 *
 * El permiso es de pantalla (`View:LaboratorioEnVivo`): dirección se lo
 * lleva por el comodín de la matriz, y a cualquier otro se le da desde ahí.
 */
class LaboratorioEnVivo extends Page
{
    public const PERMISO = 'View:LaboratorioEnVivo';

    /** Cada cuántos segundos se vuelve a leer. */
    public const CADA_SEGUNDOS = 30;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static ?string $slug = 'laboratorio-en-vivo';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.laboratorio-en-vivo';

    public static function getNavigationLabel(): string
    {
        return 'Laboratorio en vivo';
    }

    public static function getNavigationGroup(): ?string
    {
        return GrupoDelMenu::Reportes->value;
    }

    public function getTitle(): string
    {
        return 'Laboratorio en vivo';
    }

    public function getSubheading(): string
    {
        return 'Lo que queda de cada kit, tubo y lámina en el laboratorio, cuándo vence, desde cuándo está abierto '
            .'y para cuántos días alcanza al ritmo de los últimos '.ExistenciasDelLaboratorio::DIAS_DE_GASTO.' días.';
    }

    public static function canAccess(): bool
    {
        return Gate::allows(self::PERMISO);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /**
     * Vacío a propósito: `wire:poll` llama acá y Livewire vuelve a pintar,
     * que es cuando se leen los números nuevos.
     */
    public function refrescar(): void {}

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $filas = app(ExistenciasDelLaboratorio::class)->filas();

        return [
            'filasDelLaboratorio' => $filas,
            'cuantosPorEstado'    => ExistenciasDelLaboratorio::cuantosPorEstado($filas),
            'leidoA'              => now()->format('H:i:s'),
        ];
    }
}
