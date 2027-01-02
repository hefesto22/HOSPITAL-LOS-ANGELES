<?php

declare(strict_types=1);

namespace App\Exports\Cierres;

use App\Domain\Enums\RevisionDelCierre;
use App\Models\TurnoDeCaja;
use App\Support\ArqueoDelTurno;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * La hoja de un cierre: lo mismo que dice su papel. Arriba el arqueo y lo
 * cobrado por forma de pago; después las transferencias con su referencia,
 * lo cobrado en efectivo y tarjeta, y los recibos anulados.
 *
 * @phpstan-import-type Arqueo from ArqueoDelTurno
 */
final class HojaDelCierre implements Export, WithEvents, WithTitle
{
    /**
     * @param Arqueo $arqueo
     */
    public function __construct(
        private readonly string $titulo,
        private readonly array $arqueo,
        private readonly string $hospital,
    ) {}

    public function title(): string
    {
        return $this->titulo;
    }

    /**
     * @return array<string, callable>
     */
    public function registerEvents(): array
    {
        return [AfterSheet::class => fn (AfterSheet $evento) => $this->escribir($evento->sheet->getDelegate())];
    }

    private function escribir(Worksheet $pagina): void
    {
        $hoja = new Hoja($pagina);
        $turno = $this->arqueo['turno'];

        $hoja->anchos(['A' => 26, 'B' => 20, 'C' => 11, 'D' => 38, 'E' => 21, 'F' => 16]);

        $hoja->texto('A1', mb_strtoupper($this->hospital));
        $hoja->negrita('A1', Hoja::MARCA, 14);
        $hoja->texto('A2', 'CIERRE DE CAJA · '.$turno->etiquetaCorta().' · '.$turno->numero);
        $hoja->negrita('A2', null, 11);

        $hoja->texto('A3', 'Abrió '.mb_strtoupper($this->arqueo['abrio']).', '.$this->arqueo['abiertoEn']
            .'   ·   Cerró '.mb_strtoupper((string) $this->arqueo['cerro']).', '.$this->arqueo['cerradoEn']);
        $hoja->tenue('A3');

        $fila = $this->cuentas($hoja, 5);
        $fila = $this->loQueSeDijo($hoja, $turno, $fila + 1);
        $fila = $this->transferencias($hoja, $fila + 1);
        $fila = $this->enElMostrador($hoja, $fila + 1);
        $fila = $this->anulados($hoja, $fila + 1);

        if ($this->arqueo['recortado']) {
            $hoja->texto("A{$fila}", 'Este turno tiene más recibos de los que caben en la hoja.');
            $hoja->tenue("A{$fila}");
        }

        $hoja->paraImprimir(acostada: false);
    }

    /**
     * A la izquierda la gaveta y el POS; a la derecha, todo lo cobrado.
     */
    private function cuentas(Hoja $hoja, int $fila): int
    {
        $hoja->encabezado("A{$fila}:B{$fila}", ["A{$fila}" => $this->arqueo['pos'] === null ? 'LA GAVETA' : 'LA GAVETA Y EL POS']);
        $hoja->encabezado("D{$fila}:F{$fila}", ["D{$fila}" => 'LO COBRADO EN EL TURNO']);

        $primera = $fila + 1;
        $izquierda = $primera;

        $renglones = [
            ['Fondo con que abrió', $this->arqueo['fondo']],
            ['Efectivo recibido', $this->arqueo['formas'][0]['monto'] ?? null],
            ['Tenía que haber', $this->arqueo['esperado']],
            ['Se contó', $this->arqueo['contado']],
        ];

        foreach ($renglones as [$rotulo, $monto]) {
            $hoja->texto("A{$izquierda}", $rotulo);
            $hoja->plata("B{$izquierda}", $monto);
            $izquierda++;
        }

        $izquierda = self::resultado($hoja, $izquierda, 'Diferencia', $this->arqueo['cuadra']);

        if ($this->arqueo['pos'] !== null) {
            $hoja->texto("A{$izquierda}", 'Cobrado con tarjeta');
            $hoja->plata("B{$izquierda}", $this->arqueo['tarjeta']);
            $izquierda++;
            $hoja->texto("A{$izquierda}", 'Cierre del POS');
            $hoja->plata("B{$izquierda}", $this->arqueo['pos']);
            $izquierda++;
            $izquierda = self::resultado($hoja, $izquierda, 'Diferencia del POS', $this->arqueo['posCuadra']);
        }

        $derecha = $primera;

        foreach ($this->arqueo['formas'] as $forma) {
            $hoja->texto("D{$derecha}", $forma['etiqueta']);
            $hoja->plata("F{$derecha}", $forma['monto']);
            $derecha++;
        }

        $hoja->texto("D{$derecha}", 'Total cobrado');
        $hoja->formula("F{$derecha}", "=SUM(F{$primera}:F".($derecha - 1).')');
        $hoja->negrita("D{$derecha}:F{$derecha}");
        $derecha++;

        $hoja->texto("D{$derecha}", $this->arqueo['facturas'].($this->arqueo['facturas'] === 1 ? ' factura emitida' : ' facturas emitidas'));
        $hoja->plata("F{$derecha}", $this->arqueo['facturado']);
        $derecha++;
        $hoja->texto("D{$derecha}", 'A cargo de los seguros (a crédito)');
        $hoja->plata("F{$derecha}", $this->arqueo['seguros']);
        $derecha++;

        $hoja->comoPlata("B{$primera}:B".($izquierda - 1));
        $hoja->comoPlata("F{$primera}:F".($derecha - 1));
        $hoja->rayas("A{$primera}:B".($izquierda - 1));
        $hoja->rayas("D{$primera}:F".($derecha - 1));

        return max($izquierda, $derecha);
    }

