<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoAbono;
use App\Domain\Enums\FormaDePago;
use App\Domain\ValueObjects\MedioDePago;
use App\Models\AbonoMedio;
use Illuminate\Database\Eloquent\Builder;

/**
 * ¿Esa transferencia ya se usó? (1-ene-2027)
 *
 * 🔴 Avisa y no traba: con una sola transferencia se pueden pagar dos
 * cuentas —la de la mamá y la del niño—. Lo que no puede pasar es que el
 * mismo comprobante pague dos veces sin que nadie se dé cuenta.
 *
 * Los recibos anulados no cuentan: al corregir un recibo, su referencia
 * pasa al nuevo.
 */
final class BuscadorDeReferencia
{
    public function yaUsada(?string $banco, ?string $referencia, ?int $sinContarElAbono = null): ?AbonoMedio
    {
        $limpia = MedioDePago::referenciaLimpia($referencia);

        if ($limpia === null || $banco === null || trim($banco) === '') {
            return null;
        }

        return AbonoMedio::query()
            ->with(['abono.cuenta.encuentro.persona' => fn ($relacion) => $relacion->withTrashed()])
            ->where('forma', FormaDePago::Transferencia->value)
            ->where('referencia', $limpia)
            ->where('banco', trim($banco))
            ->whereHas('abono', fn (Builder $abono): Builder => $abono
                ->where('estado', EstadoAbono::Aplicado->value)
                ->when($sinContarElAbono !== null, fn (Builder $otros): Builder => $otros->whereKeyNot($sinContarElAbono)))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * El aviso, listo para mostrar; nulo si no se ha usado.
     */
    public function aviso(?string $banco, ?string $referencia, ?int $sinContarElAbono = null): ?string
    {
        $medio = $this->yaUsada($banco, $referencia, $sinContarElAbono);

        if (! $medio instanceof AbonoMedio) {
            return null;
        }

        $recibo = $medio->abono;

        return 'Esa referencia ya se usó en el recibo '.$recibo->numero
            .', de '.$recibo->cuenta->encuentro->persona->nombreCompleto()
            .', por L '.number_format((float) $medio->monto, 2)
            .' el '.$recibo->recibido_en->format('d/m/Y')
            .'. Si pagó las dos cuentas con la misma, seguí.';
    }
}
