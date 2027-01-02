<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Enums\FormaDePago;
use App\Domain\ValueObjects\Decimal;
use App\Models\TurnoDeCaja;

/**
 * El papel del cierre de caja (Mauricio, 3-dic-2026).
 *
 * «Al darle contar y cerrar, que se abra un modal para imprimir el
 * reporte: así lo manejan bien por turno y tienen su copia física.» Junta
 * en un arreglo lo que la hoja `turnos/imprimir` dibuja: quién abrió y
 * quién cerró, con cuánto abrió, cada forma de pago, el arqueo con su
 * resultado, lo facturado y lo que quedó a cargo de los seguros, y los
 * cobros uno por uno.
 *
 * Los cobros van en dos listas (Mauricio, 1-ene-2027: «que salga listado
 * todos los que pagaron con transferencia con su número de referencia y
 * cuánto»): las transferencias por banco, para buscarlas en el estado de
 * cuenta, y aparte el efectivo y la tarjeta. Un recibo que se pagó con
 * las dos cosas sale en las dos, cada una con su parte.
 *
 * Todo sale de lo que ya existe y nada se recalcula distinto: el esperado
 * es el que se congeló al cerrar (`efectivo_esperado`), la diferencia la
 * del arqueo, y las sumas por forma las de `porFormaDePago()`, las mismas
 * que vio quien cerró. Un turno todavía abierto sale como corte parcial,
 * sin contado ni resultado.
 *
 * El POS (8-dic-2026): el total de su cierre contra lo cobrado con
 * tarjeta, los dos congelados al cerrar. Los turnos cerrados antes de
 * esa fecha no lo tienen y el papel no lo muestra.
 */
final class ArqueoDelTurno
{
    /**
     * Un turno son decenas de recibos, no miles. El tope es para que una
     * gaveta olvidada abierta un mes no arme un papel de cien hojas.
     */
    private const RECIBOS_EN_EL_PAPEL = 500;

    /**
     * @return array{
     *     turno: TurnoDeCaja,
     *     cerrado: bool,
     *     abrio: string,
     *     abiertoEn: string,
     *     cerro: string|null,
     *     cerradoEn: string|null,
     *     fondo: string,
     *     formas: list<array{etiqueta: string, monto: string}>,
     *     cobrado: string,
     *     esperado: string,
     *     contado: string|null,
     *     resultado: string|null,
     *     cuadra: bool|null,
     *     notas: string|null,
     *     pos: string|null,
     *     tarjeta: string,
     *     cobrosConTarjeta: int,
     *     posResultado: string|null,
     *     posCuadra: bool|null,
     *     facturas: int,
     *     facturado: string,
     *     seguros: string,
     *     transferencias: list<array{banco: string, referencia: string|null, hora: string, paciente: string, recibo: string, monto: string}>,
     *     transferido: string,
     *     porBanco: array<string, string>,
     *     mostrador: list<array{forma: string, hora: string, paciente: string, recibo: string, monto: string}>,
     *     enMostrador: string,
     *     anulados: list<array{recibo: string, paciente: string, monto: string, motivo: string|null}>,
     *     recortado: bool,
     * }
     */
    public static function de(TurnoDeCaja $turno): array
    {
        $porForma = $turno->porFormaDePago();
        $cobrado = Decimal::cero();
        $formas = [];

        foreach (FormaDePago::cases() as $forma) {
            $monto = $porForma[$forma->value] ?? Decimal::cero();
            $cobrado = $cobrado->sumar($monto);

            $formas[] = [
                'etiqueta' => $forma->etiqueta(),
                'monto'    => $monto->redondeado(2),
            ];
        }

        $cerrado = ! $turno->estaAbierto() && $turno->cerrado_en !== null;
        $diferencia = $cerrado && $turno->diferencia !== null ? Decimal::de($turno->diferencia) : null;
        $delPos = $cerrado && $turno->tarjeta_diferencia !== null ? Decimal::de($turno->tarjeta_diferencia) : null;
        $facturado = $turno->loFacturado();
        $transferido = $porForma[FormaDePago::Transferencia->value] ?? Decimal::cero();

        return [
            'turno'     => $turno,
            'cerrado'   => $cerrado,
            'abrio'     => $turno->usuario->name ?? '—',
            'abiertoEn' => $turno->abierto_en->format('d/m/Y H:i'),
            'cerro'     => $cerrado ? ($turno->cerradoPor->name ?? '—') : null,
            'cerradoEn' => $cerrado ? $turno->cerrado_en?->format('d/m/Y H:i') : null,
            'fondo'     => Decimal::de($turno->fondo_inicial)->redondeado(2),
            'formas'    => $formas,
            'cobrado'   => $cobrado->redondeado(2),
            'esperado'  => $turno->efectivoEsperado()->redondeado(2),
            'contado'   => $cerrado && $turno->efectivo_contado !== null ? Decimal::de($turno->efectivo_contado)->redondeado(2) : null,
            'resultado' => $diferencia === null ? null : self::resultado($diferencia),
            'cuadra'    => $diferencia?->esCero(),
            'notas'     => $cerrado ? $turno->notas_cierre : null,

            'pos'              => $cerrado && $turno->tarjeta_pos !== null ? Decimal::de($turno->tarjeta_pos)->redondeado(2) : null,
            'tarjeta'          => $turno->tarjetaEsperada()->redondeado(2),
            'cobrosConTarjeta' => $turno->cobrosConTarjeta(),
            'posResultado'     => $delPos === null ? null : self::resultado($delPos),
            'posCuadra'        => $delPos?->esCero(),

            'facturas'  => $facturado['facturas'],
            'facturado' => $facturado['total']->redondeado(2),
            'seguros'   => $facturado['aCargoDelSeguro']->redondeado(2),

            'transferido' => $transferido->redondeado(2),
            'enMostrador' => $cobrado->restar($transferido)->redondeado(2),
            ...self::cobros($turno),
        ];
    }

