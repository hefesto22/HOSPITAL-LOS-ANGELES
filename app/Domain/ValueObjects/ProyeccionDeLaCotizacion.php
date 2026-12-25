<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Domain\Enums\RangoEdad;

/**
 * Lo que la cotización adelanta: cuánto rebaja la ley, cuánto queda, y
 * cuánto pone el seguro y cuánto el paciente (Mauricio, 21-dic-2026).
 *
 * Nada de esto se guarda en el presupuesto: los renglones siguen en
 * precio de lista —el paquete entra así a la cuenta y la ley se cobra
 * UNA vez, en el cargo—. Esto es la cuenta hecha de antemano, con la
 * misma regla (`LeyPorRenglon`), para que el papel diga lo que se va a
 * pagar.
 */
final readonly class ProyeccionDeLaCotizacion
{
    /** El seguro pone un porcentaje pactado. */
    public const string SEGURO_POR_PORCENTAJE = 'porcentaje';

    /** El seguro decide cuánto pone al autorizar (el Hospital Militar). */
    public const string SEGURO_AL_AUTORIZAR = 'al_autorizar';

    /** El paciente paga todo y reclama él a su seguro. */
    public const string SEGURO_REEMBOLSO = 'reembolso';

    /** El seguro no cubre esto: lo paga el paciente. */
    public const string SEGURO_NO_CUBRE = 'no_cubre';

    /**
     * @param array<int, array{fraccion: Decimal, monto: Decimal}> $porRenglon por id de la línea
     * @param self::SEGURO_*|null $seguro nulo de contado
     * @param list<int> $sinCubrir las líneas que el seguro no cubre
     * @param Decimal|null $noLoCubre lo que suman, ya con su ley: es del paciente
     */
    public function __construct(
        public RangoEdad $rango,
        public bool $edadDelPaciente,
        public bool $pagadorAplicaLaLey,
        public string $pagador,
        public array $porRenglon,
        public Decimal $total,
        public Decimal $descuentoDeLey,
        public Decimal $aPagar,
        public ?string $seguro,
        public Decimal $fraccionDelSeguro,
        public Decimal $cubreElSeguro,
        public Decimal $pagaElPaciente,
        public array $sinCubrir = [],
        public ?Decimal $noLoCubre = null,
    ) {}

    public function llevaDescuentoDeLey(): bool
    {
        return $this->descuentoDeLey->mayorQue('0');
    }

    /**
     * Le tocaba la ley pero el pagador no la acepta: el papel lo dice,
     * para que nadie lo descubra en caja.
     */
    public function elPagadorNoAceptaLaLey(): bool
    {
        return $this->rango->tieneDescuentoLegal() && ! $this->pagadorAplicaLaLey;
    }

    /**
     * @return array{fraccion: Decimal, monto: Decimal}|null
     */
    public function delRenglon(int $id): ?array
    {
        $renglon = $this->porRenglon[$id] ?? null;

        return $renglon !== null && $renglon['monto']->mayorQue('0') ? $renglon : null;
    }

    /**
     * ¿Hay que decir que el seguro no cubre este renglón? Si no cubre
     * ninguno no se repite en cada uno: lo dice la nota.
     */
    public function noLoCubreElSeguro(int $id): bool
    {
        return $this->seguro !== self::SEGURO_NO_CUBRE && in_array($id, $this->sinCubrir, true);
    }

    /**
     * De lo que se va a pagar, qué parte es de renglones que el seguro
     * cubre: 1 = todo. Es lo que el renglón de la cotización lleva a la
     * cuenta, para que cobre lo mismo que dice el papel (24-dic-2026).
     */
    public function parteQueCubreElSeguro(): Decimal
    {
        if (! $this->noLoCubre instanceof Decimal || ! $this->noLoCubre->mayorQue('0') || ! $this->aPagar->mayorQue('0')) {
            return Decimal::de('1');
        }

        return $this->noLoCubre->mayorQue($this->aPagar)
            ? Decimal::cero()
            : $this->aPagar->restar($this->noLoCubre)->entre($this->aPagar);
    }

    private function loQueQuedaAfuera(): string
    {
        return $this->seguro !== self::SEGURO_NO_CUBRE && $this->noLoCubre?->mayorQue('0') === true
            ? ' Lo que dice «No lo cubre el seguro» lo paga el paciente: L '.number_format((float) $this->noLoCubre->redondeado(2), 2).'.'
            : '';
    }

    /**
     * Cómo se nombra la edad en la cotización. «Edad normal» no le dice
     * nada a quien pregunta; «menos de 60» sí.
     */
    public static function etiquetaDe(RangoEdad $rango): string
    {
        return match ($rango) {
            RangoEdad::Normal  => 'Menos de 60',
            RangoEdad::Tercera => 'Tercera edad',
            RangoEdad::Cuarta  => 'Cuarta edad',
        };
    }

    public function etiquetaDeLaEdad(): string
    {
        return self::etiquetaDe($this->rango);
    }

    /**
     * Una frase sobre el seguro para el papel y la pantalla, o nula de
     * contado.
     */
    public function notaDelSeguro(): ?string
    {
        return match ($this->seguro) {
            self::SEGURO_POR_PORCENTAJE => $this->pagador.' cubre el '.$this->fraccionDelSeguro->comoPorcentaje()
                .'; el resto lo paga el paciente. Sujeto a las condiciones de la póliza.'.$this->loQueQuedaAfuera(),
            self::SEGURO_AL_AUTORIZAR => 'Lo que cubre '.$this->pagador.' lo define su autorización; '
                .'el resto lo paga el paciente.'.$this->loQueQuedaAfuera(),
            self::SEGURO_REEMBOLSO => 'El paciente paga el total y lo reclama a '.$this->pagador.' con la factura.',
            self::SEGURO_NO_CUBRE  => $this->pagador.' no cubre nada de lo cotizado: lo paga el paciente.',
            default                => null,
        };
    }
}
