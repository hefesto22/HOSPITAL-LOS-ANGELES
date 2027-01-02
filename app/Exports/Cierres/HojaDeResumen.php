<?php

declare(strict_types=1);

namespace App\Exports\Cierres;

use App\Domain\Enums\RevisionDelCierre;
use App\Support\ArqueoDelTurno;
use Carbon\CarbonInterface;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Hyperlink;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * La primera hoja: un renglón por turno con lo que se mira de cada corte,
 * y los totales de los días pedidos. El nombre del turno lleva a su hoja.
 *
 * @phpstan-import-type Arqueo from ArqueoDelTurno
 */
final class HojaDeResumen implements Export, WithEvents, WithTitle
{
    private const PRIMERA = 5;

    /**
     * @param list<array{titulo: string, arqueo: Arqueo}> $cierres
     */
    public function __construct(
        private readonly array $cierres,
        private readonly string $hospital,
        private readonly CarbonInterface $desde,
        private readonly CarbonInterface $hasta,
    ) {}

    public function title(): string
    {
        return 'RESUMEN';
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

        $hoja->anchos([
            'A' => 12, 'B' => 12, 'C' => 24, 'D' => 14, 'E' => 14, 'F' => 15, 'G' => 15,
            'H' => 15, 'I' => 14, 'J' => 13, 'K' => 13, 'L' => 14, 'M' => 44,
        ]);

        $hoja->texto('A1', mb_strtoupper($this->hospital));
        $hoja->negrita('A1', Hoja::MARCA, 14);
        $hoja->texto('A2', 'CIERRES DE CAJA DEL '.$this->desde->format('d/m/Y').' AL '.$this->hasta->format('d/m/Y'));
        $hoja->negrita('A2');

        $hoja->encabezado('A4:M4', [
            'A4' => 'Día', 'B4' => 'Turno', 'C4' => 'Cerró', 'D4' => 'Efectivo', 'E4' => 'Tarjeta',
            'F4' => 'Transferencia', 'G4' => 'Total cobrado', 'H4' => 'Tenía que haber', 'I4' => 'Se contó',
            'J4' => 'Diferencia', 'K4' => 'Dif. del POS', 'L4' => 'Revisión', 'M4' => 'Qué pasó',
        ]);
        $pagina->getStyle('D4:K4')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT)->setWrapText(true);
        $pagina->getRowDimension(4)->setRowHeight(28);

        $fila = self::PRIMERA;

        foreach ($this->cierres as $cierre) {
            $arqueo = $cierre['arqueo'];
            $turno = $arqueo['turno'];

            $hoja->texto("A{$fila}", $turno->fecha_operacion->format('d/m/Y'));
            $hoja->texto("B{$fila}", $turno->etiquetaCorta());
            $pagina->getCell("B{$fila}")->setHyperlink(new Hyperlink("sheet://'{$cierre['titulo']}'!A1", 'Ir a la hoja de este cierre'));
            $pagina->getStyle("B{$fila}")->getFont()->setUnderline(true)->getColor()->setRGB(Hoja::MARCA);
            $hoja->texto("C{$fila}", mb_strtoupper((string) $arqueo['cerro']));

            $hoja->plata("D{$fila}", $arqueo['formas'][0]['monto'] ?? null);
            $hoja->plata("E{$fila}", $arqueo['formas'][1]['monto'] ?? null);
            $hoja->plata("F{$fila}", $arqueo['formas'][2]['monto'] ?? null);
            $hoja->formula("G{$fila}", "=SUM(D{$fila}:F{$fila})");
            $hoja->plata("H{$fila}", $arqueo['esperado']);
            $hoja->plata("I{$fila}", $arqueo['contado']);
            $hoja->formula("J{$fila}", "=I{$fila}-H{$fila}");

            /* Los turnos de antes del 8-dic-2026 no tienen cierre de POS. */
            $hoja->plata("K{$fila}", $turno->tarjeta_diferencia);

            $hoja->texto("L{$fila}", $turno->revision?->etiqueta() ?? 'Sin revisar');
            $hoja->negrita("L{$fila}", match ($turno->revision) {
                RevisionDelCierre::Bien => Hoja::BIEN,
                RevisionDelCierre::Mal  => Hoja::MAL,
                default                 => Hoja::SUAVE,
            });
            $hoja->texto("M{$fila}", $turno->revision_nota ?? $arqueo['notas']);

            $fila++;
        }

        $ultima = $fila - 1;

        if ($ultima < self::PRIMERA) {
            $hoja->texto('A5', 'No hay turnos cerrados en esos días.');

            return;
        }

        $hoja->rayas('A'.self::PRIMERA.":M{$ultima}");
        $pagina->getStyle('A'.self::PRIMERA.":M{$ultima}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
        $pagina->getStyle("L4:M{$ultima}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT)->setIndent(1);
        $pagina->getStyle('M'.self::PRIMERA.":M{$ultima}")->getAlignment()->setWrapText(true);

        $hoja->texto("A{$fila}", 'TOTAL');
        $hoja->texto("B{$fila}", count($this->cierres).(count($this->cierres) === 1 ? ' turno' : ' turnos'));

        /*
         * Lo que tenía que haber y lo contado no se suman: es la
         * misma plata que pasa de un turno al otro.
         */
        foreach (['D', 'E', 'F', 'G', 'J', 'K'] as $columna) {
            $hoja->formula("{$columna}{$fila}", "=SUM({$columna}".self::PRIMERA.":{$columna}{$ultima})");
        }

        $hoja->comoPlata('D'.self::PRIMERA.":K{$fila}");
        $hoja->fondo("A{$fila}:M{$fila}");
        $hoja->negrita("A{$fila}:M{$fila}");

        $pagina->setAutoFilter("A4:M{$ultima}");
        $pagina->freezePane('C5');
        $pagina->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(4, 4);
        $hoja->paraImprimir(acostada: true);
    }
}
