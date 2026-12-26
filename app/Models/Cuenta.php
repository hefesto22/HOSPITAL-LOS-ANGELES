<?php

declare(strict_types=1);

namespace App\Models;

use App\Domain\Enums\EstadoAbono;
use App\Domain\Enums\EstadoCargo;
use App\Domain\Enums\EstadoCuenta;
use App\Domain\Enums\MotivoDeAnulacionDeCuenta;
use App\Domain\Enums\NumeroDelSeguro;
use App\Domain\Enums\PoliticaCargo;
use App\Domain\Enums\TipoDeMovimiento;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\RenglonDeCuenta;
use App\Models\Concerns\BelongsToSede;
use App\Support\NormalizadorDeTexto;
use App\Traits\HasAuditFields;
use Carbon\CarbonInterface;
use Database\Factories\CuentaFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ColeccionDeModelos;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * La cuenta viva del paciente (§8.6.3).
 *
 * Los totales de esta fila son materializados y se escriben en la misma
 * transacción que cada cargo. `recalcular()` existe para el test que los
 * verifica contra los cargos uno por uno — si algún día no coinciden,
 * eso es un defecto y hay que verlo, no taparlo.
 *
 * @property int $id
 * @property int $sede_id
 * @property int $encuentro_id
 * @property string $numero
 * @property int $convenio_id
 * @property string|null $numero_poliza
 * @property NumeroDelSeguro $numero_poliza_tipo
 * @property string|null $numero_autorizacion
 * @property numeric-string|null $cobertura_autorizada
 * @property numeric-string|null $monto_autorizado
 * @property bool $autorizado_hasta_el_total
 * @property CarbonInterface|null $autorizacion_en
 * @property int|null $autorizacion_por
 * @property int|null $responsable_persona_id
 * @property EstadoCuenta $estado
 * @property CarbonInterface $abierta_en
 * @property CarbonInterface|null $congelada_en
 * @property CarbonInterface|null $cerrada_en
 * @property int|null $cerrada_por
 * @property CarbonInterface|null $anulada_en
 * @property int|null $anulada_por
 * @property MotivoDeAnulacionDeCuenta|null $tipo_anulacion
 * @property string|null $motivo_anulacion
 * @property numeric-string|null $total_al_anular
 * @property string|null $motivo_apertura
 * @property int|null $cuenta_anterior_id
 * @property numeric-string $total_bruto
 * @property numeric-string $total_descuento
 * @property numeric-string $total_exento
 * @property numeric-string $total_gravado
 * @property numeric-string $total_isv
 * @property numeric-string $total
 * @property numeric-string $total_paciente
 * @property numeric-string $total_aseguradora
 * @property int $lineas
 * @property numeric-string|null $descuento_hospital
 * @property string|null $motivo_descuento_hospital
 * @property int|null $descuento_hospital_por
 * @property CarbonInterface|null $descuento_hospital_en
 * @property numeric-string|null $descuento_servicios
 * @property numeric-string|null $descuento_servicios_monto
 * @property string|null $motivo_descuento_servicios
 * @property int|null $descuento_servicios_por
 * @property CarbonInterface|null $descuento_servicios_en
 * @property numeric-string|null $descuento_honorarios
 * @property numeric-string|null $descuento_honorarios_monto
 * @property string|null $motivo_descuento_honorarios
 * @property int|null $descuento_honorarios_por
 * @property CarbonInterface|null $descuento_honorarios_en
 */
class Cuenta extends Model
{
    use BelongsToSede;
    use HasAuditFields;

    /** @use HasFactory<CuentaFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'sede_id',
        'encuentro_id',
        'numero',
        'convenio_id',
        'numero_poliza',
        'numero_poliza_tipo',
        'numero_autorizacion',
        'cobertura_autorizada',
        'monto_autorizado',
        'autorizacion_en',
        'autorizacion_por',
        'responsable_persona_id',
        'estado',
        'abierta_en',
        'motivo_apertura',
        'cuenta_anterior_id',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'estado'                    => EstadoCuenta::class,
            'numero_poliza_tipo'        => NumeroDelSeguro::class,
            'abierta_en'                => 'datetime',
            'autorizacion_en'           => 'datetime',
            'autorizado_hasta_el_total' => 'boolean',
            'congelada_en'              => 'datetime',
            'cerrada_en'                => 'datetime',
            'anulada_en'                => 'datetime',
            'anulada_por'               => 'integer',
            'tipo_anulacion'            => MotivoDeAnulacionDeCuenta::class,
            'cerrada_por'               => 'integer',
            'lineas'                    => 'integer',

            'descuento_hospital_en'  => 'datetime',
            'descuento_hospital_por' => 'integer',

            'descuento_servicios_en'  => 'datetime',
            'descuento_servicios_por' => 'integer',

            'descuento_honorarios_en'  => 'datetime',
            'descuento_honorarios_por' => 'integer',
        ];
    }

    // ── Relaciones ────────────────────────────────────────────────────

    /**
     * @return BelongsTo<Encuentro, $this>
     */
    public function encuentro(): BelongsTo
    {
        return $this->belongsTo(Encuentro::class);
    }

