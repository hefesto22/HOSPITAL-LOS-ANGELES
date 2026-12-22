<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\BloqueoFiscal;
use App\Domain\Enums\EstadoFactura;
use App\Domain\Enums\TipoDocumentoDeVenta;
use App\Domain\Exceptions\FacturaException;
use App\Models\Factura;
use App\Support\UsuarioAutenticado;
use Illuminate\Support\Facades\DB;

/**
 * Hasta dónde llega «Editar factura», y dónde empieza otro procedimiento.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 ACÁ VIVE LO FISCAL; EN `EditorDeFactura`, LA EDICIÓN (ADR-0010)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Están separadas a propósito. Si mañana el contador dice que una factura
 * entregada sí se puede corregir, o que ninguna se puede, se cambia este
 * archivo y no el que rehace cargos y saldos.
 *
 * | Qué se quiere cambiar                    | Cómo                       |
 * |------------------------------------------|----------------------------|
 * | Cliente, renglones, precios, descuentos  | Editar factura             |
 * | Lo mismo, y el papel ya se entregó       | Nota de crédito o débito   |
 * | Lo mismo, y el mes ya se declaró         | Nota y rectificativa       |
 * | Número, CAI, fecha o paciente            | Anular y emitir otra       |
 * | El seguro que paga (el convenio)         | Anular y emitir otra       |
 * | Una cirugía presupuestada                | Anular, corregir y emitir  |
 *
 * ⚠️ El sistema todavía no emite notas de crédito: dice cuándo tocan.
 */
final class RestriccionFiscalDeFactura
{
    /**
     * Por qué esta factura no se edita, o nulo si se puede.
     */
    public function bloqueoDe(Factura $factura): ?BloqueoFiscal
    {
        return match (true) {
            config('sihla.facturacion.editar_emitidas') !== true => BloqueoFiscal::EdicionApagada,
            $factura->tipo !== TipoDocumentoDeVenta::Factura     => BloqueoFiscal::NoEsFactura,
            $factura->estado === EstadoFactura::Anulada          => BloqueoFiscal::Anulada,
            $factura->yaSeDeclaro()                              => BloqueoFiscal::PeriodoDeclarado,
            $factura->entregada_en !== null                      => BloqueoFiscal::Entregada,
            default                                              => null,
        };
    }

    /**
     * @throws FacturaException
     */
    public function exigirQueSePuedaEditar(Factura $factura): void
    {
        $bloqueo = $this->bloqueoDe($factura);

        if ($bloqueo instanceof BloqueoFiscal) {
            throw FacturaException::noSeCorrige($factura->numero, $bloqueo);
        }
    }

    /**
     * Anota que el papel salió del hospital. Desde ahí la factura no se
     * corrige más, y no se deshace: lo cuida también el trigger.
     *
     * @throws FacturaException
     */
    public function marcarEntregada(Factura $factura): Factura
    {
        return DB::transaction(function () use ($factura): Factura {
            /** @var Factura $bloqueada */
            $bloqueada = Factura::query()->whereKey($factura->id)->lockForUpdate()->firstOrFail();

            if ($bloqueada->estado === EstadoFactura::Anulada) {
                throw FacturaException::laFacturaYaEstaAnulada($bloqueada->numero);
            }

            if ($bloqueada->entregada_en !== null) {
                throw FacturaException::yaEstabaEntregada($bloqueada->numero);
            }

            $bloqueada->forceFill([
                'entregada_en'  => now(),
                'entregada_por' => UsuarioAutenticado::id(),
            ])->save();

            return $bloqueada;
        });
    }
}
