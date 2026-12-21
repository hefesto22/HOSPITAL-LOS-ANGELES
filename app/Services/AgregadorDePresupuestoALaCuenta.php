<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\EstadoCargo;
use App\Domain\Enums\EstadoCuenta;
use App\Domain\Enums\EstadoPresupuesto;
use App\Domain\Enums\PoliticaCargo;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\RubroDeDescuento;
use App\Domain\Enums\TipoEncuentro;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\PresupuestoException;
use App\Domain\ValueObjects\DatosDePaciente;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Domain\ValueObjects\Monto;
use App\Models\Cargo;
use App\Models\Cuenta;
use App\Models\Item;
use App\Models\Persona;
use App\Models\Presupuesto;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Pone el paquete presupuestado en la cuenta del paciente (ADR-0009).
 *
 * ─────────────────────────────────────────────────────────────────────
 * UN RENGLÓN: «APENDICECTOMIA · L 40,000»
 * ─────────────────────────────────────────────────────────────────────
 *
 * Eso es lo único que la familia ve como precio. El desglose de los
 * dieciocho renglones vive en el presupuesto y se marca solo a medida
 * que se consume.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 «EN TIEMPO REAL» SIGNIFICA REVERSA + NUEVO, NO UN UPDATE
 * ─────────────────────────────────────────────────────────────────────
 *
 * Cuando el presupuesto cambia —se agregó un renglón, se ajustó una
 * cantidad— el monto de la cuenta tiene que seguirlo. Pero **un cargo no
 * se edita**: un trigger de la base rechaza cualquier UPDATE que toque
 * un monto (§9.0.3, ADR-0004).
 *
 * Así que resincronizar es anular el cargo anterior y asentar uno nuevo.
 * La cuenta muestra el número correcto, y de paso queda escrito que el
 * paquete pasó de 40,000 a 46,500 y cuándo — que es exactamente lo que
 * alguien va a preguntar en el egreso.
 *
 * ⚠️ Es idempotente: si el monto no cambió, no toca nada. Sin esa
 * guarda, abrir la pantalla dejaría un par de cargos por cada visita.
 */
final class AgregadorDePresupuestoALaCuenta
{
    public const string CODIGO_DEL_PAQUETE = 'PKG-000';

    public function __construct(
        private readonly RegistradorDeCargo $cargos,
        private readonly AnuladorDeCargo $anulador,
        private readonly PoliticaDeDescuentoComercial $politicaDelHospital,
        private readonly AplicadorDeDescuentoDeLaCuenta $descuentos,
        private readonly RegistradorDePacientes $registrador,
        private readonly AbridorDeEncuentro $abridor,
        private readonly LeyDeLosRenglones $leyDeLosRenglones,
    ) {}

