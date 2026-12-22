<?php

declare(strict_types=1);

namespace App\Filament\Resources\FacturaBorradores\Actions;

use App\Domain\Exceptions\SihlaException;
use App\Filament\Resources\FacturaBorradores\FacturaBorradorResource;
use App\Models\Factura;
use App\Models\FacturaBorrador;
use App\Support\PlazoDeBorradores;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;

/**
 * Abre un borrador en un modal con la forma del de la cuenta (Mauricio,
 * 21-dic-2026: «que se muestre como el modal de cuentas abiertas»).
 *
 * Lo usan tres pantallas —Facturas, Borradores y «⋯» de la cuenta—; cada
 * una dice de dónde sale su borrador y lo demás es lo mismo. Lo de
 * adentro es `App\Livewire\ModalDeBorrador`, que lleva su propio estado:
 * sumar uno no vuelve a mandar la página de atrás.
 */
final class BorradorEnModal
{
    /**
     * @param Closure $abrir devuelve el `FacturaBorrador`, y lo crea si no existe
     */
    public static function vestir(Action $accion, Closure $abrir): Action
    {
        return $accion
            ->modalHeading(static fn (array $arguments): string => self::titulo(self::el($arguments)))
            ->modalDescription(static fn (array $arguments): string => self::bajada(self::el($arguments)))
            ->modalContent(static function (array $arguments): ?View {
                $borrador = self::el($arguments);

                return $borrador instanceof FacturaBorrador
                    ? view('filament.facturas.borrador-en-modal', ['borrador' => $borrador->id])
                    : null;
            })
            ->modalWidth('5xl')
            /*
             * Los botones son los del borrador. Y se cierra solo con el
             * suyo: un Escape o un clic afuera perdería lo cambiado sin
             * preguntar.
             */
            ->modalSubmitAction(false)
            ->modalCancelAction(false)
            ->modalCloseButton(false)
            ->closeModalByClickingAway(false)
            ->closeModalByEscaping(false)
            /*
             * Se abre UNA vez, al montar, y de ahí en más el modal lo
             * busca por su número: si cada repintada lo abriera, uno
             * recién descartado volvería a nacer.
             */
            ->mountUsing(static function (Action $action, HasActions $livewire) use ($abrir): void {
                $borrador = null;

                try {
                    $borrador = $action->evaluate($abrir);
                } catch (SihlaException $e) {
                    Notification::make()->danger()->title('No se pudo abrir el borrador')->body($e->getMessage())->persistent()->send();
                }

                if (! $borrador instanceof FacturaBorrador) {
                    $action->cancel();
                }

                $livewire->mergeMountedActionArguments(['borrador' => $borrador->id]);
            });
    }

    /**
     * @param array<string, mixed> $argumentos
     */
    private static function el(array $argumentos): ?FacturaBorrador
    {
        $id = $argumentos['borrador'] ?? null;

        return is_numeric($id)
            ? FacturaBorrador::query()->with(['cuenta.encuentro.persona', 'factura'])->find((int) $id)
            : null;
    }

    private static function titulo(?FacturaBorrador $borrador): string
    {
        return $borrador instanceof FacturaBorrador
            ? FacturaBorradorResource::paciente($borrador).' · '.$borrador->cuenta->numero
            : 'Borrador de factura';
    }

    private static function bajada(?FacturaBorrador $borrador): string
    {
        $factura = $borrador?->factura_id === null ? null : $borrador->factura;

        return ($factura instanceof Factura
            ? 'Corrige la factura '.$factura->numero.' del '.$factura->emitida_en->format('d/m/Y').', de L '.number_format((float) $factura->total, 2)
                .', que sigue igual hasta que emitas esta.'
            : 'Todavía sin número ni CAI: la cuenta no cambia hasta que la emitas.')
            .' Disponible hasta el '.PlazoDeBorradores::hasta()->format('d/m/Y').'.';
    }
}
