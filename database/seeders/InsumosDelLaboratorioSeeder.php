<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Enums\PoliticaCargo;
use App\Domain\Enums\TipoItem;
use App\Models\CategoriaItem;
use App\Models\Item;
use App\Models\Unidad;
use App\Services\AsignadorDeCodigoDeItem;
use App\Services\CambiadorDeStockInfinito;
use App\Services\SincronizadorDeFormasDeVenta;
use Illuminate\Database\Seeder;

/**
 * Lo que controla el laboratorio, además de los kits (21-dic-2026).
 *
 * Mauricio: «esos del 208 al 212 los controlará laboratorio, con stock
 * real, y agregá un producto llamado lámina porta objetos: caja trae 50
 * unidades y se usa por unidad; en laboratorio solo se descontarán de
 * manera manual desde existencias».
 *
 *   · Los tubos DES-0208 a DES-0212: los maneja SOLO laboratorio y pasan
 *     a stock real. Arrancan en cero: el laboratorista carga lo que hay
 *     con «Inventario inicial» en Existencias.
 *   · LAMINA PORTA OBJETOS y LAMINA CUBRE OBJETOS («lo mismo que la
 *     porta objetos», Mauricio): CAJA X 50, se gastan por unidad, solo
 *     laboratorio, stock real. No se cobran: son gasto del servicio.
 *
 * Se puede correr las veces que haga falta: lo que ya está así no se toca.
 */
final class InsumosDelLaboratorioSeeder extends Seeder
{
    private const TUBOS = ['DES-0208', 'DES-0209', 'DES-0210', 'DES-0211', 'DES-0212'];

    /** Las dos láminas, iguales: CAJA X 50, se gastan por unidad. */
    private const LAMINAS = ['LAMINA PORTA OBJETOS', 'LAMINA CUBRE OBJETOS'];

    private const POR_CAJA = '50';

    public function run(): void
    {
        $tubos = Item::query()->whereIn('codigo', self::TUBOS)->orderBy('codigo')->get();

        foreach ($tubos as $tubo) {
            $tubo->manejan_inventario = ['laboratorio'];
            $tubo->save();
        }

        $resultado = app(CambiadorDeStockInfinito::class)->cambiar($tubos->all(), false);

        $this->command?->info("✓ {$tubos->count()} tubos solo de laboratorio; {$resultado['cambiados']} pasaron a stock real.");

        $faltan = array_diff(self::TUBOS, $tubos->pluck('codigo')->all());

        if ($faltan !== []) {
            $this->command?->warn('  No están en el catálogo: '.implode(', ', $faltan).'.');
        }

        $modelo = $tubos->first();

        if (! $modelo instanceof Item) {
            $this->command?->warn('  Sin tubos no sé en qué categoría van las láminas: no se crearon.');

            return;
        }

        foreach (self::LAMINAS as $nombre) {
            $this->lamina($modelo, $nombre);
        }
    }

    /**
     * La lámina, con los datos del tubo de modelo: misma categoría
     * (DESCARTABLES), misma unidad, mismo ISV y mismo descuento de ley.
     */
    private function lamina(Item $modelo, string $nombre): void
    {
        if (Item::query()->withTrashed()->where('nombre', $nombre)->exists()) {
            $this->command?->info('✓ '.$nombre.' ya existía.');

            return;
        }

        $categoria = CategoriaItem::query()->find($modelo->categoria_id);
        $caja = Unidad::query()->where('codigo', 'CAJA')->first();

        if (! $categoria instanceof CategoriaItem || ! $caja instanceof Unidad) {
            $this->command?->warn("  Falta la categoría del tubo o la unidad CAJA: {$nombre} no se creó.");

            return;
        }

        $lamina = Item::query()->create([
            'codigo'                    => app(AsignadorDeCodigoDeItem::class)->siguiente($categoria),
            'nombre'                    => $nombre,
            'tipo'                      => TipoItem::Insumo,
            'se_almacena'               => true,
            'stock_infinito'            => false,
            'manejan_inventario'        => ['laboratorio'],
            'categoria_id'              => $categoria->id,
            'regimen_isv'               => $modelo->regimen_isv,
            'politica_cargo'            => PoliticaCargo::GastoDelServicio,
            'categoria_legal_descuento' => $modelo->categoria_legal_descuento,
            'unidad_dispensacion_id'    => $modelo->unidad_dispensacion_id,
            'requiere_lote'             => (bool) $modelo->requiere_lote,
            'requiere_receta'           => false,
            'es_controlado'             => false,
            'vigencia_desde'            => now()->toDateString(),
        ]);

        app(SincronizadorDeFormasDeVenta::class)->sincronizar(
            $lamina,
            [[
                'presentacion_id'           => null,
                'unidad_id'                 => $caja->id,
                'unidades_por_presentacion' => self::POR_CAJA,
                'principal'                 => false,
            ]],
            sueltaPrincipal: true,
        );

        $this->command?->info("✓ {$lamina->codigo} {$nombre}: CAJA X 50, por unidad, solo laboratorio, stock real.");
    }
}