    /**
     * ─────────────────────────────────────────────────────────────────
     * LA COTIZACIÓN VA A LA CUENTA QUE SE ELIGE (Mauricio, 3-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * «Agregar a la cuenta» de una cotización que no tiene ingreso —la
     * que se hizo a nombre de alguien sin registrar, o la de un paciente
     * que todavía no estaba internado— pide la cuenta abierta del
     * paciente. El paciente se registra bien y la cuenta se abre donde
     * siempre (Pacientes, Cuentas abiertas: ahí está el buscador de
     * duplicados); acá solo se elige.
     *
     * Amarrar y asentar van en UNA transacción: si el cargo no entra, la
     * cotización no queda a nombre de un paciente sin estar en su cuenta.
     * Al amarrarla, el nombre escrito a mano se va: la cotización pasa a
     * ser del paciente (CHECK `presupuestos_paciente_o_nombre`).
     */
    public function agregarEn(Presupuesto $presupuesto, Cuenta $cuenta): ?Cargo
    {
        return DB::transaction(function () use ($presupuesto, $cuenta): ?Cargo {
            $cuenta = Cuenta::query()->whereKey($cuenta->id)->lockForUpdate()->firstOrFail();
            $presupuesto->refresh();

            if (! $presupuesto->estado->esEditable()) {
                throw PresupuestoException::yaNoSeToca($presupuesto->etiquetaDelEstado());
            }

            if ($cuenta->estado !== EstadoCuenta::Abierta) {
                throw PresupuestoException::laCuentaYaNoEstaAbierta($cuenta->numero);
            }

            if ($cuenta->sede_id !== $presupuesto->sede_id) {
                throw PresupuestoException::laCuentaEsDeOtraSede($cuenta->numero);
            }

            $ingreso = $cuenta->encuentro;

            if ($presupuesto->persona_id !== null && $presupuesto->persona_id !== $ingreso->persona_id) {
                throw PresupuestoException::laCuentaEsDeOtroPaciente(
                    $presupuesto->nombreDelCliente(),
                    $ingreso->persona->nombreCompleto(),
                );
            }

            $presupuesto->update([
                'expediente_id' => $ingreso->expediente_id,
                'persona_id'    => $ingreso->persona_id,
                'encuentro_id'  => $ingreso->id,
                'a_nombre_de'   => null,
            ]);

            return $this->sincronizar($presupuesto->refresh());
        });
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * SIN CUENTA ABIERTA: SE LA ABRE AHÍ MISMO (Mauricio, 3-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * «Si no está registrado debería poder registrarse de forma rápida
     * ahí». Dos casos, los dos en UNA transacción con el cargo: si algo
     * falla, no queda ni el paciente a medias, ni una cuenta vacía, ni la
     * cotización amarrada.
     *
     *   · `abrirCuentaYAgregar()`: el paciente ya está registrado y no
     *     tiene cuenta abierta. Se le abre el expediente en la sede si no
     *     lo tenía, y la cuenta con el pagador de la cotización —los
     *     precios se cotizaron con ese—; se cambia después en «Cuentas
     *     abiertas» sin perder lo cargado.
     *   · `registrarYAgregar()`: no está registrado. Pasa por el mismo
     *     `RegistradorDePacientes` que «Pacientes», con su detector de
     *     duplicados: si se parece a alguien, no se crea
     *     (`PosibleDuplicadoException`) y se elige el que ya existe.
     */
    public function abrirCuentaYAgregar(Presupuesto $presupuesto, Persona $persona, TipoEncuentro $tipo): ?Cargo
    {
        return DB::transaction(function () use ($presupuesto, $persona, $tipo): ?Cargo {
            $expediente = $this->registrador->abrirExpedienteEn($persona, $presupuesto->sede);

            $cuenta = $this->abridor->abrir(
                persona: $persona,
                expediente: $expediente,
                tipo: $tipo,
                convenio: $presupuesto->convenio,
                sede: $presupuesto->sede,
            );

            return $this->agregarEn($presupuesto, $cuenta);
        });
    }

    public function registrarYAgregar(Presupuesto $presupuesto, DatosDePaciente $datos, TipoEncuentro $tipo): ?Cargo
    {
        return DB::transaction(function () use ($presupuesto, $datos, $tipo): ?Cargo {
            $expediente = $this->registrador->registrar($datos, $presupuesto->sede);

            return $this->abrirCuentaYAgregar($presupuesto, $expediente->persona, $tipo);
        });
    }

    /**
     * La cuenta abierta del ingreso al que ya está amarrado el
     * presupuesto, o nulo: sin ella, «Agregar a la cuenta» pide elegir
     * una (`agregarEn()`).
     */
    public function cuentaAbiertaDelIngreso(Presupuesto $presupuesto): ?Cuenta
    {
        if ($presupuesto->encuentro_id === null) {
            return null;
        }

        return Cuenta::query()
            ->where('encuentro_id', $presupuesto->encuentro_id)
            ->where('estado', EstadoCuenta::Abierta->value)
            ->first();
    }

    /**
     * Agrega el paquete, o lo pone al día si el presupuesto cambió.
     *
     * Devuelve el cargo vigente del paquete, o `null` si el presupuesto
     * no tiene nada que cobrar todavía.
     */
    public function sincronizar(Presupuesto $presupuesto): ?Cargo
    {
        $cuenta = $this->cuentaAbiertaDe($presupuesto);
        $item = $this->itemDeCobro($presupuesto);
        $total = Decimal::de($presupuesto->total);
        $rebaja = $this->rebajaDelPaquete($presupuesto, $cuenta, $item, $total);
        $descuento = $rebaja['monto'];

        /*
         * La ley del paquete, renglón por renglón con su categoría
         * (21-dic-2026), con la edad del paciente HOY: es la fecha del
         * cargo que se asienta.
         */
        $ahora = now();
        $ley = $this->leyDeLosRenglones->de(
            $presupuesto,
            $cuenta->encuentro->persona->rangoDeEdadEn($ahora),
            $item->categoria_legal_descuento,
            $ahora,
        );

        return DB::transaction(function () use ($presupuesto, $cuenta, $item, $total, $descuento, $rebaja, $ahora, $ley): ?Cargo {
            $vigente = $this->cargoVigente($presupuesto);

            if ($total->esCero()) {
                if ($vigente instanceof Cargo) {
                    $this->anulador->anular($vigente, 'El presupuesto quedó sin renglones que cobrar.');
                    $this->reacomodarLosRepartos($cuenta);
                }

                return null;
            }

            /*
             * Idempotencia por monto Y por descuento: si ninguno cambió,
             * no se asienta nada. Es lo que permite llamar a esto cada
             * vez que se toca un renglón —o se entrega un medicamento—
             * sin llenar la bitácora de ruido.
             */
            if ($vigente instanceof Cargo && $this->estaAlDia($vigente, $total, $descuento)) {
                return $vigente;
            }

            if ($vigente instanceof Cargo) {
                $this->anulador->anular($vigente, $this->porQueSeRehace($vigente, $presupuesto, $total, $descuento));
            }

            $cargos = $this->cargos->registrar($cuenta, new LineaDeCargo(
                item: $item,
                cantidad: Decimal::de('1'),

                /*
                 * ⚠️ `cargo_claves.clave` es de tipo UUID: un texto
                 * cualquiera lo rechaza PostgreSQL, no Laravel.
                 *
                 * Se usa un UUID v5, que es DETERMINISTA: el mismo
                 * presupuesto con el mismo monto siempre produce la misma
                 * clave, y por eso reasentar dos veces el mismo total
                 * rebota como repetido. Con un `Str::uuid()` al azar cada
                 * llamada sería un hecho nuevo y la idempotencia no
                 * existiría.
                 *
                 * El monto va adentro a propósito: dos asientos del mismo
                 * presupuesto con montos distintos SON hechos distintos.
                 *
                 * 🔴 Y VA EL ID DEL CARGO QUE SE REEMPLAZA.
                 *
                 * Sin él, la clave describe un ESTADO y no un hecho, y el
                 * estado se repite: se entregan 8 pastillas —el descuento
                 * sube—, se deshace la entrega —el descuento vuelve a
                 * donde estaba— y la clave sería idéntica a una ya
                 * reclamada. El motor la reconocería como reintento y
                 * devolvería el cargo VIEJO, que a esa altura ya está
                 * anulado: la cuenta se quedaría sin el renglón del
                 * paquete y el paciente sin sus L 40,000.
                 *
                 * Con el id adentro cada reasiento es único, y un
                 * reintento del MISMO reasiento —la transacción se cayó y
                 * se vuelve a intentar— sigue dando la misma clave, que es
                 * justo lo que la idempotencia tiene que atajar.
                 *
                 * ⚠️ `->` y no `?->`: el `??` ya tiene semántica de
                 * `isset` y atrapa el nulo solo.
                 */
                claveIdempotencia: (string) Uuid::uuid5(
                    Uuid::NAMESPACE_OID,
                    "presupuesto:{$presupuesto->id}:".$total->redondeado(2)
                        .':'.$descuento->redondeado(2)
                        .':'.($vigente->id ?? 0),
                ),

                /*
                 * 🔴 EL DESCUENTO DE FARMACIA VIAJA EN LEMPIRAS, NO EN
                 * PORCENTAJE.
                 *
                 * El 10 % es de los MEDICAMENTOS, no de la cirugía. Ese
                 * mismo 10 % aplicado sobre los L 40,000 del paquete
                 * regalaría cuatro mil lempiras donde correspondían
                 * ciento cincuenta. Lo que se manda es el monto ya
                 * calculado sobre lo que salió de farmacia.
                 */
                descuentoComercial: $descuento->esCero() ? null : Monto::de($descuento->redondeado(2)),
                motivoDescuento: $descuento->esCero() ? null : $rebaja['motivo'],
                autorizadoPor: $descuento->esCero() ? null : $rebaja['quien'],
                ocurridoEn: $ahora,
                precioAcordado: Monto::de($total->redondeado(2)),
                referenciaAcordada: $presupuesto->numero,
                presupuestoId: $presupuesto->id,
                textoDelCargo: $presupuesto->titulo,

                /*
                 * Con rebaja de servicios u honorarios, el renglón sigue la
                 * regla del descuento de la cuenta (12-oct-2026) y no la de
                 * farmacia: la parte de farmacia ya viene topada acá
                 * (`descuentoDeFarmacia()`), y la de los rubros, por su
                 * porcentaje o su reparto.
                 */
                descuentoDeLaCuenta: $descuento->esCero() ? null : $rebaja['rubro'],
                leyPorRenglon: $ley,
            ));

            $cargo = $cargos->first();

            if (! $cargo instanceof Cargo) {
                throw new RuntimeException('El motor no devolvió el cargo del paquete.');
            }

            if ($presupuesto->estado === EstadoPresupuesto::Borrador) {
                $presupuesto->update([
                    'estado'     => EstadoPresupuesto::Agregado,
                    'emitido_en' => now(),
                    'vence_el'   => now()->addDays($this->diasDeVigencia($presupuesto))->toDateString(),
                ]);
            }

            $this->reacomodarLosRepartos($cuenta);

            return $cargo;
        });
    }

    /**
     * El cargo del paquete que está vivo: el que tiene el presupuesto y
     * NO tiene línea (los que tienen línea son consumos previstos).
     */
    public function cargoVigente(Presupuesto $presupuesto): ?Cargo
    {
        return Cargo::query()
            ->where('presupuesto_id', $presupuesto->id)
            ->whereNull('presupuesto_linea_id')
            ->whereIn('estado', [EstadoCargo::Pendiente->value, EstadoCargo::Facturado->value])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * ⚠️ Sin cuenta abierta no hay dónde poner el paquete, y el mensaje
     * tiene que decir qué hacer: abrirle la cuenta al paciente primero.
     */
    private function cuentaAbiertaDe(Presupuesto $presupuesto): Cuenta
    {
        if (! $presupuesto->esDeUnPaciente()) {
            throw PresupuestoException::sinPacienteParaLaCuenta($presupuesto->nombreDelCliente());
        }

        if ($presupuesto->encuentro_id === null) {
            throw new RuntimeException(
                'Este presupuesto no está amarrado a un ingreso. Primero hay que abrirle la cuenta al paciente y elegir el ingreso acá.'
            );
        }

        $cuenta = Cuenta::query()
            ->where('encuentro_id', $presupuesto->encuentro_id)
            ->where('estado', EstadoCuenta::Abierta->value)
            ->first();

        if (! $cuenta instanceof Cuenta) {
            throw new RuntimeException(
                'El paciente no tiene una cuenta abierta. Abrila desde «Cuentas abiertas» y volvé a intentarlo.'
            );
        }

        return $cuenta;
    }

    /**
     * El ítem con el que se asienta el cargo del paquete.
     *
     * ─────────────────────────────────────────────────────────────────
     * NADIE LO ELIGE Y NADIE LO VE
     * ─────────────────────────────────────────────────────────────────
     *
     * `cargos.item_id` es obligatorio, pero el paquete no ES un ítem del
     * catálogo: es lo que se acordó por una cirugía completa, y cada caso
     * cotiza distinto. Preguntarle a la cajera «¿con qué ítem se cobra?»
     * era fricción inventada por un detalle de la base.
     *
     * Así que existe UN ítem técnico, y lo que la familia lee en la
     * cuenta es el TÍTULO DEL PRESUPUESTO —«APENDICECTOMIA»—, que viaja
     * en `textoDelCargo` y queda congelado en el cargo.
     *
     * Nace exento a propósito: el paquete es servicio médico (Art. 15 de
     * la Ley del ISV) y lo gravado nunca entra en él (§8.6.1).
     *
     * Si el presupuesto SÍ declaró un ítem propio, ese manda: deja la
     * puerta abierta a cobrar el paquete con `HOS-028 CIRUGIA DE
     * APENDICE` cuando el hospital lo prefiera.
     */
    private function itemDeCobro(Presupuesto $presupuesto): Item
    {
        $item = $presupuesto->itemDeCobro;

        if ($item instanceof Item) {
            return $item;
        }

        return Item::firstOrCreate(
            ['codigo' => self::CODIGO_DEL_PAQUETE],
            [
                'nombre'                    => 'PAQUETE PRESUPUESTADO',
                'descripcion'               => 'Ítem técnico: el renglón de la cuenta lleva el título del presupuesto y su monto acordado (ADR-0009).',
                'tipo'                      => TipoItem::Paquete,
                'regimen_isv'               => RegimenIsv::Exento,
                'politica_cargo'            => PoliticaCargo::Cobrable,
                'categoria_legal_descuento' => CategoriaLegalDeDescuento::IntervencionQuirurgica,
                'se_almacena'               => false,
                'vigencia_desde'            => now()->toDateString(),
            ],
        );
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * TODO LO QUE SE LE REBAJA AL RENGLÓN DEL PAQUETE (12-oct-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Mauricio: «el descuento se maneja siempre de acá; en el presupuesto
     * solo se modifican los precios, pero el descuento se calcula acá». El
     * renglón de la cirugía lleva, sumadas:
     *
     *   · la rebaja de farmacia, sobre lo entregado (`descuentoDeFarmacia()`);
     *   · la de servicios y la de honorarios de la cuenta, sobre la parte
     *     del paquete que es de cada rubro
     *     (`AplicadorDeDescuentoDeLaCuenta::rebajaDelPaquete()`).
     *
     * Todo en lempiras y en un solo `descuento_comercial`, porque es un solo
     * renglón; el motivo dice de dónde sale cada parte. Nunca más que lo que
     * vale el renglón después de la ley.
     *
     * @return array{monto: Decimal, rubro: RubroDeDescuento|null, motivo: string|null, quien: int|null}
     */
    private function rebajaDelPaquete(Presupuesto $presupuesto, Cuenta $cuenta, Item $item, Decimal $bruto): array
    {
        $monto = $this->descuentoDeFarmacia($presupuesto, $cuenta, $item, $bruto);
        $motivos = [];
        $quien = null;
        $rubroDeLaCuenta = null;

        if (! $monto->esCero()) {
            $motivos[] = $this->motivoDelDescuento($cuenta);
            $quien = $cuenta->descuento_hospital_por;
        }

        foreach (RubroDeDescuento::cases() as $rubro) {
            $parte = $bruto->esCero() ? Decimal::cero() : $this->descuentos->rebajaDelPaquete($cuenta, $presupuesto, $rubro);

            if ($parte->esCero()) {
                continue;
            }

            $monto = $monto->sumar($parte);
            $rubroDeLaCuenta ??= $rubro;
            $quien ??= AplicadorDeDescuentoDeLaCuenta::quienLoDio($cuenta, $rubro);
            $motivos[] = 'En '.$rubro->enPlural().': '
                .(AplicadorDeDescuentoDeLaCuenta::motivoDe($cuenta, $rubro) ?? 'descuento de la cuenta');
        }

        $maximo = $this->loQueAguantaElPaquete($presupuesto, $bruto);

        if ($monto->mayorQue($maximo)) {
            $monto = $maximo;
        }

        return [
            'monto'  => Decimal::de($monto->redondeado(2)),
            'rubro'  => $rubroDeLaCuenta,
            'motivo' => $motivos === [] ? null : mb_substr(implode(' · ', $motivos), 0, 200),
            'quien'  => $quien,
        ];
    }

    /**
     * Hasta cuánto se le puede rebajar al renglón del paquete: lo que vale
     * después del descuento de ley que ya lleva. Sin renglón todavía, el
     * bruto entero.
     */
    private function loQueAguantaElPaquete(Presupuesto $presupuesto, Decimal $bruto): Decimal
    {
        $vigente = $this->cargoVigente($presupuesto);

        if (! $vigente instanceof Cargo || ! Decimal::de($vigente->bruto)->mayorQue('0')) {
            return $bruto;
        }

        $deLey = Decimal::de($vigente->descuento_legal)->entre($vigente->bruto);
        $aguanta = Decimal::de($bruto->restar($bruto->por($deLey))->redondeado(2));

        return $aguanta->esNegativo() ? Decimal::cero() : $aguanta;
    }

    /**
     * Con el descuento en lempiras, lo que le toca a cada renglón suelto
     * depende de lo que vale el paquete: si su porción cambió, se vuelven
     * a repartir. Solo las líneas —el paquete ya quedó—, y por eso no hay
     * vuelta en círculo con `AplicadorDeDescuentoDeLaCuenta::ponerAlDia()`.
     */
    private function reacomodarLosRepartos(Cuenta $cuenta): void
    {
        foreach (RubroDeDescuento::cases() as $rubro) {
            if (AplicadorDeDescuentoDeLaCuenta::montoDe($cuenta, $rubro) instanceof Decimal) {
                $this->descuentos->ponerAlDiaLasLineas($cuenta, $rubro);
            }
        }
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * 🔴 EL DESCUENTO DE FARMACIA TAMBIÉN ALCANZA AL PAQUETE
     * ─────────────────────────────────────────────────────────────────
     *
     * El hospital le da 10 % en medicamentos a esta cuenta. Afuera del
     * paquete eso se aplica solo: cada cargo de farmacia nace rebajado.
     * Adentro no había forma —los medicamentos van incluidos, sin
     * renglón propio— y el paciente con paquete terminaba sin el
     * beneficio que sí recibía el paciente sin paquete, por el mismo
     * medicamento y el mismo día.
     *
     * Acá se cierra: si el presupuesto tenía pastillas a L 10 y se
     * entregaron 150, el renglón de la apendicectomía baja L 150.
     *
     * ⚠️ Se recalcula desde CERO en cada sincronización, contra lo que
     * hay entregado en ese momento. Por eso alcanza también a lo que ya
     * se había despachado antes de que alguien pusiera el descuento: no
     * se acumula, se vuelve a calcular.
     *
     * ─────────────────────────────────────────────────────────────────
     * TOPADO POR LA MISMA POLÍTICA QUE EL MOSTRADOR
     * ─────────────────────────────────────────────────────────────────
     *
     * `CalculadoraDeCargo` verifica dos techos en cada cargo —el de la
     * ley y el de la dirección— y RECHAZA el que se pase. Si el monto
     * llegara sin topar, un paciente de cuarta edad —cuyo tope de
     * política es 0 %, porque el 40 % de ley ya es el techo— haría
     * fallar el asiento del paquete, y entonces una regla de facturación
     * estaría bloqueando una entrega de farmacia. Eso no pasa acá
     * (ADR-0008).
     *
     * Topar da el mismo resultado que la política quería: a quien no
     * puede recibir rebaja comercial no se le da, y nadie se entera por
     * un error rojo en la cara del paciente.
     *
     * ⚠️ El tope sale de la MISMA regla que usa la calculadora, con la
     * categoría del renglón del paquete: si el pagador no aplica el
     * Art. 30 (PALIG, 9-oct-2026), al adulto mayor se le suma lo que la
     * ley no le dio. Un tope más chico que el de la calculadora le
     * quitaría al paquete un descuento que el mismo paciente sí recibe
     * en los cargos sueltos de farmacia.
     */
    private function descuentoDeFarmacia(Presupuesto $presupuesto, Cuenta $cuenta, Item $paquete, Decimal $bruto): Decimal
    {
        $fraccion = $cuenta->descuento_hospital;

        if ($fraccion === null || $bruto->esCero()) {
            return Decimal::cero();
        }

        $acumulado = Decimal::de(
            $presupuesto->farmaciaEntregada()->por($fraccion)->redondeado(2)
        );

        /*
         * La ley es la del renglón (el paquete); la política, la de lo
         * que se rebaja (los medicamentos). Ver `topeEnLaCuenta()`.
         */
        $tope = $this->politicaDelHospital->topeEnLaCuenta(
            $cuenta,
            $paquete->categoria_legal_descuento,
            now(),
            CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico,
        );

        $maximo = Decimal::de($bruto->por($tope)->redondeado(2));

        return $acumulado->mayorQue($maximo) ? $maximo : $acumulado;
    }

    /**
     * ¿El renglón del paquete ya dice lo que tiene que decir?
     *
     * 🔴 SE COMPARA CONTRA `bruto`, NO CONTRA `total`.
     *
     * `total` es lo que queda DESPUÉS de los descuentos. Un paciente de
     * tercera edad recibe el 25 % de ley por intervención quirúrgica, así
     * que su paquete de L 40,000 tiene un total de L 30,000 — y comparar
     * ese total contra los 40,000 del presupuesto daba siempre distinto:
     * cada vez que alguien abría la pantalla, el paquete se anulaba y se
     * volvía a asentar. Una cuenta que se rehace sola es una cuenta que
     * nadie puede auditar.
     *
     * `bruto` es el monto acordado antes de rebajas: ese es el que tiene
     * que coincidir con el presupuesto. El descuento se compara aparte.
     */
    private function estaAlDia(Cargo $vigente, Decimal $total, Decimal $descuento): bool
    {
        return Decimal::de($vigente->bruto)->igualA($total->redondeado(2))
            && Decimal::de($vigente->descuento_comercial)->igualA($descuento->redondeado(2));
    }

    /**
     * Por qué se rehace, en la bitácora. Son dos hechos distintos y el
     * que lea la cuenta en el egreso necesita saber cuál fue.
     */
    private function porQueSeRehace(Cargo $vigente, Presupuesto $presupuesto, Decimal $total, Decimal $descuento): string
    {
        if (! Decimal::de($vigente->bruto)->igualA($total->redondeado(2))) {
            return "El presupuesto {$presupuesto->numero} cambió de monto y se vuelve a asentar.";
        }

        return "Cambió el descuento del paquete {$presupuesto->numero}: "
            ."de L {$vigente->descuento_comercial} a L {$descuento->redondeado(2)}.";
    }

    /**
     * El motivo que queda escrito en el cargo. Lleva el de la cuenta si
     * lo hay —«Cliente frecuente»— más de dónde salió el número, porque
     * un descuento en el renglón de una cirugía es lo primero que alguien
     * va a preguntar de dónde vino.
     *
     * Se recorta a los 200 caracteres de la columna.
     */
    private function motivoDelDescuento(Cuenta $cuenta): string
    {
        $suyo = $cuenta->motivo_descuento_hospital;
        $texto = ($suyo === null || trim($suyo) === '' ? 'Descuento del hospital' : trim($suyo))
            .' · sobre lo entregado de farmacia dentro del paquete';

        return mb_substr($texto, 0, 200);
    }

    private function diasDeVigencia(Presupuesto $presupuesto): int
    {
        $dias = $presupuesto->plantilla?->dias_vigencia;

        if (is_int($dias) && $dias > 0) {
            return $dias;
        }

        $porDefecto = config('sihla.presupuesto.dias_vigencia_por_defecto');

        return is_int($porDefecto) && $porDefecto > 0 ? $porDefecto : 15;
    }
}