    /**
     * @return BelongsTo<Convenio, $this>
     */
    public function convenio(): BelongsTo
    {
        return $this->belongsTo(Convenio::class);
    }

    /**
     * @return BelongsTo<Persona, $this>
     */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'responsable_persona_id');
    }

    /**
     * @return HasMany<Cargo, $this>
     */
    public function cargos(): HasMany
    {
        return $this->hasMany(Cargo::class);
    }

    /**
     * La cuenta leída como documento: un renglón por producto, lo haya
     * entregado quien lo haya entregado.
     *
     * ─────────────────────────────────────────────────────────────────
     * POR QUÉ AGRUPADA Y NO CARGO POR CARGO
     * ─────────────────────────────────────────────────────────────────
     *
     * Enfermería entrega cuando toca, no una sola vez. Diez mililitros a
     * las ocho y cinco a las once son dos cargos —y así tienen que quedar,
     * cada uno con su movimiento de kardex y su lote— pero en la pantalla
     * son un solo renglón de quince.
     *
     * Y si el turno siguiente da veinte, el renglón pasa a treinta y cinco
     * (dirección, 7-dic-2026: «si lo agregan dos personas distintas crea
     * una nueva línea y eso no debe pasar; eso queda en la bitácora»).
     * Hasta ese día cada persona abría su renglón; quién dio qué se lee
     * ahora en la bitácora de la cuenta, que tiene cada entrega con su
     * hora y su nombre.
     *
     * ⚠️ En orden ALFABÉTICO (dirección, 7-dic-2026: «que se listen en
     * orden alfabético, en la lista y al imprimir»), igual que la factura
     * (`NormalizadorDeTexto::compararAlfabetico`). Dos renglones con el
     * mismo texto —el precio o el descuento cambiaron a mitad de la
     * cuenta— van por el PRIMER cargo de cada uno. Lo nuevo entra en su
     * letra y lo demás no se mueve.
     *
     * 🔴 Se muestran las líneas VIVAS. Rehacer una línea para aplicarle el
     * descuento deja tres filas que suman cero entre ellas; esto es el
     * documento que el paciente va a recibir, no el libro. El rastro
     * completo vive en «Cargos» y en la bitácora.
     *
     * 🔴 SIN TOPE (26-dic-2026). Leía los primeros 200 cargos: en una
     * hospitalización de 94 renglones lo nuevo se cobraba y no aparecía, y
     * lo agregaron varias veces creyendo que no entraba. Esto es el
     * documento de UNA cuenta; si algún día pesa, se pagina a la vista,
     * nunca se corta callado.
     *
     * @return Collection<int, RenglonDeCuenta>
     */
    public function renglonesVivos(): Collection
    {
        return $this->cargos()
            /*
             * `item:id,tipo` es para la ✕: cada área quita solo lo suyo
             * (`RenglonDeCuenta::esDeLosTipos()`), y preguntarlo renglón
             * por renglón sería una consulta por línea. Solo esas
             * columnas: lo que lea otra columna del ítem desde acá la
             * recibe nula sin error (§9.M6), así que se agrega a la lista.
             * `cobra_el_honorario` es para el ícono y el rótulo del
             * renglón: el turno de enfermería no se lee como de un médico.
             */
            ->with(['createdBy:id,name', 'item:id,tipo,cobra_el_honorario'])
            ->whereNotIn('estado', [
                EstadoCargo::Anulado->value,
                EstadoCargo::Anulacion->value,
                EstadoCargo::Trasladado->value,
            ])
            /*
             * Lo incluido en el paquete no se dibuja como renglón: ya se
             * ve en el desglose, con su check. Mostrarlo dos veces le
             * haría creer a la familia que se le está cobrando aparte
             * (ADR-0009).
             */
            ->where('politica_cargo', PoliticaCargo::Cobrable->value)
            ->orderBy('id')
            ->get()
            /*
             * La llave lleva el descuento POR UNIDAD y no el total: el
             * total es proporcional a la cantidad, así que dos entregas
             * del mismo producto con la misma tasa darían descuentos
             * distintos y no se agruparían nunca.
             */
            ->groupBy(fn (Cargo $cargo): string => implode('|', [
                $cargo->texto,
                $cargo->precio_unitario,
                /*
                 * La cobertura entra por la misma razón que el precio: si
                 * el convenio cubría 80 % cuando salieron los primeros 10
                 * ml y 60 % cuando salieron los otros 5, sumarlos daría un
                 * renglón cuyo reparto entre paciente y aseguradora no se
                 * puede leer de ninguna parte. El importe seguiría bien;
                 * lo que se perdería es poder explicarle al paciente por
                 * qué le toca lo que le toca.
                 */
                $cargo->cobertura_fraccion,
                Decimal::de($cargo->cantidad)->esCero()
                    ? '0'
                    : Decimal::de($cargo->descuento_legal)
                        ->sumar($cargo->descuento_comercial)
                        ->entre($cargo->cantidad)
                        ->redondeado(4),
            ]))
            ->map(fn (Collection $grupo): RenglonDeCuenta => RenglonDeCuenta::de($grupo))
            ->sort(fn (RenglonDeCuenta $uno, RenglonDeCuenta $otro): int => NormalizadorDeTexto::compararAlfabetico($uno->texto, $otro->texto)
                ?: $uno->entregas[0]->id <=> $otro->entregas[0]->id)
            ->values();
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * 🔴 LA BITÁCORA: TODO LO QUE ENTRÓ Y TODO LO QUE SE QUITÓ
     * ─────────────────────────────────────────────────────────────────
     *
     * `renglonesVivos()` es el DOCUMENTO —lo que el paciente va a recibir
     * impreso— y por eso esconde las anuladas y sus reversas: tres filas
     * que suman cero vuelven ilegible justo lo que hay que revisar.
     *
     * Esto es lo contrario, y hacía falta. En el cambio de turno la
     * pregunta no es «cuánto va la cuenta», es **qué pasó acá**: quién
     * cargó qué, a qué hora, qué se quitó, quién lo quitó y por qué. Con
     * solo las vivas, una línea que el turno anterior puso y alguien
     * quitó es una línea que nunca existió — y eso es exactamente lo que
     * nadie puede explicar después.
     *
     * No se construye nada: los cargos YA son el libro. Son append-only
     * (§9.0.3, ADR-0004), cada uno trae quién y cuándo, y cada anulación
     * asienta su reversa con `revierte_a_id` y su motivo. Lo único que
     * faltaba era mirarlos en orden.
     *
     * ⚠️ Orden por `registrado_en` —cuándo se tecleó— y no por
     * `ocurrido_en`. La bitácora cuenta lo que pasó CON EL SISTEMA; un
     * cargo tardío entra donde alguien lo entró, no donde dice que pasó.
     * El desempate por `id` mantiene estable el orden de los que caen en
     * el mismo instante.
     *
     * ⚠️ Devuelve una colección de Eloquent y no la de Support que usa
     * `renglonesVivos()`: acá no se agrupa nada, son las filas tal cual.
     * Declararla como la otra sería mentirle al analizador sobre lo que
     * sale de un `->get()`.
     *
     * @return ColeccionDeModelos<int, Cargo>
     */
    public function bitacora(int $tope = 300): ColeccionDeModelos
    {
        /** @var ColeccionDeModelos<int, Cargo> $movimientos */
        $movimientos = $this->cargos()
            ->with(['createdBy:id,name', 'item:id,codigo,nombre'])
            ->orderBy('registrado_en')
            ->orderBy('id')
            ->limit($tope)
            ->get();

        return $movimientos;
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * 🔴 LA CAJA TAMBIÉN VA AL LIBRO (11-oct-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Mauricio: «sigue diciendo que abonó cuando no hay registro de
     * ningún abono». El pie decía «Abonado − 26.95» y la bitácora solo
     * tenía cargos: el recibo que dejó «Cobrar ahora» al emitir existía,
     * pero en la cuenta no había dónde verlo, ni la factura que se emitió
     * y se anuló.
     *
     * Los recibos —vivos y anulados— y las facturas —emitidas y
     * anuladas—, en el orden en que pasaron. Cada anulación es su propio
     * renglón, con su motivo: lo que se deshizo se ve deshecho, no
     * desaparece.
     *
     * Además del texto armado (`texto`, `detalle`), cada renglón trae sus
     * piezas por separado —qué fue, quién, con qué, por qué— para que el
     * historial de la cuenta las pinte sin tener que desarmar una frase.
     *
     * @return list<array{cuando: CarbonInterface, texto: string, detalle: string, monto: string, muerto: bool, tachado: bool, tipo: TipoDeMovimiento, titulo: string, quien: string, medios: ?string, nota: ?string, motivo: ?string}>
     */
    public function bitacoraDeCaja(): array
    {
        $recibos = $this->abonos()->with('medios')->get();

        $facturas = Factura::query()
            ->where('cuenta_id', $this->id)
            ->orderBy('id')
            ->get(['id', 'numero', 'estado', 'emitida_en', 'anulada_en', 'anulada_por', 'motivo_anulacion', 'total', 'facturador']);

        /*
         * Los nombres en una sola consulta: quién recibió cada recibo y
         * quién anuló cada cosa. Por relación serían dos consultas por
         * renglón.
         */
        $ids = $recibos->pluck('recibido_por')
            ->merge($recibos->pluck('anulado_por'))
            ->merge($facturas->pluck('anulada_por'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        /** @var array<int, string> $nombres */
        $nombres = User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();

        $lineas = [];

        foreach ($recibos as $recibo) {
            $anulado = $recibo->estado === EstadoAbono::Anulado;

            $medios = $recibo->resumenDeMedios();

            $lineas[] = [
                'cuando'  => $recibo->recibido_en,
                'texto'   => 'Recibo '.$recibo->numero.' · '.$medios,
                'detalle' => ($nombres[$recibo->recibido_por] ?? 'Sistema')
                    .($recibo->nota === null ? '' : ' · '.$recibo->nota),
                'monto'   => 'L. '.number_format((float) $recibo->total, 2),
                'muerto'  => $anulado,
                'tachado' => $anulado,
                'tipo'    => TipoDeMovimiento::Cobro,
                'titulo'  => 'Recibo '.$recibo->numero,
                'quien'   => $nombres[$recibo->recibido_por] ?? 'Sistema',
                'medios'  => $medios === '' ? null : $medios,
                'nota'    => $recibo->nota,
                'motivo'  => null,
            ];

            if ($anulado && $recibo->anulado_en !== null) {
                $lineas[] = [
                    'cuando'  => $recibo->anulado_en,
                    'texto'   => 'Recibo '.$recibo->numero.' anulado',
                    'detalle' => ($nombres[(int) $recibo->anulado_por] ?? 'Sistema')
                        .' — «'.$recibo->motivo_anulacion.'»',
                    'monto'   => '− L. '.number_format((float) $recibo->total, 2),
                    'muerto'  => true,
                    'tachado' => false,
                    'tipo'    => TipoDeMovimiento::Anulo,
                    'titulo'  => 'Recibo '.$recibo->numero,
                    'quien'   => $nombres[(int) $recibo->anulado_por] ?? 'Sistema',
                    'medios'  => null,
                    'nota'    => null,
                    'motivo'  => $recibo->motivo_anulacion,
                ];
            }
        }

        foreach ($facturas as $factura) {
            $anulada = $factura->anulada_en !== null;

            $lineas[] = [
                'cuando'  => $factura->emitida_en,
                'texto'   => 'Factura '.$factura->numero.' emitida',
                'detalle' => $factura->facturador ?? 'Sistema',
                'monto'   => 'L. '.number_format((float) $factura->total, 2),
                'muerto'  => $anulada,
                'tachado' => $anulada,
                'tipo'    => TipoDeMovimiento::Facturo,
                'titulo'  => 'Factura '.$factura->numero,
                'quien'   => $factura->facturador ?? 'Sistema',
                'medios'  => null,
                'nota'    => null,
                'motivo'  => null,
            ];

            if ($factura->anulada_en !== null) {
                $lineas[] = [
                    'cuando'  => $factura->anulada_en,
                    'texto'   => 'Factura '.$factura->numero.' anulada',
                    'detalle' => ($nombres[(int) $factura->anulada_por] ?? 'Sistema')
                        .' — «'.$factura->motivo_anulacion.'»',
                    'monto'   => '',
                    'muerto'  => true,
                    'tachado' => false,
                    'tipo'    => TipoDeMovimiento::Anulo,
                    'titulo'  => 'Factura '.$factura->numero,
                    'quien'   => $nombres[(int) $factura->anulada_por] ?? 'Sistema',
                    'medios'  => null,
                    'nota'    => null,
                    'motivo'  => $factura->motivo_anulacion,
                ];
            }
        }

        usort($lineas, static fn (array $una, array $otra): int => $una['cuando'] <=> $otra['cuando']);

        return $lineas;
    }

    /**
     * ¿Hay más de una persona cargando en esta cuenta?
     *
     * Es lo que decide si el renglón dice quién lo entregó. Con una sola
     * persona el nombre se repite en cada línea y no informa nada; con dos
     * o más es el dato por el que se agrupa. Un rótulo que aparece solo
     * cuando dice algo se lee; uno que está siempre se vuelve decorado.
     */
    public function laCargaMasDeUno(): bool
    {
        return $this->cargos()
            ->whereNotIn('estado', [
                EstadoCargo::Anulado->value,
                EstadoCargo::Anulacion->value,
                EstadoCargo::Trasladado->value,
            ])
            ->distinct()
            ->count('created_by') > 1;
    }

    /**
     * Si el número del seguro de la cuenta es una póliza o un «No. de
     * serie» (el carné del Hospital Militar). Se lee con `getAttribute`:
     * una consulta con columnas nombradas que no la trae la deja en
     * `null` sin error (§9.M6), y ahí vale lo que dice casi siempre.
     */
    public function tipoDeNumeroDelSeguro(): NumeroDelSeguro
    {
        $tipo = $this->getAttribute('numero_poliza_tipo');

        return $tipo instanceof NumeroDelSeguro ? $tipo : NumeroDelSeguro::Poliza;
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function cuentaAnterior(): BelongsTo
    {
        return $this->belongsTo(self::class, 'cuenta_anterior_id');
    }

    // ── Consultas ─────────────────────────────────────────────────────

    /**
     * @param Builder<static> $consulta
     *
     * @return Builder<static>
     */
    public function scopeVivas(Builder $consulta): Builder
    {
        return $consulta->whereIn(
            $consulta->qualifyColumn('estado'),
            EstadoCuenta::valoresVivos(),
        );
    }

    // ── Montos ────────────────────────────────────────────────────────

    /**
     * ⚠️ SE LLAMA `saldo` PERO DEVUELVE EL TOTAL, y así lo usan la tabla
     * de cuentas, el infolist y el pie de la pantalla de cargos: en los
     * tres el rótulo dice TOTAL.
     *
     * Nació antes de que existieran los abonos, cuando total y saldo
     * eran el mismo número. Ya no lo son: lo que falta por cobrar es
     * `saldoPendiente()`, más abajo, que descuenta lo abonado.
     *
     * No se renombra hoy —son catorce llamadas repartidas en pantallas
     * que funcionan— pero el nombre correcto de esto es `total()`.
     */
    public function saldo(): Monto
    {
        return Monto::de($this->total);
    }

    public function saldoDelPaciente(): Monto
    {
        return Monto::de($this->total_paciente);
    }

    public function saldoDeLaAseguradora(): Monto
    {
        return Monto::de($this->total_aseguradora);
    }

    /**
     * Cuánto le queda al pagador antes de topar. `null` = sin tope.
     *
     * Se lee bajo el candado de la cuenta, dentro de la transacción del
     * cargo: es lo que permite que cada línea nazca ya dividida y que
     * ninguna tenga que corregirse al cerrar (§9.0.3).
     */
    public function disponibleDelTope(): ?Monto
    {
        $convenio = $this->convenio;

        if ($convenio->tope_por_evento === null) {
            return null;
        }

        $tope = Monto::de((string) $convenio->tope_por_evento);
        $usado = $this->saldoDeLaAseguradora();

        if ($usado->mayorQue($tope) || $usado->igualA($tope)) {
            return Monto::cero();
        }

        return $tope->restar($usado);
    }

    // ── Preguntas ─────────────────────────────────────────────────────

    public function admiteCargos(): bool
    {
        return $this->estado->admiteCargos();
    }

    public function estaViva(): bool
    {
        return $this->estado->estaViva();
    }

    /**
     * Los totales recalculados desde los cargos, uno por uno.
     *
     * NO se usa en el camino normal: existe para el test que compara la
     * materialización contra la realidad, y para el día que haya que
     * probar que una cuenta cuadra. Es la misma regla que el kardex —
     * saldo derivado verificable— aplicada al dinero (§8.7-1).
     *
     * @return array<string, numeric-string|int>
     */
    public function recalcular(): array
    {
        /*
         * 🔴 EL DINERO SUMA LAS REVERSAS; EL CONTEO NO.
         *
         * Un cargo anulado se queda en la tabla con sus importes intactos
         * y al lado nace su reversa con los mismos números en negativo:
         * los dos SE TIENEN que sumar para que el total dé bien, porque
         * se cancelan entre sí. Ese es el diseño y está bien.
         *
         * Pero contarlos como líneas es otra cosa. La tarjeta decía «8
         * ítems» sobre una cuenta con dos renglones, porque estaba
         * contando el original anulado, su reversa y el que lo reemplazó.
         * El paciente lleva DOS cosas, no ocho, y ese número es lo primero
         * que alguien mira para saber si la cuenta cuadra con la bolsa.
         *
         * `FILTER` es de Postgres y hace justo esto: sumar sobre todas
         * las filas y contar solo sobre algunas, en una sola pasada.
         */
        $vivos = sprintf(
            "COUNT(*) FILTER (WHERE estado NOT IN ('%s', '%s')) AS lineas",
            EstadoCargo::Anulado->value,
            EstadoCargo::Anulacion->value,
        );

        $suma = $this->cargos()
            ->where('estado', '<>', EstadoCargo::Trasladado->value)
            /*
             * ─────────────────────────────────────────────────────────
             * 🔴 SOLO SUMA LO COBRABLE (ADR-0009)
             * ─────────────────────────────────────────────────────────
             *
             * `IncluidoEnTarifa` sale de bodega, descuenta existencia y
             * congela su costo —todo eso sigue pasando— pero NO se le
             * cobra al paciente: ya está dentro del paquete
             * presupuestado. `GastoDelServicio` tampoco: se imputa al
             * centro de costo del área.
             *
             * Sin este filtro, el medicamento presupuestado se cobraba
             * DOS veces: una adentro del paquete y otra como renglón
             * propio. La política existía desde el ADR-0003 pero nada la
             * miraba al sumar.
             */
            ->where('politica_cargo', PoliticaCargo::Cobrable->value)
            ->selectRaw(
                'COALESCE(SUM(bruto), 0) AS bruto,
                 COALESCE(SUM(descuento_legal + descuento_comercial), 0) AS descuento,
                 COALESCE(SUM(base_exenta), 0) AS exento,
                 COALESCE(SUM(base_gravada), 0) AS gravado,
                 COALESCE(SUM(isv), 0) AS isv,
                 COALESCE(SUM(total), 0) AS total,
                 COALESCE(SUM(porcion_paciente), 0) AS paciente,
                 COALESCE(SUM(porcion_aseguradora), 0) AS aseguradora,
                 COALESCE(SUM(total) FILTER (WHERE elegible = false), 0) AS no_cubierto,
                 '.$vivos
            )
            ->first();

        if ($suma === null) {
            return [
                'total_bruto'    => '0.00', 'total_descuento' => '0.00', 'total_exento' => '0.00',
                'total_gravado'  => '0.00', 'total_isv' => '0.00', 'total' => '0.00',
                'total_paciente' => '0.00', 'total_aseguradora' => '0.00', 'lineas' => 0,
            ];
        }

        $total = Monto::de((string) $suma->getAttribute('total'));

        $noCubierto = $suma->getAttribute('no_cubierto');

        $reparto = $this->repartir(
            $total,
            Monto::de((string) $suma->getAttribute('aseguradora')),

            /* Escrito a mano al editar la factura: vale hasta el total (24-dic-2026). */
            $this->autorizado_hasta_el_total
                ? $total
                : self::loQueSePuedeCubrir($total, is_numeric($noCubierto) ? (string) $noCubierto : '0'),
        );

        return [
            'total_bruto'       => Monto::de((string) $suma->getAttribute('bruto'))->valor(),
            'total_descuento'   => Monto::de((string) $suma->getAttribute('descuento'))->valor(),
            'total_exento'      => Monto::de((string) $suma->getAttribute('exento'))->valor(),
            'total_gravado'     => Monto::de((string) $suma->getAttribute('gravado'))->valor(),
            'total_isv'         => Monto::de((string) $suma->getAttribute('isv'))->valor(),
            'total'             => $total->valor(),
            'total_paciente'    => $reparto['paciente']->valor(),
            'total_aseguradora' => $reparto['aseguradora']->valor(),
            'lineas'            => (int) $suma->getAttribute('lineas'),
        ];
    }

    /**
     * Cómo se reparte el total entre el paciente y el seguro.
     *
     * ─────────────────────────────────────────────────────────────────
     * LA AUTORIZACIÓN MANDA SOBRE LO QUE SUMARON LOS CARGOS
     * ─────────────────────────────────────────────────────────────────
     *
     * Mientras la cuenta se carga, cada cargo se parte con la cobertura
     * general del convenio: es lo único que se sabe en ese momento. La
     * autorización llega después —el Hospital Militar aprueba L 5,000 de
     * los L 10,000, PALIG dice «de esto solo cubro el 30 %»— y entonces
     * el reparto de los cargos deja de describir la realidad.
     *
     * 🔴 Los cargos NO se corrigen: cada uno guarda lo que se calculó el
     * día que ocurrió, y el trigger `cargos_append_only` lo impide a
     * propósito. Lo que la autorización cambia no es ningún asiento —el
     * total es el mismo— sino a quién se le cobra. Eso vive en la cuenta.
     *
     * ⚠️ El monto autorizado se RECORTA a lo que el seguro puede cubrir:
     * si aprobó L 5,000 y la cuenta terminó en L 3,000, cubre 3,000 y no
     * queda un paciente con saldo a favor de 2,000 que nadie le debe.
     *
     * 🔴 LO QUE EL SEGURO NO CUBRE LO PAGA EL PACIENTE (Mauricio,
     * 6-dic-2026). El porcentaje o el monto autorizado se aplican solo
     * sobre los renglones que el seguro cubre; los que no están en su
     * base —o la póliza excluye— van enteros al paciente, aunque se
     * escriba «cubre 100 %». Hasta el 6-dic el 100 % escrito cubría la
     * cuenta entera (decisión del 6-nov-2026, que esta reemplaza).
     *
     * La excepción es editar una factura: ahí lo que se escribe en «pone»
     * manda, hasta el total (`autorizado_hasta_el_total`, 24-dic-2026).
     *
     * @return array{paciente: Monto, aseguradora: Monto}
     */
    private function repartir(Monto $total, Monto $segunLosCargos, Monto $cubrible): array
    {
        $aseguradora = $this->loQueAutorizoElSeguro($cubrible) ?? $segunLosCargos;

        if ($aseguradora->mayorQue($cubrible)) {
            $aseguradora = $cubrible;
        }

        return [
            /* El residuo del redondeo cae del lado del paciente, igual que en el cargo. */
            'paciente'    => $total->restar($aseguradora),
            'aseguradora' => $aseguradora,
        ];
    }

    /**
     * Lo que el seguro autorizó para esta cuenta, o nulo cuando nadie lo
     * anotó y manda lo que sumaron los cargos.
     */
    private function loQueAutorizoElSeguro(Monto $total): ?Monto
    {
        return self::loQueCubre(
            $total,
            $this->cobertura_autorizada !== null ? Decimal::de($this->cobertura_autorizada) : null,
            $this->monto_autorizado !== null ? Monto::de($this->monto_autorizado) : null,
        );
    }

    /**
     * Cómo quedaría el reparto con una autorización que TODAVÍA no se
     * anotó: es lo que mira quien va a emitir mientras escribe lo que
     * autorizó el seguro (13-oct-2026).
     *
     * 🔴 La misma cuenta que `recalcular()`, no una parecida. La pantalla
     * le dice a la cajera «cobrale L 69.25» y el emisor después exige
     * exactamente lo que dejó la autorización anotada: si las dos cuentas
     * redondearan distinto, el botón pediría un número y el emisor otro,
     * y la factura no saldría por un centavo. Por eso el porcentaje se
     * lleva a cuatro decimales y el monto a dos ANTES de multiplicar,
     * igual que los guarda `RegistradorDeAutorizacion`.
     *
     * Con los dos nulos manda lo que sumaron los cargos, como en la
     * cuenta sin autorización.
     *
     * `$adentro`: lo que el seguro no cubre de una cotización que entró en
     * un solo renglón (`ProyectorDeLaCotizacion::loQueNoCubreAdentroDe()`).
     * El porcentaje no cae sobre eso, igual que en una cuenta sin
     * cotización; el monto escrito sí llega hasta el renglón entero, que
     * es como aprueba una cirugía el Militar (24-dic-2026).
     *
     * @return array{paciente: Monto, aseguradora: Monto}
     */
    public function repartoConLaAutorizacion(?Decimal $fraccion, ?Monto $monto, ?Monto $adentro = null): array
    {
        $total = Monto::de($this->total);
        $cubrible = self::loQueSePuedeCubrir($total, $this->totalQueElSeguroNoCubre()->valor());

        if ($fraccion instanceof Decimal && ! $monto instanceof Monto && $adentro instanceof Monto) {
            $cubrible = self::loQueSePuedeCubrir($cubrible, $adentro->valor());
        }

        $aseguradora = self::loQueCubre(
            $cubrible,
            $fraccion instanceof Decimal ? Decimal::de($fraccion->redondeado(4)) : null,
            $monto instanceof Monto ? Monto::de($monto->valor()) : null,
        ) ?? $this->saldoDeLaAseguradora();

        if ($aseguradora->mayorQue($cubrible)) {
            $aseguradora = $cubrible;
        }

        return [
            'paciente'    => $total->restar($aseguradora),
            'aseguradora' => $aseguradora,
        ];
    }

    /**
     * Lo que pone el seguro sobre `$total` con una autorización dada.
     * El monto manda sobre el porcentaje: la base no deja guardar los dos.
     */
    private static function loQueCubre(Monto $total, ?Decimal $fraccion, ?Monto $monto): ?Monto
    {
        if ($monto instanceof Monto) {
            return $monto;
        }

        if ($fraccion instanceof Decimal) {
            return Monto::de($total->cantidad()->por($fraccion)->redondeado(2));
        }

        return null;
    }

    /**
     * Sobre cuánto se aplica lo que autorizó el seguro: el total menos lo
     * que el seguro no cubre (6-dic-2026). Nunca menos de cero ni más que
     * el total.
     */
    private static function loQueSePuedeCubrir(Monto $total, string $noCubierto): Monto
    {
        $afuera = Decimal::de($noCubierto);

        if ($afuera->esNegativo() || $afuera->esCero()) {
            return $total;
        }

        if ($afuera->mayorQue($total->cantidad())) {
            return Monto::cero();
        }

        return Monto::de($total->cantidad()->restar($afuera)->redondeado(2));
    }

    /**
     * Lo que el seguro NO cubre en esta cuenta: la suma de los renglones
     * cobrables que no están en su base o que la póliza excluye. Lo paga
     * el paciente entero (6-dic-2026).
     *
     * La misma suma que hace `recalcular()` —con las reversas, que se
     * cancelan con su original—, para que la pantalla y el reparto
     * guardado digan lo mismo al centavo.
     */
    public function totalQueElSeguroNoCubre(): Monto
    {
        $suma = $this->cargos()
            ->where('estado', '<>', EstadoCargo::Trasladado->value)
            ->where('politica_cargo', PoliticaCargo::Cobrable->value)
            ->where('elegible', false)
            ->sum('total');

        $suma = Decimal::de(is_numeric($suma) ? (string) $suma : '0');

        return $suma->esNegativo() ? Monto::cero() : Monto::de($suma->redondeado(2));
    }

    /**
     * ¿Alguien anotó lo que el seguro autorizó para esta cuenta?
     */
    public function tieneAutorizacionPropia(): bool
    {
        return $this->monto_autorizado !== null || $this->cobertura_autorizada !== null;
    }

    /**
     * ¿Hay renglones vivos que el seguro NO cubre según sus reglas —no
     * están en su base, o la póliza los excluye—?
     *
     * Con alguno, «cubre 100 %» escrito al facturar no es lo que dicen los
     * renglones, y se anota como autorización (Mauricio, 6-nov-2026).
     */
    public function tieneRenglonesQueElSeguroNoCubre(): bool
    {
        return $this->cargos()
            ->whereNotIn('estado', [
                EstadoCargo::Anulado->value,
                EstadoCargo::Anulacion->value,
                EstadoCargo::Trasladado->value,
            ])
            ->where('politica_cargo', PoliticaCargo::Cobrable->value)
            ->where('elegible', false)
            ->where('total', '>', 0)
            ->exists();
    }

    // ── La plata que ya entró ─────────────────────────────────────────

    /**
     * @return HasMany<Abono, $this>
     */
    public function abonos(): HasMany
    {
        return $this->hasMany(Abono::class)->orderBy('id');
    }

    /**
     * Lo que la familia ya dejó: la suma de los abonos vivos.
     *
     * 🔴 DERIVADO, NUNCA UNA COLUMNA. Un `total_abonado` que alguien va
     * incrementando es el `UPDATE productos SET existencia` del §9.G1:
     * el día que un recibo se anule y el incremento no se deshaga, la
     * cuenta va a decir que el paciente pagó algo que no pagó — y eso se
     * descubre en la ventanilla, con la familia enfrente.
     */
    public function abonado(): Decimal
    {
        /** @var mixed $suma */
        $suma = $this->abonos()
            ->where('estado', EstadoAbono::Aplicado->value)
            ->sum('total');

        return is_numeric($suma) ? Decimal::de((string) $suma) : Decimal::cero();
    }

    /**
     * Lo que falta por cobrar.
     *
     * Se mide contra el TOTAL de la cuenta —decisión del negocio, la
     * misma del ADR-0008 con el presupuesto—: se le dice al cliente el
     * total y ya los seguros arreglan después qué paga cada quien. Lo
     * que le tocaría al paciente vive aparte, en `total_paciente`, y la
     * pantalla lo muestra al lado cuando hay aseguradora.
     *
     * ⚠️ Puede dar NEGATIVO, y está bien: es saldo a favor. Se recibe un
     * anticipo de L 20,000 el día del ingreso, cuando la cuenta todavía
     * no tiene un solo cargo. Recortarlo a cero escondería justo la
     * plata que hay que devolver al egreso.
     */
    public function saldoPendiente(): Decimal
    {
        return Decimal::de($this->total)->restar($this->abonado());
    }

    /**
     * Lo que el PACIENTE todavía debe de su bolsillo.
     *
     * ─────────────────────────────────────────────────────────────────
     * 🔴 ES LO QUE HAY QUE COBRAR ANTES DE FACTURAR, NO EL TOTAL
     * ─────────────────────────────────────────────────────────────────
     *
     * Una cuenta de L 10,000 con un seguro que cubre el 70 % le pide al
     * paciente L 3,000 y a la aseguradora L 7,000. Esos L 7,000 no los
     * va a dejar nadie en la ventanilla: llegan a treinta días, contra
     * la factura que todavía no se emitió. Medir el «ya pagó» contra el
     * total dejaba la cuenta trabada para siempre —había que cobrarle al
     * paciente los L 7,000 del seguro para poder facturar—.
     *
     * ⚠️ Los abonos se restan ENTEROS de la porción del paciente, y eso
     * es a propósito: en la ventanilla paga el paciente. El día que el
     * hospital reciba el cheque de la aseguradora, eso es un abono
     * contra la factura ya emitida, no contra la cuenta.
     *
     * Para el paciente de contado `total_paciente` ES el total, así que
     * esto y `saldoPendiente()` dan lo mismo y nada cambia.
     */
    public function saldoPendienteDelPaciente(): Decimal
    {
        return Decimal::de($this->total_paciente)->restar($this->abonado());
    }

    /**
     * ¿El paciente ya puso lo suyo? Es la condición para facturar: lo
     * del seguro queda como cuenta por cobrar.
     */
    public function elPacientePusoLoSuyo(): bool
    {
        $saldo = $this->saldoPendienteDelPaciente();

        return $saldo->esCero() || $saldo->esNegativo();
    }

    /**
     * ¿Ya está pagada? Es la condición que el bloque 7 va a mirar antes
     * de dejar emitir la factura.
     */
    public function estaSaldada(): bool
    {
        $saldo = $this->saldoPendiente();

        return $saldo->esCero() || $saldo->esNegativo();
    }

    /**
     * Lo que sobra cuando pagaron de más. Cero si no sobra nada.
     */
    public function saldoAFavor(): Decimal
    {
        $saldo = $this->saldoPendiente();

        return $saldo->esNegativo() ? Decimal::cero()->restar($saldo) : Decimal::cero();
    }

    public function etiqueta(): string
    {
        return $this->numero;
    }
}
