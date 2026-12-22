<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Enums\EstadoFactura;
use App\Domain\Enums\NumeroDelSeguro;
use App\Domain\Enums\TipoDocumentoDeVenta;
use App\Domain\Enums\TipoIdentificador;
use App\Domain\ValueObjects\Monto;
use App\Models\Concerns\BelongsToSede;
use App\Traits\HasAuditFields;
use Carbon\CarbonInterface;
use Database\Factories\FacturaFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * El documento fiscal emitido. Todo lo suyo está congelado.
 *
 * 🔴 NINGÚN GETTER DE ESTA CLASE LEE POR RELACIÓN PARA IMPRIMIR. El
 * nombre del cliente, el CAI y los montos salen de las columnas de esta
 * fila, no del paciente ni del rango ni de la cuenta: una factura de
 * hace ocho meses tiene que reimprimirse idéntica.
 *
 * @property int $id
 * @property int $sede_id
 * @property TipoDocumentoDeVenta $tipo
 * @property EstadoFactura $estado
 * @property string $numero
 * @property int $correlativo
 * @property int $rango_cai_id
 * @property string $cai
 * @property CarbonInterface $fecha_limite_emision
 * @property int $cuenta_id
 * @property int|null $encuentro_id
 * @property int|null $persona_id
 * @property int|null $convenio_id
 * @property string $cliente_nombre
 * @property string|null $cliente_documento
 * @property TipoIdentificador|null $cliente_documento_tipo
 * @property string|null $cliente_direccion
 * @property string|null $cliente_telefono
 * @property string|null $cliente_codigo
 * @property string|null $cliente_orden_exenta
 * @property string|null $cliente_constancia_exonerado
 * @property string|null $cliente_registro_sag
 * @property string|null $paciente_nombre
 * @property string|null $paciente_documento
 * @property TipoIdentificador|null $paciente_documento_tipo
 * @property string|null $paciente_poliza
 * @property NumeroDelSeguro $paciente_poliza_tipo
 * @property CarbonInterface $emitida_en
 * @property CarbonInterface $fecha_operacion
 * @property CarbonInterface|null $vence_el
 * @property string|null $terminos
 * @property string|null $facturador
 * @property numeric-string $bruto
 * @property numeric-string $descuento_legal
 * @property numeric-string $descuento_comercial
 * @property numeric-string $exonerado
 * @property numeric-string $exento
 * @property numeric-string $gravado
 * @property numeric-string $gravado_15
 * @property numeric-string $gravado_18
 * @property numeric-string $isv
 * @property numeric-string $isv_15
 * @property numeric-string $isv_18
 * @property numeric-string $total
 * @property numeric-string $a_cargo_del_seguro
 * @property int $lineas
 * @property bool $paquetes_desglosados
 * @property string|null $nota
 * @property string|null $comentarios
 * @property CarbonInterface|null $anulada_en
 * @property int|null $anulada_por
 * @property string|null $motivo_anulacion
 */
class Factura extends Model
{
    use BelongsToSede;
    use HasAuditFields;

    /** @use HasFactory<FacturaFactory> */
    use HasFactory;

    protected $table = 'facturas';