    /**
     * Contado menos esperado, con la fórmula a la vista y en el color del
     * papel: verde si cuadra, rojo si falta, ámbar si sobra.
     */
    private static function resultado(Hoja $hoja, int $fila, string $rotulo, ?bool $cuadra): int
    {
        $hoja->texto("A{$fila}", $rotulo.($cuadra === true ? ' · cuadra' : ''));
        $hoja->formula("B{$fila}", '=B'.($fila - 1).'-B'.($fila - 2));
        $hoja->negrita("A{$fila}:B{$fila}", $cuadra === true ? Hoja::BIEN : Hoja::MAL);

        return $fila + 1;
    }

    /**
     * La explicación de quien cerró y lo que dijo la administración.
     */
    private function loQueSeDijo(Hoja $hoja, TurnoDeCaja $turno, int $fila): int
    {
        if (filled($this->arqueo['notas'])) {
            $hoja->parrafo("A{$fila}:F{$fila}", 'Qué pasó: '.$this->arqueo['notas'], 120);
            $fila++;
        }

        $revision = match ($turno->revision) {
            null                         => 'Sin revisar',
            RevisionDelCierre::Bien      => 'Está bien',
            RevisionDelCierre::Mal       => 'Está mal: '.$turno->revision_nota,
            RevisionDelCierre::Corregido => 'Corregido por '.mb_strtoupper($turno->corregidoPor->name ?? '—')
                .' el '.$turno->corregido_en?->format('d/m/Y H:i').'. Se le pidió: '.$turno->revision_nota,
        };

        if ($turno->revision !== null && $turno->revisado_en !== null) {
            $revision .= ' ('.mb_strtoupper($turno->revisadoPor->name ?? '—').', '.$turno->revisado_en->format('d/m/Y H:i').')';
        }

        $hoja->parrafo("A{$fila}:F{$fila}", 'Revisión: '.$revision, 120);
        $hoja->negrita("A{$fila}", match ($turno->revision) {
            RevisionDelCierre::Bien => Hoja::BIEN,
            RevisionDelCierre::Mal  => Hoja::MAL,
            default                 => Hoja::SUAVE,
        });

        return $fila + 1;
    }

    private function transferencias(Hoja $hoja, int $fila): int
    {
        return $this->lista(
            $hoja,
            $fila,
            'TRANSFERENCIAS',
            ['Banco', 'Referencia', 'Hora', 'Paciente', 'Recibo', 'Monto'],
            array_map(fn (array $uno): array => [
                $uno['banco'], $uno['referencia'] ?? 'SIN NÚMERO', $uno['hora'], $uno['paciente'], $uno['recibo'], $uno['monto'],
            ], $this->arqueo['transferencias']),
        );
    }

    private function enElMostrador(Hoja $hoja, int $fila): int
    {
        return $this->lista(
            $hoja,
            $fila,
            'EFECTIVO Y TARJETA',
            ['Forma de pago', '', 'Hora', 'Paciente', 'Recibo', 'Monto'],
            array_map(fn (array $uno): array => [
                $uno['forma'], '', $uno['hora'], $uno['paciente'], $uno['recibo'], $uno['monto'],
            ], $this->arqueo['mostrador']),
        );
    }

    /**
     * Esa plata se devolvió: va aparte y no suma en ningún total.
     */
    private function anulados(Hoja $hoja, int $fila): int
    {
        if ($this->arqueo['anulados'] === []) {
            return $fila;
        }

        return $this->lista(
            $hoja,
            $fila,
            'RECIBOS ANULADOS (NO SUMAN)',
            ['Motivo', '', '', 'Paciente', 'Recibo', 'Monto'],
            array_map(fn (array $uno): array => [
                $uno['motivo'] ?? '', '', '', $uno['paciente'], $uno['recibo'], $uno['monto'],
            ], $this->arqueo['anulados']),
        );
    }

    /**
     * Una lista con su título, sus rótulos, un renglón por pago y el total.
     *
     * @param list<string> $rotulos
     * @param list<list<string>> $renglones de la A a la F; la F es la plata
     */
    private function lista(Hoja $hoja, int $fila, string $titulo, array $rotulos, array $renglones): int
    {
        $columnas = ['A', 'B', 'C', 'D', 'E', 'F'];

        $hoja->texto("A{$fila}", $titulo);
        $hoja->negrita("A{$fila}", Hoja::MARCA, 11);
        $fila++;

        if ($renglones === []) {
            $hoja->texto("A{$fila}", 'No hubo.');
            $hoja->tenue("A{$fila}");

            return $fila + 1;
        }

        $encabezado = [];

        foreach ($columnas as $lugar => $columna) {
            $encabezado["{$columna}{$fila}"] = $rotulos[$lugar] ?? '';
        }

        $hoja->encabezado("A{$fila}:F{$fila}", $encabezado);
        $hoja->aLaDerecha("F{$fila}");

        $primera = ++$fila;

        foreach ($renglones as $renglon) {
            foreach (['A', 'B', 'C', 'D', 'E'] as $lugar => $columna) {
                $hoja->texto("{$columna}{$fila}", $renglon[$lugar] ?? '');
            }

            $hoja->plata("F{$fila}", $renglon[5] ?? null);
            $fila++;
        }

        $hoja->rayas("A{$primera}:F".($fila - 1));

        $cuantos = count($renglones);
        $hoja->texto("D{$fila}", $cuantos.($cuantos === 1 ? ' pago' : ' pagos'));
        $hoja->formula("F{$fila}", "=SUM(F{$primera}:F".($fila - 1).')');
        $hoja->comoPlata("F{$primera}:F{$fila}");
        $hoja->fondo("A{$fila}:F{$fila}");
        $hoja->negrita("A{$fila}:F{$fila}");

        return $fila + 1;
    }
}
