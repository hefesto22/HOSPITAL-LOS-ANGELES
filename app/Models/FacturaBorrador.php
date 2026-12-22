<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToSede;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una factura que todavía no existe: sin número, sin CAI (ADR-0010).
 *
 * Guarda lo que se tecleó y nada más. No toca la cuenta, el kardex ni la
 * factura anterior hasta que se emite, y al emitirse se borra.
 *
 * Sin historial a propósito: guardar pisa lo de antes, y no se anota
 * quién ni cuándo. No es un documento fiscal. Con `factura_id`, corrige
 * esa factura: al emitir, la vieja se anula y sale una nueva.
 *
 * @property int $id
 * @property int $sede_id
 * @property int $cuenta_id
 * @property int|null $factura_id
 * @property array<string, mixed>|null $datos
 * @property numeric-string|null $total
 */
class FacturaBorrador extends Model
{
    use BelongsToSede;

    public $timestamps = false;

    protected $table = 'factura_borradores';

    /** @var list<string> */
    protected $fillable = ['sede_id', 'cuenta_id', 'factura_id', 'datos', 'total'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'datos' => 'array',
            'total' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Cuenta, $this>
     */
    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    /**
     * La factura que este borrador corrige, si corrige una.
     *
     * @return BelongsTo<Factura, $this>
     */
    public function factura(): BelongsTo
    {
        return $this->belongsTo(Factura::class);
    }
}
