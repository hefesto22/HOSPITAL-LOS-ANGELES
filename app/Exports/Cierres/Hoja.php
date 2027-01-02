<?php

declare(strict_types=1);

namespace App\Exports\Cierres;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Cómo se escribe en las hojas del Excel de los cierres: los colores del
 * papel y cada dato con su tipo.
 *
 * 🔴 Lo que no es plata se escribe como TEXTO: la referencia «004512» de
 * una transferencia, puesta como número, pierde los ceros y ya no se
 * encuentra en el banco. Y un texto que empieza con «=» no se vuelve una
 * fórmula.
 */
final class Hoja
{
    public const MARCA = '0C4A6E';

    public const SUAVE = '475569';

    public const RAYA = 'CBD5E1';

    public const FONDO = 'F1F5F9';

    public const BIEN = '15803D';

    public const MAL = 'B91C1C';

    public const OJO = 'A16207';

    private const LEMPIRAS = '"L" #,##0.00;[Red]-"L" #,##0.00';

    public function __construct(private readonly Worksheet $hoja)
    {
        $hoja->getParentOrThrow()->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $hoja->setShowGridlines(false);
    }

    /**
     * @param array<string, int|float> $anchos
     */
    public function anchos(array $anchos): void
    {
        foreach ($anchos as $columna => $ancho) {
            $this->hoja->getColumnDimension($columna)->setWidth($ancho);
        }
    }

    public function texto(string $celda, ?string $texto): void
    {
        $this->hoja->setCellValueExplicit($celda, $texto ?? '', DataType::TYPE_STRING);
    }

    /**
     * La plata va como número, para que se pueda sumar. Cómo se ve lo
     * pone `comoPlata()` de una vez para todo el rango: dar el formato
     * celda por celda hacía que un mes de cierres tardara doce segundos.
     *
     * @param numeric-string|string|null $monto
     */
    public function plata(string $celda, ?string $monto): void
    {
        if ($monto !== null && is_numeric($monto)) {
            $this->hoja->setCellValueExplicit($celda, $monto, DataType::TYPE_NUMERIC);
        }
    }

    public function formula(string $celda, string $formula): void
    {
        $this->hoja->setCellValueExplicit($celda, $formula, DataType::TYPE_FORMULA);
    }

    /**
     * La barra de color de un bloque, con sus rótulos en blanco.
     *
     * @param array<string, string> $rotulos celda → texto
     */
    public function encabezado(string $rango, array $rotulos): void
    {
        foreach ($rotulos as $celda => $rotulo) {
            $this->texto($celda, $rotulo);
        }

        $this->estilo($rango, [
            'font'      => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill'      => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::MARCA]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
    }

    public function negrita(string $rango, ?string $color = null, ?int $tamano = null): void
    {
        $letra = ['bold' => true];

        if ($color !== null) {
            $letra['color'] = ['rgb' => $color];
        }

        if ($tamano !== null) {
            $letra['size'] = $tamano;
        }

        $this->estilo($rango, ['font' => $letra]);
    }

    public function tenue(string $rango): void
    {
        $this->hoja->getStyle($rango)->getFont()->getColor()->setRGB(self::SUAVE);
    }

    public function fondo(string $rango): void
    {
        $this->hoja->getStyle($rango)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::FONDO);
    }

    public function rayas(string $rango): void
    {
        $this->estilo($rango, ['borders' => [
            'horizontal' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => self::RAYA]],
            'bottom'     => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::RAYA]],
        ]]);
    }

    public function aLaDerecha(string $rango): void
    {
        $this->hoja->getStyle($rango)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    }

    /**
     * Un texto largo —la explicación, un motivo— en varias columnas, con
     * el alto que le toca: una celda combinada no crece sola.
     */
    public function parrafo(string $rango, string $texto, int $letrasPorRenglon): void
    {
        [$celda] = explode(':', $rango);
        $this->texto($celda, $texto);
        $this->hoja->mergeCells($rango);
        $this->hoja->getStyle($rango)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);

        $renglones = 0;

        foreach (explode("\n", $texto) as $linea) {
            $renglones += max(1, (int) ceil(mb_strlen($linea) / max(1, $letrasPorRenglon)));
        }

        $fila = (int) preg_replace('/\D/', '', $celda);
        $this->hoja->getRowDimension($fila)->setRowHeight(max(1, $renglones) * 13.5 + 2);
    }

    /**
     * Lista para imprimir: carta, a lo ancho de una página y con el número
     * de hoja al pie.
     */
    public function paraImprimir(bool $acostada): void
    {
        $this->hoja->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setOrientation($acostada ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)
            ->setFitToHeight(0);

        $this->hoja->getPageMargins()->setTop(0.5)->setBottom(0.6)->setLeft(0.4)->setRight(0.4);
        $this->hoja->getHeaderFooter()->setOddFooter('&L&8&A&R&8Página &P de &N');
    }

    public function comoPlata(string $rango): void
    {
        $this->estilo($rango, [
            'numberFormat' => ['formatCode' => self::LEMPIRAS],
            'alignment'    => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
        ]);
    }

    /**
     * Todo lo de un rango en una sola pasada.
     *
     * @param array<string, mixed> $estilo
     */
    private function estilo(string $rango, array $estilo): void
    {
        $this->hoja->getStyle($rango)->applyFromArray($estilo);
    }
}
