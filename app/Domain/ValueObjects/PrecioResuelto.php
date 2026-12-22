<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Domain\Enums\OrigenDelPrecio;
use App\Models\ConvenioCondicion;
use App\Models\Tarifario;

/**
 * Cuánto cuesta, y por qué ese número y no otro.
 *
 * ─────────────────────────────────────────────────────────────────────
 * DEVUELVE LAS FILAS, NO SOLO EL MONTO
 * ─────────────────────────────────────────────────────────────────────
 *
 * Un resolutor que devolviera `L 24.93` a secas dejaría sin respuesta la
 * única pregunta que importa cuando alguien reclama: **de dónde salió**.
 * Acá viajan las filas que lo produjeron —la del tarifario, y la
 * condición del convenio si el precio se derivó— así que la factura puede
 * guardar sus `id` y el reclamo de dentro de dos años se contesta leyendo
 * dos registros en vez de reconstruyendo la historia a mano.
 *
 * Esto importa especialmente en el precio derivado: `L 24.93` no está
 * escrito en ninguna fila. Sin la condición al lado, dentro de dos años
 * nadie podría rehacer la multiplicación con el factor que regía ese día.
 */
final readonly class PrecioResuelto
{
    /**
     * @param Monto $precio por unidad del kardex
     * @param Monto|null $porEnvase el envase entero, exacto, cuando la fila es de un envase
     *                              (`tarifarios.precio_envase`); es el que se cobra al
     *                              venderlo sin abrir
     */
    public function __construct(
        public Monto $precio,
        public OrigenDelPrecio $origen,
        public ?Tarifario $fila,
        public ?ConvenioCondicion $condicion = null,
        public ?string $referenciaAcordada = null,
        public ?Monto $porEnvase = null,
    ) {}

    /**
     * El precio tal cual está escrito en una fila de tarifario.
     */
    public static function desde(Tarifario $fila): self
    {
        return new self(
            precio: $fila->monto(),
            origen: $fila->esPrecioDeLista()
                ? OrigenDelPrecio::PrecioDeLista
                : OrigenDelPrecio::PrecioNegociado,
            fila: $fila,
            porEnvase: $fila->montoDelEnvase(),
        );
    }

    /**
     * La lista multiplicada por el porcentaje pactado con el pagador.
     */
    public static function conFactor(Tarifario $lista, ConvenioCondicion $condicion): self
    {
        $envase = $lista->montoDelEnvase();

        return new self(
            precio: $condicion->aplicarA($lista->monto()),
            origen: OrigenDelPrecio::PorcentajePactado,
            fila: $lista,
            condicion: $condicion,
            /*
             * El mismo porcentaje sobre el envase entero, no sobre el
             * unitario multiplicado: es lo que se le cobra al pagador por
             * la caja, y tiene que salir del precio de la caja.
             */
            porEnvase: $envase instanceof Monto ? $condicion->aplicarA($envase) : null,
        );
    }

    /**
     * Un precio ACORDADO, que no sale de ninguna fila de tarifario
     * (ADR-0009).
     *
     * Es el paquete quirúrgico: la familia acordó L 40,000 por la
     * apendicectomía completa. Ese monto no está en el tarifario y no
     * puede estarlo, porque cada caso cotiza distinto — pero la factura
     * igual tiene que poder explicar de dónde salió, y para eso está
     * `OrigenDelPrecio::Presupuestado`.
     *
     * ⚠️ Es el ÚNICO camino sin fila. Todo lo demás sigue saliendo del
     * tarifario con vigencia (ADR-0003), y esa regla no se afloja.
     */
    public static function acordado(Monto $precio, string $referencia): self
    {
        return new self(
            precio: $precio,
            origen: OrigenDelPrecio::Presupuestado,
            fila: null,
            referenciaAcordada: $referencia,
        );
    }

    /**
     * El mismo precio con el número que se escribió al corregir una
     * factura (ADR-0010). Si el número es el que ya era, sigue diciendo
     * de dónde salió; si cambió, dice que se corrigió.
     *
     * Sin `porEnvase`: el precio corregido ya es el que se cobra.
     */
    public function corregidoA(Monto $precio): self
    {
        $esElMismo = $precio->cantidad()->redondeado(4) === $this->precio->cantidad()->redondeado(4);

        return new self(
            precio: $precio,
            origen: $esElMismo ? $this->origen : OrigenDelPrecio::Corregido,
            fila: $this->fila,
            condicion: $this->condicion,
            referenciaAcordada: $this->referenciaAcordada,
        );
    }

    public function esNegociado(): bool
    {
        return $this->origen === OrigenDelPrecio::PrecioNegociado;
    }

    /**
     * La frase que se le muestra a quien pregunta. Sale del dato, no de
     * una plantilla que alguien tenga que mantener sincronizada.
     */
    public function explicacion(): string
    {
        if (! $this->fila instanceof Tarifario) {
            return 'Acordado en el presupuesto '.($this->referenciaAcordada ?? 'del paciente');
        }

        $desde = $this->fila->vigencia_desde->format('d/m/Y');

        $alcance = $this->fila->valeParaTodaSede()
            ? 'en todas las sedes'
            : 'solo en esta sede';

        if ($this->condicion instanceof ConvenioCondicion) {
            return sprintf(
                'Precio de lista %s vigente desde el %s %s, por lo pactado con el pagador: %s. '
                .'Resultado: %s. %s',
                $this->fila->monto()->formateado(),
                $desde,
                $alcance,
                $this->condicion->resumen(),
                $this->precio->formateado(),
                $this->condicion->motivo,
            );
        }

        $quien = $this->esNegociado()
            ? 'precio firmado con el pagador'
            : 'precio de lista';

        return ucfirst($quien).", vigente desde el {$desde} {$alcance}: {$this->fila->motivo}";
    }
}
