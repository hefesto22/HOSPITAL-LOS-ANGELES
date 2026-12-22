<?php

declare(strict_types=1);

namespace App\Filament\Resources\Facturas\Pages;

use App\Domain\Enums\EstadoFactura;
use App\Filament\Resources\FacturaBorradores\FacturaBorradorResource;
use App\Filament\Resources\Facturas\FacturaResource;
use App\Models\Factura;
use App\Models\FacturaBorrador;
use Carbon\CarbonInterface;
use Closure;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class ListFacturas extends ListRecords
{
    protected static string $resource = FacturaResource::class;

    public function getSubheading(): ?string
    {
        /*
         * Sin subtítulo. Decía cómo se emite una factura en la pantalla
         * donde NO se emite ninguna: quien llega acá viene a buscar una
         * que ya existe, y ese párrafo solo empujaba la tabla hacia
         * abajo. Lo que hay que saber para emitir está en la cuenta, que
         * es donde se emite.
         */
        return null;
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            /* ⏳ Temporal: desaparece cuando vence el plazo (ADR-0010). */
            Action::make('borradores')
                ->label('Borradores')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->color('gray')
                ->url(FacturaBorradorResource::getUrl('index'))
                ->visible(fn (): bool => Gate::allows('viewAny', FacturaBorrador::class)),
        ];
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * LAS TRES SITUACIONES DE UNA FACTURA, ARRIBA Y A LA VISTA
     * ─────────────────────────────────────────────────────────────────
     *
     * No son tres filtros: son tres montones distintos, y quien entra
     * acá ya sabe cuál quiere ver antes de abrir la pantalla.
     *
     *   · VIGENTES — emitidas y todavía dentro del plazo. Es el único
     *     montón sobre el que se puede actuar, y por eso es el que se
     *     abre por defecto.
     *
     *   · DECLARADAS — el mes ya viajó al SAR. Quedaron firmes: se
     *     consultan y se reimprimen, no se tocan.
     *
     *   · ANULADAS — alguien las anuló y quedó el motivo escrito. El
     *     número sigue consumido; el SAR audita la secuencia.
     *
     * ⚠️ «Declarada» y «anulada» suenan parecido y no son lo mismo. Una
     * de agosto puede estar anulada y sin declarar; una de mayo está
     * declarada aunque nadie la haya tocado nunca. Por eso son pestañas
     * separadas y no un solo selector de estado.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'vigentes' => Tab::make('Vigentes')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->badge(fn (): int => $this->contar(fn (Builder $query): Builder => self::vigentes($query)))
                ->modifyQueryUsing(fn (Builder $query): Builder => self::vigentes($query)),

            /*
             * Lo de hoy, con su número: es lo que se revisa al cerrar el
             * turno. Antes era un interruptor en un recuadro de filtros
             * con su botón «Aplicar» (12-oct-2026).
             */
            'hoy' => Tab::make('Hoy')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->badge(fn (): int => $this->contar(fn (Builder $query): Builder => self::deHoy($query)))
                ->modifyQueryUsing(fn (Builder $query): Builder => self::deHoy($query)),

            'declaradas' => Tab::make('Declaradas')
                ->icon(Heroicon::OutlinedLockClosed)
                ->modifyQueryUsing(fn (Builder $query): Builder => self::declaradas($query)),

            'anuladas' => Tab::make('Anuladas')
                ->icon(Heroicon::OutlinedXCircle)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query
                    ->where('estado', EstadoFactura::Anulada->value)),

            'todas' => Tab::make('Todas'),
        ];
    }

    /**
     * Las emitidas hoy, vivas o anuladas: lo que se cuenta al cerrar.
     *
     * @param Builder<Factura> $query
     *
     * @return Builder<Factura>
     */
    private static function deHoy(Builder $query): Builder
    {
        return $query->whereDate('fecha_operacion', now()->toDateString());
    }

    /**
     * Emitidas y todavía anulables.
     *
     * @param Builder<Factura> $query
     *
     * @return Builder<Factura>
     */
    private static function vigentes(Builder $query): Builder
    {
        return $query
            ->where('estado', EstadoFactura::Emitida->value)
            ->whereDate('fecha_operacion', '>=', self::primerDiaSinDeclarar()->toDateString());
    }

    /**
     * Las que ya viajaron en una declaración, anuladas o no.
     *
     * ⚠️ El corte se calcula en PHP y se aplica como una comparación de
     * fecha. Hacerlo con aritmética de fechas en SQL sería la misma
     * regla escrita dos veces, y el día que el contador mueva el día 9
     * solo se acordaría una de las dos.
     *
     * @param Builder<Factura> $query
     *
     * @return Builder<Factura>
     */
    private static function declaradas(Builder $query): Builder
    {
        return $query->whereDate('fecha_operacion', '<', self::primerDiaSinDeclarar()->toDateString());
    }

    /**
     * Desde qué día las facturas todavía se pueden anular.
     *
     * Hasta el 9 de agosto se puede anular julio, así que ese día lo NO
     * declarado arranca el 1 de julio. Del 10 en adelante arranca el 1
     * de agosto.
     */
    private static function primerDiaSinDeclarar(): CarbonInterface
    {
        $dia = (int) config('sihla.facturacion.dia_limite_anulacion', 9);
        $hoy = now();

        return $hoy->day <= max(1, $dia)
            ? $hoy->copy()->startOfMonth()->subMonth()
            : $hoy->copy()->startOfMonth();
    }

    /**
     * Los números de las pestañas de vigentes y de hoy: son los que se
     * miran todos los días —lo que todavía se puede corregir y lo que
     * entró en el turno—. Contar las otras son consultas por pintada
     * para números que nadie necesita al segundo.
     *
     * @param Closure(Builder<Factura>): Builder<Factura> $criterio
     */
    private function contar(Closure $criterio): int
    {
        return $criterio(Factura::query())->count();
    }
}
