<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToSede;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cómo estaba una factura antes de editarla (ADR-0010).
 *
 * Interna: ninguna pantalla la muestra. La escribe `EditorDeFactura` y
 * nadie más, y la base no deja cambiar ni borrar una copia.
 *
 * @property int $id
 * @property int $sede_id
 * @property int $factura_id
 * @property array<string, mixed> $factura
 * @property list<array<string, mixed>> $renglones
 * @property CarbonInterface $guardada_en
 * @property int $guardada_por
 */
class FacturaCopia extends Model
{
    use BelongsToSede;

    public $timestamps = false;

    protected $table = 'factura_copias';

    /**
     * Vacío a propósito: la escribe el motor con `forceCreate`.
     *
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'factura'     => 'array',
            'renglones'   => 'array',
            'guardada_en' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Factura, $this>
     */
    public function deLaFactura(): BelongsTo
    {
        return $this->belongsTo(Factura::class, 'factura_id');
    }
}
