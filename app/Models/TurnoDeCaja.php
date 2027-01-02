<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Enums\EstadoAbono;
use App\Domain\Enums\EstadoFactura;
use App\Domain\Enums\EstadoTurnoDeCaja;
use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RevisionDelCierre;
use App\Domain\Enums\TipoDocumentoDeVenta;
use App\Domain\ValueObjects\Decimal;
use App\Models\Concerns\BelongsToSede;
use App\Models\Concerns\GuardaEnMayusculas;
use App\Traits\HasAuditFields;
use Carbon\CarbonInterface;
use Database\Factories\TurnoDeCajaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Un turno de la gaveta de una sede: desde que se abre hasta que se
 * cuenta.
 *
 * `usuario_id` es quién lo abrió y `cerrado_por` quién lo contó; pueden
 * ser personas distintas (la administración abre, la cajera del turno
 * cierra). Quién trabaja en él lo decide
 * `AbridorDeTurnoDeCaja::puedeOperar()`.
 *
 * 🔴 TODO LO QUE SE CALCULA ACÁ ES DERIVADO. El efectivo esperado sale de
 * sumar los medios de los abonos vivos del turno, nunca de una columna
 * que alguien va incrementando (§9.G1). La única excepción es
 * `efectivo_esperado`, que se CONGELA al cerrar: después del cierre, un
 * abono anulado mañana no puede cambiar el arqueo de anoche.
 *
 * @property int $id
 * @property int $sede_id
 * @property string $numero
 * @property string|null $nombre
 * @property int $usuario_id
 * @property EstadoTurnoDeCaja $estado
 * @property numeric-string $fondo_inicial
 * @property CarbonInterface $abierto_en
 * @property CarbonInterface $fecha_operacion
 * @property CarbonInterface|null $cerrado_en
 * @property int|null $cerrado_por
 * @property numeric-string|null $efectivo_esperado
 * @property numeric-string|null $efectivo_contado
 * @property numeric-string|null $diferencia
 * @property string|null $notas_cierre
 * @property numeric-string|null $tarjeta_esperada
 * @property numeric-string|null $tarjeta_pos
 * @property numeric-string|null $tarjeta_diferencia
 * @property RevisionDelCierre|null $revision
 * @property string|null $revision_nota
 * @property int|null $revisado_por
 * @property CarbonInterface|null $revisado_en
 * @property int|null $corregido_por
 * @property CarbonInterface|null $corregido_en
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class TurnoDeCaja extends Model
{
    use BelongsToSede;
    use GuardaEnMayusculas;
    use HasAuditFields;

    /** @use HasFactory<TurnoDeCajaFactory> */
    use HasFactory;

    protected $table = 'turnos_de_caja';

    /** @var list<string> */
    protected $fillable = [
        'sede_id',
        'numero',
        'nombre',
        'usuario_id',
        'estado',
        'fondo_inicial',
        'abierto_en',
        'fecha_operacion',
        'cerrado_en',
        'cerrado_por',
        'efectivo_esperado',
        'efectivo_contado',
        'diferencia',
        'notas_cierre',
        'tarjeta_esperada',
        'tarjeta_pos',
        'tarjeta_diferencia',
        'revision',
        'revision_nota',
        'revisado_por',
        'revisado_en',
        'corregido_por',
        'corregido_en',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'estado'          => EstadoTurnoDeCaja::class,
            'abierto_en'      => 'datetime',
            'fecha_operacion' => 'date',
            'cerrado_en'      => 'datetime',
            'cerrado_por'     => 'integer',
            'revision'        => RevisionDelCierre::class,
            'revisado_por'    => 'integer',
            'revisado_en'     => 'datetime',
            'corregido_por'   => 'integer',
            'corregido_en'    => 'datetime',
        ];
    }

    // ── Relaciones ────────────────────────────────────────────────────

    /**
     * El nombre del turno —«TURNO A»— es un rótulo del hospital como
     * cualquier otro y sale impreso en el corte de caja, al lado de
     * datos que ya van en mayúsculas.
     *
     * @return array<int, string>
     */
    public static function camposEnMayusculas(): array
    {
        return ['nombre'];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cerradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }

    /**
     * Quién de la administración dijo si el corte está bien o mal.
     *
     * @return BelongsTo<User, $this>
     */
    public function revisadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisado_por');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function corregidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corregido_por');
    }

    /**
     * @return HasMany<Abono, $this>
     */
    public function abonos(): HasMany
    {
        return $this->hasMany(Abono::class, 'turno_id');
    }

    /**
     * Los cortes que la administración marcó mal y le toca corregir a
     * esta persona. Lo pregunta cada página que abre, por eso va con su
     * índice (`turnos_de_caja_por_corregir`) y sin nada más.
     *
     * @return Collection<int, self>
     */
    public static function porCorregirDe(int|string|null $usuario): Collection
    {
        if (! is_numeric($usuario)) {
            return new Collection;
        }

        return self::query()
            ->where('revision', RevisionDelCierre::Mal->value)
            ->where('cerrado_por', (int) $usuario)
            ->orderBy('id')
            ->get();
    }

    // ── Lo que el arqueo necesita saber ───────────────────────────────

    public function estaAbierto(): bool
    {
        return $this->estado->estaAbierto();
    }

    /**
     * Cuánto entró por cada forma de pago en este turno, contando solo
     * los abonos vivos.
     *
     * Una sola consulta agrupada: el cierre muestra las tres líneas y el
     * total sin traerse los recibos uno por uno.
     *
     * @return array<string, Decimal>
     */
    public function porFormaDePago(): array
    {
        /** @var array<array-key, mixed> $sumas */
        $sumas = DB::table('abono_medios')
            ->join('abonos', 'abonos.id', '=', 'abono_medios.abono_id')
            ->where('abonos.turno_id', $this->id)
            ->where('abonos.estado', EstadoAbono::Aplicado->value)
            ->groupBy('abono_medios.forma')
            ->selectRaw('abono_medios.forma AS forma, COALESCE(SUM(abono_medios.monto), 0) AS total')
            ->pluck('total', 'forma')
            ->all();

        $porForma = [];

        foreach (FormaDePago::cases() as $forma) {
            $porForma[$forma->value] = Decimal::cero();
        }

        foreach ($sumas as $forma => $total) {
            /*
             * `is_numeric` y no `is_scalar`: bcmath rechaza un booleano
             * con un error críptico, y el driver puede devolver el
             * numeric de Postgres como string o como float.
             */
            if (array_key_exists((string) $forma, $porForma) && is_numeric($total)) {
                $porForma[(string) $forma] = Decimal::de((string) $total);
            }
        }

        return $porForma;
    }

    /**
     * El efectivo que TENDRÍA que haber en la gaveta ahora mismo: el
     * fondo con el que abrió más lo que recibió en billetes.
     *
     * ⚠️ Solo efectivo. Lo de tarjeta lo liquida el POS y lo de
     * transferencia el banco; contarlos acá daría un sobrante que no
     * existe todas las noches.
     */
    public function efectivoEsperado(): Decimal
    {
        if ($this->efectivo_esperado !== null) {
            return Decimal::de($this->efectivo_esperado);
        }

        return Decimal::de($this->fondo_inicial)
            ->sumar($this->porFormaDePago()[FormaDePago::Efectivo->value] ?? Decimal::cero());
    }

    /**
     * Lo cobrado con tarjeta en el turno: contra eso se compara el cierre
     * del POS (Mauricio, 8-dic-2026). Cerrado el turno, el congelado,
     * igual que el efectivo esperado.
     */
    public function tarjetaEsperada(): Decimal
    {
        if ($this->tarjeta_esperada !== null) {
            return Decimal::de($this->tarjeta_esperada);
        }

        return $this->porFormaDePago()[FormaDePago::Tarjeta->value] ?? Decimal::cero();
    }

    /**
     * Cuántos recibos vivos del turno llevan tarjeta: el papel del POS dice
     * «Cantidad trx», y si no cuadra el monto, el número ayuda a encontrar
     * cuál falta. Un recibo con dos pasadas de tarjeta cuenta una vez.
     */
    public function cobrosConTarjeta(): int
    {
        return $this->abonos()
            ->where('estado', EstadoAbono::Aplicado->value)
            ->whereHas('medios', fn (Builder $medio): Builder => $medio->where('forma', FormaDePago::Tarjeta->value))
            ->count();
    }

    /**
     * Todo lo recibido en el turno, sin importar la forma. Es el número
     * que la cajera reporta; el arqueo es otro.
     */
    public function totalRecibido(): Decimal
    {
        $total = Decimal::cero();

        foreach ($this->porFormaDePago() as $monto) {
            $total = $total->sumar($monto);
        }

        return $total;
    }

    /**
     * Lo facturado mientras el turno estuvo abierto: cuántas facturas,
     * cuánto suman y cuánto de eso queda a cargo de los seguros.
     *
     * Para el resumen del cierre (Mauricio, 3-dic-2026: «que diga cuánto
     * en transferencia, depósitos, para seguros y en efectivo»). Lo de
     * los seguros es a crédito: no entra a la gaveta ni a ningún recibo,
     * lo paga la aseguradora después. Se muestra para que el cierre diga
     * todo lo que pasó en el turno, no solo lo que se cobró.
     *
     * La factura no lleva el turno: se cuenta por sede y por cuándo se
     * emitió, que es lo mismo porque una sede tiene una sola gaveta
     * abierta a la vez. Solo facturas vivas; las notas de crédito y las
     * anuladas no suman. Una sola consulta agrupada.
     *
     * @return array{facturas: int, total: Decimal, aCargoDelSeguro: Decimal}
     */
    public function loFacturado(): array
    {
        $hasta = $this->cerrado_en ?? now();

        $fila = DB::table('facturas')
            ->where('sede_id', $this->sede_id)
            ->where('tipo', TipoDocumentoDeVenta::Factura->value)
            ->where('estado', EstadoFactura::Emitida->value)
            ->where('emitida_en', '>=', $this->abierto_en)
            ->where('emitida_en', '<=', $hasta)
            ->selectRaw('count(*) AS facturas, COALESCE(SUM(total), 0) AS total, COALESCE(SUM(a_cargo_del_seguro), 0) AS seguros')
            ->first();

        $facturas = is_object($fila) && is_numeric($fila->facturas ?? null) ? (int) $fila->facturas : 0;
        $total = is_object($fila) && is_numeric($fila->total ?? null) ? (string) $fila->total : '0';
        $seguros = is_object($fila) && is_numeric($fila->seguros ?? null) ? (string) $fila->seguros : '0';

        return [
            'facturas'        => $facturas,
            'total'           => Decimal::de($total),
            'aCargoDelSeguro' => Decimal::de($seguros),
        ];
    }

    /**
     * «TURNO A», o el número si el turno no tiene nombre. Para los
     * mensajes: «La gaveta está en el TURNO A».
     */
    public function etiquetaCorta(): string
    {
        return $this->nombre === null || trim($this->nombre) === '' ? 'turno '.$this->numero : $this->nombre;
    }

    public function etiqueta(): string
    {
        return $this->nombre === null || trim($this->nombre) === ''
            ? $this->numero
            : $this->numero.' · '.$this->nombre;
    }
}
