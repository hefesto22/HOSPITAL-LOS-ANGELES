<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToSede;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una corrección de una factura emitida: quién, cuándo, por qué, y la
 * factura entera antes y después (ADR-0010).
 *
 * La escribe `EditorDeFactura` y nadie más. El trigger
 * `factura_ediciones_fijas` no deja modificarla ni borrarla, y el de
 * `facturas` no deja cambiar la factura si esta fila no existe.
 *
 * Sin `timestamps`: `editada_en` es la única fecha que importa y no hay
 * un «actualizado».
 *
 * @property int $id
 * @property int $sede_id
 * @property int $factura_id
 * @property int $version
 * @property string $motivo
 * @property bool $papel_en_el_hospital
 * @property array{cabecera: array<string, string|null>, lineas: list<array<string, string|int|bool|null>>} $antes
 * @property array{cabecera: array<string, string|null>, lineas: list<array<string, string|int|bool|null>>} $despues
 * @property numeric-string $total_antes
 * @property numeric-string $total_despues
 * @property CarbonInterface $editada_en
 * @property int $editada_por
 */
class FacturaEdicion extends Model
{
    use BelongsToSede;

    public $timestamps = false;

    protected $table = 'factura_ediciones';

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
            'version'              => 'integer',
            'papel_en_el_hospital' => 'boolean',
            'antes'                => 'array',
            'despues'              => 'array',
            'editada_en'           => 'datetime',
            'editada_por'          => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Factura, $this>
     */
    public function factura(): BelongsTo
    {
        return $this->belongsTo(Factura::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function editadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'editada_por');
    }
}