    private static function resultado(Decimal $diferencia): string
    {
        if ($diferencia->esCero()) {
            return 'CUADRA';
        }

        $monto = $diferencia->esNegativo() ? Decimal::cero()->restar($diferencia) : $diferencia;

        return ($diferencia->esNegativo() ? 'FALTAN L ' : 'SOBRAN L ').number_format((float) $monto->redondeado(2), 2);
    }

    /**
     * Cada pago de cada recibo, en su lista. Las transferencias por banco y
     * hora; el resto por forma y hora; los anulados aparte, porque esa
     * plata se devolvió. Con lo suyo cargado de una vez: un papel de
     * cuarenta recibos no son cuarenta consultas (§13.2).
     *
     * @return array{
     *     transferencias: list<array{banco: string, referencia: string|null, hora: string, paciente: string, recibo: string, monto: string}>,
     *     porBanco: array<string, string>,
     *     mostrador: list<array{forma: string, hora: string, paciente: string, recibo: string, monto: string}>,
     *     anulados: list<array{recibo: string, paciente: string, monto: string, motivo: string|null}>,
     *     recortado: bool,
     * }
     */
    private static function cobros(TurnoDeCaja $turno): array
    {
        $abonos = $turno->abonos()
            ->with([
                'medios' => fn ($medios) => $medios->orderBy('id'),
                'cuenta:id,numero,encuentro_id',
                'cuenta.encuentro:id,persona_id',
                'cuenta.encuentro.persona' => fn ($relacion) => $relacion->withTrashed(),
            ])
            ->orderBy('id')
            ->limit(self::RECIBOS_EN_EL_PAPEL + 1)
            ->get();

        $transferencias = [];
        $mostrador = [];
        $anulados = [];
        $sumas = [];

        foreach ($abonos->take(self::RECIBOS_EN_EL_PAPEL) as $abono) {
            $paciente = $abono->cuenta->encuentro->persona->nombreCompleto();

            if (! $abono->estado->bajaElSaldo()) {
                $anulados[] = [
                    'recibo'   => $abono->numero,
                    'paciente' => $paciente,
                    'monto'    => Decimal::de($abono->total)->redondeado(2),
                    'motivo'   => $abono->motivo_anulacion,
                ];

                continue;
            }

            /* Un turno que pasa de medianoche dice también el día. */
            $hora = $abono->recibido_en->format($abono->recibido_en->isSameDay($turno->abierto_en) ? 'H:i' : 'd/m H:i');

            foreach ($abono->medios as $medio) {
                $monto = Decimal::de($medio->monto)->redondeado(2);

                if ($medio->forma !== FormaDePago::Transferencia) {
                    $mostrador[] = [
                        'forma'    => $medio->forma->etiqueta(),
                        'hora'     => $hora,
                        'paciente' => $paciente,
                        'recibo'   => $abono->numero,
                        'monto'    => $monto,
                    ];

                    continue;
                }

                $banco = $medio->banco ?? 'Sin banco';
                $sumas[$banco] = ($sumas[$banco] ?? Decimal::cero())->sumar($monto);

                $transferencias[] = [
                    'banco'      => $banco,
                    'referencia' => $medio->referencia,
                    'hora'       => $hora,
                    'paciente'   => $paciente,
                    'recibo'     => $abono->numero,
                    'monto'      => $monto,
                ];
            }
        }

        /* `usort` es estable: adentro de cada grupo quedan en el orden en que entraron. */
        usort($transferencias, fn (array $una, array $otra): int => NormalizadorDeTexto::compararAlfabetico($una['banco'], $otra['banco']));
        usort($mostrador, fn (array $uno, array $otro): int => $uno['forma'] <=> $otro['forma']);
        ksort($sumas);

        return [
            'transferencias' => $transferencias,
            'porBanco'       => array_map(fn (Decimal $suma): string => $suma->redondeado(2), $sumas),
            'mostrador'      => $mostrador,
            'anulados'       => $anulados,
            'recortado'      => $abonos->count() > self::RECIBOS_EN_EL_PAPEL,
        ];
    }
}
