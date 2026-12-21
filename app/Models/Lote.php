<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\GuardaEnMayusculas;
use App\Traits\HasAuditFields;
use Carbon\CarbonInterface;
use Database\Factories\LoteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Un lote del fabricante: mismo producto, distinto vencimiento.
 *
 * No lleva `almacen_id`. Un lote puede estar repartido entre la bodega y
 * la farmacia, y su vencimiento es el mismo en las dos porque lo puso el
 * laboratorio. Cuánto hay en cada lugar es `Existencia`.
 *
 * @property int $id
 * @property int $item_id
 * @property int|null $item_presentacion_id
 * @property string $numero
 * @property CarbonInterface|null $fecha_vencimiento
 * @property CarbonInterface|null $fecha_fabricacion
 * @property CarbonInterface|null $fecha_apertura
 * @property string|null $registro_sanitario
 * @property string|null $proveedor
 * @property string|null $notas
 */
class Lote extends Model
{
    use GuardaEnMayusculas;
    use HasAuditFields;

    /** @use HasFactory<LoteFactory> */
    use HasFactory;

    use SoftDeletes;

    protected $table = 'lotes';

    /** @var list<string> */
    protected $fillable = [
        'item_id',
        'item_presentacion_id',
        'numero',
        'fecha_vencimiento',
        'fecha_fabricacion',
        'fecha_apertura',
        'registro_sanitario',
        'proveedor',
        'notas',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_vencimiento' => 'date',
            'fecha_fabricacion' => 'date',
            'fecha_apertura'    => 'date',
        ];
    }

    /**
     * 🔴 El número de lote se canoniza en tres lugares y los tres hacen
     * falta. Este es el último: el que vale aunque la escritura no venga
     * de un formulario ni de `ResolutorDeLote` —un import del inventario
     * viejo, un comando—.
     *
     * Sin esto, «lot-1» y «LOT-1» son dos lotes del mismo producto, con
     * dos existencias y dos vencimientos, y FEFO sugiere el que no era.
     *
     * ⚠️ El VENCIMIENTO y el registro sanitario no se tocan: uno es
     * fecha y el otro es un código que emite quien lo emite.
     */
    /**
     * @return array<int, string>
     */
    public static function camposEnMayusculas(): array
    {
        return ['numero'];
    }

    /**
     * @return BelongsTo<Item, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /**
     * El envase con el que llegó: FRASCO DE 60 ML, CAJA X 100.
     *
     * Es lo que permite leer una existencia como «10 frascos de 60 ML» en
     * vez de «600 ML». En el estante no hay mililitros sueltos, y quien
     * va a buscarlo necesita saber cuántos envases va a tener que abrir.
     *
     * @return BelongsTo<ItemPresentacion, $this>
     */
    public function presentacion(): BelongsTo
    {
        /*
         * Con las retiradas: un envase que cambió de tamaño se reemplaza y
         * el viejo queda borrado lógicamente, pero lo que pasó con él se
         * sigue leyendo como era (13-oct-2026).
         */
        return $this->belongsTo(ItemPresentacion::class, 'item_presentacion_id')->withTrashed();
    }

    /**
     * @return HasMany<Existencia, $this>
     */
    public function existencias(): HasMany
    {
        return $this->hasMany(Existencia::class);
    }

    /**
     * ¿Ya venció a esa fecha?
     *
     * Un lote sin fecha de vencimiento nunca vence. Es el caso del
     * material que se rastrea por número de serie y no caduca.
     */
    public function estaVencidoAl(CarbonInterface $fecha): bool
    {
        return $this->fecha_vencimiento !== null
            && $this->fecha_vencimiento->endOfDay()->lessThan($fecha);
    }

    /**
     * Días que faltan para vencer, o `null` si no vence.
     *
     * Negativo si ya venció: quien lo lee necesita saber hace cuánto.
     */
    public function diasParaVencerDesde(CarbonInterface $fecha): ?int
    {
        if ($this->fecha_vencimiento === null) {
            return null;
        }

        /*
         * El cast a int no es cosmético: desde Carbon 3 los `diff*`
         * devuelven float, y con `strict_types` eso sería un TypeError
         * contra el `?int` declarado. Como los dos extremos pasan por
         * `startOfDay()`, la parte decimal siempre es cero.
         */
        return (int) $fecha->copy()->startOfDay()
            ->diffInDays($this->fecha_vencimiento->copy()->startOfDay(), false);
    }

    /**
     * ¿Ya se abrió? (21-dic-2026)
     *
     * Es del kit del laboratorio: el reactivo abierto dura menos, y
     * mientras hay uno abierto las pruebas salen de ese.
     */
    public function estaAbierto(): bool
    {
        return $this->fecha_apertura !== null;
    }

    /**
     * Días que lleva abierto, o `null` si no se ha abierto.
     */
    public function diasAbiertoAl(CarbonInterface $fecha): ?int
    {
        if ($this->fecha_apertura === null) {
            return null;
        }

        return (int) $this->fecha_apertura->copy()->startOfDay()
            ->diffInDays($fecha->copy()->startOfDay(), false);
    }

    /**
     * FEFO — First Expired, First Out.
     *
     * Sale primero lo que vence primero, NO lo que entró primero. Con
     * medicamentos, FIFO deja vencer en el estante el lote viejo mientras
     * se despacha el nuevo.
     *
     * Los lotes sin vencimiento van al final: no corren riesgo, así que no
     * tienen por qué desplazar a los que sí.
     *
     * @param Builder<Lote> $consulta
     *
     * @return Builder<Lote>
     */
    public function scopeEnOrdenFefo(Builder $consulta): Builder
    {
        return $consulta
            ->orderByRaw('fecha_vencimiento asc nulls last')
            ->orderBy('id');
    }

    /**
     * @param Builder<Lote> $consulta
     *
     * @return Builder<Lote>
     */
    public function scopeVigentesAl(Builder $consulta, CarbonInterface $fecha): Builder
    {
        return $consulta->where(function (Builder $sub) use ($fecha): void {
            $sub->whereNull('fecha_vencimiento')
                ->orWhereDate('fecha_vencimiento', '>=', $fecha->toDateString());
        });
    }
}
