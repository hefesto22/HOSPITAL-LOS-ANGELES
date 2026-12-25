<?php

declare(strict_types=1);

namespace App\Domain\ValueObjects;

use App\Domain\Enums\BaseDelDescuentoLegal;

/**
 * El descuento de ley de un presupuesto, renglón por renglón
 * (Mauricio, 21-dic-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 CADA RENGLÓN CON SU PORCENTAJE DEL ART. 30
 * ─────────────────────────────────────────────────────────────────────
 *
 * El paquete entraba a la cuenta como UN renglón con el porcentaje de
 * intervención quirúrgica para todo (30 % tercera edad, 40 % cuarta).
 * Pero adentro van cosas que la ley rebaja menos: el material y la
 * hospitalización van al 25 % en la tercera edad, y lo hospitalario al
 * 30 % en la cuarta. El hospital regalaba la diferencia sin que nadie lo
 * decidiera, y la cotización —que adelanta el descuento— no podía decir
 * el mismo número que la cuenta.
 *
 * Ahora la ley se calcula renglón por renglón, con la categoría de cada
 * uno, y el paquete lleva la suma. La cotización, la cuenta y la factura
 * desglosada leen la misma lista.
 *
 * Cada monto se redondea al centavo EN SU RENGLÓN y después se suma: es
 * lo que la cotización imprime línea por línea, y la cuenta tiene que dar
 * esa misma suma, no un redondeo del total que difiera en un centavo.
 */
final readonly class LeyPorRenglon
{
    /**
     * @param array<int, array{base: Decimal, descuento: DescuentoAplicable}> $renglones por id de la línea del presupuesto
     */
    public function __construct(public array $renglones) {}

    /**
     * Lo que la ley le daba a cada renglón, sumado, sin mirar quién paga.
     */
    public function leTocaba(): Decimal
    {
        $suma = Decimal::cero();

        foreach ($this->renglones as $renglon) {
            $suma = $suma->sumar(self::montoDe($renglon['base'], self::fraccionDe($renglon['descuento'])));
        }

        return Decimal::de($suma->redondeado(2));
    }

    /**
     * Lo que llega de verdad, con la base que declaró el pagador y la
     * cobertura del renglón que se cobra.
     */
    public function llega(BaseDelDescuentoLegal $base, CoberturaAplicada $cobertura): Decimal
    {
        $suma = Decimal::cero();

        foreach (array_keys($this->renglones) as $id) {
            $suma = $suma->sumar($this->delRenglon($id, $base, $cobertura));
        }

        return Decimal::de($suma->redondeado(2));
    }

    /**
     * La fracción que llega a un renglón: la de su categoría, recortada
     * por el pagador si declaró «sobre lo que paga el paciente».
     */
    public function fraccionDelRenglon(int $id, BaseDelDescuentoLegal $base, CoberturaAplicada $cobertura): Decimal
    {
        $renglon = $this->renglones[$id] ?? null;

        if ($renglon === null) {
            return Decimal::cero();
        }

        /* Lo que el seguro no cubre lo paga el paciente, y ahí la ley va entera. */
        if (in_array($id, $cobertura->sinCubrir, true)) {
            $cobertura = CoberturaAplicada::ninguna('El seguro no cubre este renglón.');
        }

        return $base->fraccionQueLlega(self::fraccionDe($renglon['descuento']), $cobertura);
    }

    public function delRenglon(int $id, BaseDelDescuentoLegal $base, CoberturaAplicada $cobertura): Decimal
    {
        $renglon = $this->renglones[$id] ?? null;

        if ($renglon === null) {
            return Decimal::cero();
        }

        return self::montoDe($renglon['base'], $this->fraccionDelRenglon($id, $base, $cobertura));
    }

    /**
     * La fracción de la ley de un renglón, sin el pagador: es el peso con
     * que la factura desglosada reparte el descuento del paquete.
     */
    public function fraccionDeLaLey(int $id): Decimal
    {
        $renglon = $this->renglones[$id] ?? null;

        return $renglon === null ? Decimal::cero() : self::fraccionDe($renglon['descuento']);
    }

    private static function montoDe(Decimal $base, Decimal $fraccion): Decimal
    {
        if ($fraccion->esCero() || ! $base->mayorQue('0')) {
            return Decimal::cero();
        }

        return Decimal::de($base->por($fraccion)->redondeado(2));
    }

    private static function fraccionDe(DescuentoAplicable $descuento): Decimal
    {
        return $descuento->aplica() ? $descuento->fraccion : Decimal::cero();
    }
}