    /** @var list<string> */
    protected $fillable = [
        'sede_id', 'tipo', 'estado', 'numero', 'correlativo', 'rango_cai_id',
        'cai', 'fecha_limite_emision', 'cuenta_id', 'encuentro_id', 'persona_id', 'convenio_id',
        'cliente_nombre', 'cliente_documento', 'cliente_documento_tipo', 'cliente_direccion', 'cliente_telefono',
        'cliente_codigo', 'cliente_orden_exenta', 'cliente_constancia_exonerado', 'cliente_registro_sag',
        'paciente_nombre', 'paciente_documento', 'paciente_documento_tipo', 'paciente_poliza', 'paciente_poliza_tipo',
        'emitida_en', 'fecha_operacion', 'vence_el', 'terminos', 'facturador',
        'bruto', 'descuento_legal', 'descuento_comercial',
        'exonerado', 'exento', 'gravado', 'gravado_15', 'gravado_18', 'isv', 'isv_15', 'isv_18', 'total', 'a_cargo_del_seguro',
        'lineas', 'paquetes_desglosados', 'nota', 'comentarios', 'anulada_en', 'anulada_por', 'motivo_anulacion',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tipo'                    => TipoDocumentoDeVenta::class,
            'cliente_documento_tipo'  => TipoIdentificador::class,
            'paciente_documento_tipo' => TipoIdentificador::class,
            'paciente_poliza_tipo'    => NumeroDelSeguro::class,
            'estado'                  => EstadoFactura::class,
            'fecha_limite_emision'    => 'date',
            'emitida_en'              => 'datetime',
            'fecha_operacion'         => 'date',
            'vence_el'                => 'date',
            'anulada_en'              => 'datetime',
            'correlativo'             => 'integer',
            'lineas'                  => 'integer',
            'paquetes_desglosados'    => 'boolean',
            'anulada_por'             => 'integer',
        ];
    }

    /**
     * @return HasMany<FacturaLinea, $this>
     */
    public function detalle(): HasMany
    {
        return $this->hasMany(FacturaLinea::class)->orderBy('orden');
    }

    /**
     * @return BelongsTo<Cuenta, $this>
     */
    public function cuenta(): BelongsTo
    {
        return $this->belongsTo(Cuenta::class);
    }

    /**
     * @return BelongsTo<RangoCai, $this>
     */
    public function rangoCai(): BelongsTo
    {
        return $this->belongsTo(RangoCai::class, 'rango_cai_id');
    }

    /**
     * Quién pagaba cuando se emitió: el convenio de la cuenta ese día.
     *
     * @return BelongsTo<Convenio, $this>
     */
    public function convenio(): BelongsTo
    {
        return $this->belongsTo(Convenio::class);
    }

    /**
     * @return BelongsTo<Persona, $this>
     */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function anuladaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulada_por');
    }

    /**
     * La primera factura de esta cuenta, si esta la reemplaza.
     *
     * El seguro pide la fecha en que salió el paciente, y al corregir una
     * factura la nueva se emite después (Mauricio, 22-dic-2026: «debe de
     * mantener esa misma fecha siempre»). La de EMISIÓN no se atrasa: es
     * la del día en que se tomó el número. La original se dice al lado, y
     * aunque se corrija tres veces sigue siendo la primera.
     *
     * No se guarda: sale de las anuladas, que no se borran ni se editan.
     */
    public function laOriginal(): ?self
    {
        return self::query()
            ->deTodasLasSedes()
            ->where('cuenta_id', $this->cuenta_id)
            ->where('tipo', $this->tipo->value)
            ->where('id', '<', $this->id)
            ->orderBy('id')
            ->first();
    }

    public function importe(): Monto
    {
        return Monto::de($this->total);
    }

    public function estaViva(): bool
    {
        return $this->estado->estaViva();
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * 🔴 HASTA CUÁNDO SE PUEDE ANULAR
     * ─────────────────────────────────────────────────────────────────
     *
     * El hospital declara el mes anterior el día 10. Todo lo emitido en
     * julio se puede anular hasta el 9 de agosto; el 10 se declara julio
     * y esas facturas quedan firmes.
     *
     * Se mide contra `fecha_operacion` —el día fiscal congelado al
     * emitir— y no contra `emitida_en`: son el mismo día salvo cuando el
     * servidor está en otro huso, y el que manda en la declaración es el
     * fiscal.
     *
     * ⚠️ Fin del día 9, no el mediodía: quien llama a las cuatro de la
     * tarde del 9 todavía está a tiempo.
     */
    public function limiteParaAnular(): CarbonInterface
    {
        $dia = (int) config('sihla.facturacion.dia_limite_anulacion', 9);

        return $this->fecha_operacion
            ->copy()
            ->startOfMonth()
            ->addMonth()
            ->setDay(max(1, $dia))
            ->endOfDay();
    }

    /**
     * ¿El período de esta factura ya se declaró?
     *
     * Es la pregunta de negocio; `sePuedeAnular()` es la misma al revés
     * y las dos existen porque las dos se leen en voz alta: «¿ya se
     * declaró?» en el mostrador, «¿se puede anular?» en el botón.
     */
    public function yaSeDeclaro(?CarbonInterface $hoy = null): bool
    {
        return ($hoy ?? now())->greaterThan($this->limiteParaAnular());
    }

    public function sePuedeAnular(?CarbonInterface $hoy = null): bool
    {
        return $this->estaViva() && ! $this->yaSeDeclaro($hoy);
    }

    /**
     * El mes al que pertenece, como se dice: «julio 2026».
     */
    public function periodoFiscal(): string
    {
        return $this->fecha_operacion->translatedFormat('F Y');
    }

    /**
     * ¿Se le vendió a «CONSUMIDOR FINAL»?
     *
     * Es lo primero que se mira en una revisión: arriba del umbral, esto
     * no puede ser cierto.
     */
    public function esConsumidorFinal(): bool
    {
        return $this->cliente_documento === null || trim($this->cliente_documento) === '';
    }

    /**
     * «RTN», «Identidad» o «Pasaporte» — lo que va rotulado en el papel.
     *
     * No todo cliente tiene RTN, y arriba del umbral igual hay que
     * identificarlo: imprimir «RTN» sobre un número de identidad sería
     * una mentira que dura hasta la primera revisión.
     */
    public function rotuloDelDocumento(): string
    {
        return match ($this->cliente_documento_tipo) {
            TipoIdentificador::Rtn       => 'RTN',
            TipoIdentificador::Dni       => 'Identidad',
            TipoIdentificador::Pasaporte => 'Pasaporte',
            default                      => 'RTN',
        };
    }

    /**
     * Cómo se rotula la identidad del paciente en el papel. «Identidad»
     * y no «DNI»: es como la conoce la gente y como la pide el seguro.
     */
    public function rotuloDelDocumentoDelPaciente(): string
    {
        $tipo = $this->paciente_documento_tipo;

        if ($tipo === TipoIdentificador::Dni) {
            return 'Identidad';
        }

        return $tipo instanceof TipoIdentificador ? $tipo->etiqueta() : 'Documento';
    }

    /**
     * Cómo se rotula el número del seguro junto al paciente: «Póliza» o
     * «No. de serie» (Mauricio, 3-dic-2026: el carné del Hospital Militar
     * trae serie, no póliza). Lo que se eligió al emitir, congelado.
     */
    public function rotuloDelNumeroDelSeguro(): string
    {
        $tipo = $this->getAttribute('paciente_poliza_tipo');

        return ($tipo instanceof NumeroDelSeguro ? $tipo : NumeroDelSeguro::Poliza)->etiqueta();
    }

    /**
     * La identidad del paciente como se escribe a mano: 0801-1990-12345.
     */
    public function documentoDelPacienteImpreso(): ?string
    {
        $documento = $this->paciente_documento;
        $tipo = $this->paciente_documento_tipo;

        if ($documento === null || ! $tipo instanceof TipoIdentificador) {
            return $documento;
        }

        return $tipo->formatear($documento);
    }

    public function etiqueta(): string
    {
        return $this->numero;
    }
}
