<?php

declare(strict_types=1);

namespace App\Exports\Cierres;

use App\Domain\Enums\EstadoTurnoDeCaja;
use App\Domain\Exceptions\CajaException;
use App\Models\Sede;
use App\Models\TurnoDeCaja;
use App\Support\ArqueoDelTurno;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithPreCalculateFormulas;

/**
 * ─────────────────────────────────────────────────────────────────────
 * LOS CIERRES DE CAJA EN EXCEL (Mauricio, 2-ene-2027)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «Descargar los cierres en Excel de un día a otro, y cada uno en su
 * hoja.» Adelante va «RESUMEN», con un renglón por turno y los totales;
 * después, una hoja por cierre.
 *
 * Los números salen de `ArqueoDelTurno`, igual que el papel del cierre: la
 * hoja de Excel y la que firmó la cajera no pueden decir cosas distintas.
 *
 * Solo turnos cerrados —uno abierto todavía no se contó—, por el día en
 * que se abrieron (`fecha_operacion`): el turno C que abre el 31 a las 10
 * de la noche es del 31 aunque cierre el 1.
 *
 * Los totales van como fórmula y ya calculados: abierto en el celular o en
 * la vista previa del correo, una fórmula sin su resultado sale vacía.
 *
 * @phpstan-import-type Arqueo from ArqueoDelTurno
 */
final class CierresDeCaja implements Export, WithMultipleSheets, WithPreCalculateFormulas
{
    /**
     * @param list<array{titulo: string, arqueo: Arqueo}> $cierres
     */
    private function __construct(
        private readonly array $cierres,
        private readonly string $hospital,
        private readonly CarbonInterface $desde,
        private readonly CarbonInterface $hasta,
    ) {}

    /**
     * Los turnos cerrados de esos días, del primero al último. El modelo
     * ya viene acotado a la sede de quien pregunta.
     *
     * @return Builder<TurnoDeCaja>
     */
    public static function turnos(CarbonInterface $desde, CarbonInterface $hasta): Builder
    {
        return TurnoDeCaja::query()
            ->where('estado', EstadoTurnoDeCaja::Cerrado->value)
            ->whereBetween('fecha_operacion', [$desde->toDateString(), $hasta->toDateString()]);
    }

    /**
     * Cuántos cierres caben en un archivo.
     */
    public static function tope(): int
    {
        $tope = config('sihla.caja.cierres_por_excel', 100);

        return is_numeric($tope) ? (int) $tope : 100;
    }

    /**
     * @throws CajaException si pasan de `sihla.caja.cierres_por_excel`
     */
    public static function entre(CarbonInterface $desde, CarbonInterface $hasta): self
    {
        $tope = self::tope();
        $hay = self::turnos($desde, $hasta)->count();

        if ($hay > $tope) {
            throw CajaException::demasiadosCierresEnUnArchivo($hay, $tope);
        }

        $turnos = self::turnos($desde, $hasta)
            ->with(['usuario:id,name', 'cerradoPor:id,name', 'revisadoPor:id,name', 'corregidoPor:id,name'])
            ->orderBy('abierto_en')
            ->orderBy('id')
            ->get();

        $cierres = [];
        $usados = [];

        foreach ($turnos as $turno) {
            $cierres[] = ['titulo' => self::titulo($turno, $usados), 'arqueo' => ArqueoDelTurno::de($turno)];
        }

        $sede = $turnos->first()?->sede_id;

        return new self($cierres, Sede::query()->find($sede)->nombre ?? '', $desde, $hasta);
    }

    /**
     * «cierres-de-caja-2027-01-01-a-2027-01-31.xlsx».
     */
    public static function nombreDelArchivo(CarbonInterface $desde, CarbonInterface $hasta): string
    {
        return 'cierres-de-caja-'.$desde->toDateString()
            .($desde->isSameDay($hasta) ? '' : '-a-'.$hasta->toDateString()).'.xlsx';
    }

    /**
     * @return array<int, Export>
     */
    public function sheets(): array
    {
        $hojas = [new HojaDeResumen($this->cierres, $this->hospital, $this->desde, $this->hasta)];

        foreach ($this->cierres as $cierre) {
            $hojas[] = new HojaDelCierre($cierre['titulo'], $cierre['arqueo'], $this->hospital);
        }

        return $hojas;
    }

    /**
     * «02-01 TURNO A», que es como lo busca quien abre el archivo. Excel no
     * admite dos hojas con el mismo nombre, ni más de 31 letras, ni
     * ninguna de estas: \ / ? * [ ] :
     *
     * @param array<string, true> $usados
     */
    private static function titulo(TurnoDeCaja $turno, array &$usados): string
    {
        $base = $turno->fecha_operacion->format('d-m').' '.$turno->etiquetaCorta();
        $base = trim(mb_substr((string) preg_replace('#[\\\\/?*\[\]:\']#u', '-', $base), 0, 26));
        $titulo = $base;

        for ($vez = 2; isset($usados[mb_strtoupper($titulo)]); $vez++) {
            $titulo = "{$base} ({$vez})";
        }

        $usados[mb_strtoupper($titulo)] = true;

        return $titulo;
    }
}
