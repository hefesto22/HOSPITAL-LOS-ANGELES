<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Enums\TipoConvenio;
use App\Models\Convenio;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * De quién es el reporte del mes: de todos, de los particulares, de los
 * seguros o de UN seguro (Mauricio, 7-dic-2026: «que se pueda sacar por
 * paciente particular o por seguro, y qué seguro»).
 *
 * ─────────────────────────────────────────────────────────────────────
 * QUÉ ES PARTICULAR Y QUÉ ES SEGURO
 * ─────────────────────────────────────────────────────────────────────
 *
 * Se decide por el convenio CONGELADO en la factura, no por el de la
 * cuenta hoy: el reporte explica papeles ya emitidos.
 *
 *   Particular  la factura de contado: la del convenio CONTADO, o la que
 *               no tiene convenio.
 *   Seguro      cualquier otro convenio, el de REEMBOLSO incluido: la
 *               factura sale a nombre de la aseguradora aunque la pague
 *               entera el paciente (`TipoConvenio::facturaANombreDelSeguro()`).
 *               En la lista lleva «· reembolso» para que no se confunda con
 *               un seguro que debe.
 *
 * La pantalla (`?pagador=` y el control de arriba) y el papel leen la
 * misma cadena con `de()`, y lo que no se entiende es «todos», nunca un
 * error, igual que las fechas de `Periodo`. Y el filtro lo pone UNA
 * función, `filtrar()`, sobre la consulta de facturas: si la pantalla y el
 * papel filtraran cada uno a su manera, el papel podría decir otro número.
 */
final readonly class PagadorDelReporte
{
    public const TODOS = 'todos';

    public const PARTICULARES = 'particulares';

    public const SEGUROS = 'seguros';

    private const UN_SEGURO = 'convenio';

    private function __construct(
        private string $clave,
        private ?int $convenioId = null,
        private ?string $nombre = null,
    ) {}

    public static function todos(): self
    {
        return new self(self::TODOS);
    }

    /**
     * Lo que llega del navegador o de la URL: «particulares», «seguros» o
     * el id de un convenio. Un convenio que no existe es «todos»; el de
     * contado, «particulares». Los dados de baja se pueden elegir: sus
     * facturas siguen siendo dinero del período (§9.M33).
     */
    public static function de(mixed $valor): self
    {
        if ($valor === self::PARTICULARES || $valor === self::SEGUROS) {
            return new self($valor);
        }

        $texto = is_int($valor) ? (string) $valor : $valor;

        if (! is_string($texto) || preg_match('/^[1-9]\d{0,17}$/', $texto) !== 1) {
            return self::todos();
        }

        $convenio = Convenio::withTrashed()->find((int) $texto, ['id', 'nombre', 'tipo']);

        if (! $convenio instanceof Convenio) {
            return self::todos();
        }

        if ($convenio->tipo === TipoConvenio::Contado) {
            return new self(self::PARTICULARES);
        }

        return new self(self::UN_SEGURO, $convenio->id, $convenio->nombre);
    }

    /**
     * Cómo se guarda en la pantalla y en la URL: vacío es «todos».
     */
    public function valor(): string
    {
        return match ($this->clave) {
            self::UN_SEGURO => (string) $this->convenioId,
            self::TODOS     => '',
            default         => $this->clave,
        };
    }

    public function esTodos(): bool
    {
        return $this->clave === self::TODOS;
    }

    public function esDeParticulares(): bool
    {
        return $this->clave === self::PARTICULARES;
    }

    /**
     * Todos los seguros o uno: el botón «Seguros» va encendido en los dos.
     */
    public function esDeSeguros(): bool
    {
        return $this->clave === self::SEGUROS || $this->clave === self::UN_SEGURO;
    }

    public function etiqueta(): string
    {
        return match ($this->clave) {
            self::PARTICULARES => 'Particulares',
            self::SEGUROS      => 'Todos los seguros',
            self::UN_SEGURO    => (string) $this->nombre,
            default            => 'Todos los pacientes',
        };
    }

    /**
     * Le pone el filtro a una consulta que trae la tabla `facturas`. Con
     * «todos» no le toca nada.
     */
    public function filtrar(Builder $consulta): Builder
    {
        return match ($this->clave) {
            self::PARTICULARES => $consulta->where(function (Builder $deContado): void {
                $deContado->whereNull('facturas.convenio_id')
                    ->orWhereIn('facturas.convenio_id', self::conveniosDeContado());
            }),
            self::SEGUROS => $consulta->whereNotNull('facturas.convenio_id')
                ->whereNotIn('facturas.convenio_id', self::conveniosDeContado()),
            self::UN_SEGURO => $consulta->where('facturas.convenio_id', $this->convenioId),
            default         => $consulta,
        };
    }

    /**
     * Los seguros que se pueden elegir, por nombre: los vigentes y los dados
     * de baja que tienen facturas.
     *
     * @return array<int, string> id => nombre
     */
    public static function seguros(): array
    {
        return Convenio::withTrashed()
            ->where('tipo', '<>', TipoConvenio::Contado->value)
            ->where(function (EloquentBuilder $elegibles): void {
                $elegibles->whereNull('deleted_at')
                    ->orWhereExists(function (Builder $conFacturas): void {
                        $conFacturas->selectRaw('1')
                            ->from('facturas')
                            ->whereColumn('facturas.convenio_id', 'convenios.id');
                    });
            })
            ->orderBy('nombre')
            ->get(['id', 'nombre', 'tipo'])
            ->mapWithKeys(fn (Convenio $convenio): array => [
                $convenio->id => $convenio->tipo === TipoConvenio::Reembolso
                    ? $convenio->nombre.' · reembolso'
                    : $convenio->nombre,
            ])
            ->all();
    }

    private static function conveniosDeContado(): Builder
    {
        return DB::table('convenios')
            ->select('convenios.id')
            ->where('convenios.tipo', TipoConvenio::Contado->value);
    }
}
