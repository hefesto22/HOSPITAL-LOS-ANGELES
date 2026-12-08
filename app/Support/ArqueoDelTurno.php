<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Enums\FormaDePago;
use App\Domain\ValueObjects\Decimal;
use App\Models\AbonoMedio;
use App\Models\TurnoDeCaja;

/**
 * El papel del cierre de caja (Mauricio, 3-dic-2026).
 *
 * «Al darle contar y cerrar, que se abra un modal para imprimir el
 * reporte: así lo manejan bien por turno y tienen su copia física.» Junta
 * en un arreglo lo que la hoja `turnos/imprimir` dibuja: quién abrió y
 * quién cerró, con cuánto abrió, cada forma de pago, el arqueo con su
 * resultado, lo facturado y lo que quedó a cargo de los seguros, y los
 * recibos uno por uno.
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
     *     formas: list<array{etiqueta: string, monto: string, nota: string, gaveta: bool}>,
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
     *     recibos: list<array{numero: string, hora: string, paciente: string, cuenta: string, formas: string, total: string, anulado: bool, motivo: string|null}>,
     *     vigentes: int,
     *     anulados: int,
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
                'nota'     => $forma->dondeSeCuadra(),
                'gaveta'   => $forma->seCuentaEnElArqueo(),
            ];
        }

        $cerrado = ! $turno->estaAbierto() && $turno->cerrado_en !== null;
        $diferencia = $cerrado && $turno->diferencia !== null ? Decimal::de($turno->diferencia) : null;
        $delPos = $cerrado && $turno->tarjeta_diferencia !== null ? Decimal::de($turno->tarjeta_diferencia) : null;
        $facturado = $turno->loFacturado();
        [$recibos, $vigentes, $anulados, $recortado] = self::recibos($turno);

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
            'recibos'   => $recibos,
            'vigentes'  => $vigentes,
            'anulados'  => $anulados,
            'recortado' => $recortado,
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
     * Los recibos en el orden en que se hicieron, con el nombre del
     * paciente y cómo se pagó. Con lo suyo cargado de una vez: un papel
     * de cuarenta recibos no son cuarenta consultas (§13.2).
     *
     * @return array{0: list<array{numero: string, hora: string, paciente: string, cuenta: string, formas: string, total: string, anulado: bool, motivo: string|null}>, 1: int, 2: int, 3: bool}
     */
    private static function recibos(TurnoDeCaja $turno): array
    {
        $abonos = $turno->abonos()
            ->with([
                'medios',
                'cuenta:id,numero,encuentro_id',
                'cuenta.encuentro:id,persona_id',
                'cuenta.encuentro.persona' => fn ($relacion) => $relacion->withTrashed(),
            ])
            ->orderBy('id')
            ->limit(self::RECIBOS_EN_EL_PAPEL + 1)
            ->get();

        $recortado = $abonos->count() > self::RECIBOS_EN_EL_PAPEL;
        $lineas = [];
        $vigentes = 0;
        $anulados = 0;

        foreach ($abonos->take(self::RECIBOS_EN_EL_PAPEL) as $abono) {
            $vivo = $abono->estado->bajaElSaldo();

            if ($vivo) {
                $vigentes++;
            } else {
                $anulados++;
            }

            $lineas[] = [
                'numero'   => $abono->numero,
                'hora'     => $abono->recibido_en->format('d/m H:i'),
                'paciente' => $abono->cuenta->encuentro->persona->nombreCompleto(),
                'cuenta'   => $abono->cuenta->numero,
                'formas'   => $abono->medios
                    ->map(fn (AbonoMedio $medio): string => $medio->forma->etiqueta())
                    ->unique()
                    ->implode(' + '),
                'total'   => Decimal::de($abono->total)->redondeado(2),
                'anulado' => ! $vivo,
                'motivo'  => $vivo ? null : $abono->motivo_anulacion,
            ];
        }

        return [$lineas, $vigentes, $anulados, $recortado];
    }
}
