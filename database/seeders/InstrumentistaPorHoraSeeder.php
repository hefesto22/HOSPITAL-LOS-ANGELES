<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\PoliticaCargo;
use App\Domain\Enums\QuienCobraElHonorario;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoItem;
use App\Models\CategoriaItem;
use App\Models\Item;
use App\Models\Unidad;
use App\Services\AsignadorDeCodigoDeItem;
use Database\Seeders\Support\ListaPendiente;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * El técnico instrumentista también se cobra por hora (Mauricio,
 * 4-dic-2026: «en técnico instrumentista agrega uno por hora», «con
 * precio modificable en el de una hora y en el de dos»).
 *
 * Y al cargarlo SE ELIGE A LA PERSONA, como a un médico: «son honorarios
 * para personas». Los instrumentistas están registrados con su nombre y
 * la especialidad INSTRUMENTISTA (16-nov-2026), así que cuentan en
 * «Honorarios por médico». El de 2 horas (HOS-027) había quedado como
 * honorario del personal; vuelve a ser de una persona.
 *
 * Se cobra por HORA —tres horas son cantidad 3— y los dos dejan subir el
 * precio al cobrarlo. Arranca con el precio de lista pendiente: se
 * escribe al cargarlo o se le pone en Bases de precios.
 *
 * Se puede correr más de una vez: deja los dos igual.
 */
final class InstrumentistaPorHoraSeeder extends Seeder
{
    private const POR_HORA = 'HONORARIOS TECNICO INSTRUMENTISTA POR HORA';

    private const DOS_HORAS = 'HOS-027';

    public function run(): void
    {
        $categoria = CategoriaItem::query()->where('codigo', 'HOS')->first();
        $hora = Unidad::query()->where('codigo', 'HORA')->first();

        if (! $categoria instanceof CategoriaItem || ! $hora instanceof Unidad) {
            $this->command?->error('Faltan la categoría HOS o la unidad HORA: no se cargó nada.');

            return;
        }

        DB::transaction(function () use ($categoria, $hora): void {
            $hoy = now()->toDateString();

            $porHora = Item::query()->withTrashed()->where('nombre', self::POR_HORA)->first();

            if (! $porHora instanceof Item) {
                $porHora = Item::query()->create([
                    'codigo'                    => app(AsignadorDeCodigoDeItem::class)->siguiente($categoria),
                    'nombre'                    => self::POR_HORA,
                    'tipo'                      => TipoItem::Honorario,
                    'cobra_el_honorario'        => QuienCobraElHonorario::Medico,
                    'se_almacena'               => false,
                    'precio_modificable'        => true,
                    'categoria_id'              => $categoria->id,
                    'regimen_isv'               => RegimenIsv::Exento,
                    'politica_cargo'            => PoliticaCargo::Cobrable,
                    'categoria_legal_descuento' => CategoriaLegalDeDescuento::IntervencionQuirurgica,
                    'unidad_dispensacion_id'    => $hora->id,
                    'requiere_lote'             => false,
                    'requiere_receta'           => false,
                    'es_controlado'             => false,
                    'vigencia_desde'            => $hoy,
                ]);

                ListaPendiente::poner($porHora, $hoy);

                $this->command?->info("✓ {$porHora->codigo} {$porHora->nombre}: creado; se elige a la persona y el precio se puede subir.");
            } else {
                $porHora->forceFill([
                    'cobra_el_honorario' => QuienCobraElHonorario::Medico,
                    'precio_modificable' => true,
                ])->save();

                $this->command?->info("✓ {$porHora->codigo} {$porHora->nombre}: se elige a la persona y el precio se puede subir.");
            }

            $dosHoras = Item::query()->withTrashed()->where('codigo', self::DOS_HORAS)->first();

            if ($dosHoras instanceof Item) {
                $dosHoras->forceFill([
                    'cobra_el_honorario' => QuienCobraElHonorario::Medico,
                    'precio_modificable' => true,
                ])->save();

                $this->command?->info("✓ {$dosHoras->codigo} {$dosHoras->nombre}: se elige a la persona y el precio se puede subir.");
            } else {
                $this->command?->warn('  No está '.self::DOS_HORAS.' (instrumentista 2 horas): no se tocó.');
            }
        });
    }
}
