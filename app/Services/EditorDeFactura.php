<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoFactura;
use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\RubroDeDescuento;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\CargoException;
use App\Domain\Exceptions\FacturaException;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\CorreccionDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\DescuentoEditado;
use App\Domain\ValueObjects\LineaCorregida;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Domain\ValueObjects\MedioDePago;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\RenglonDeCuenta;
use App\Domain\ValueObjects\ResultadoDeCorreccion;
use App\Models\Abono;
use App\Models\Cargo;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\FacturaCopia;
use App\Models\FacturaLinea;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\User;
use App\Support\CatalogoDelRol;
use App\Support\FormularioDeCorreccion;
use App\Support\PlazoDeEdicion;
use Illuminate\Database\Eloquent\Collection as ColeccionDeModelos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Editar una factura de seguro ya emitida (ADR-0010).
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 ES LA MISMA FACTURA: MISMO NÚMERO, MISMO CAI, MISMA FECHA
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio, 22-dic-2026: «se edita esa factura sin cambiar CAI ni número
 * de factura ni fecha, solo se editan los datos». No se anula, no sale
 * otra y no se consume un correlativo. Solo las de seguro: es el seguro
 * el que las pide corregidas a fin de mes.
 *
 * En una sola transacción:
 *
 *   1. Se guarda cómo estaba (`factura_copias`). Es interna: ninguna
 *      pantalla la muestra y no le pide nada a nadie. Sin ella la base no
 *      deja tocar los montos.
 *   2. La cuenta se abre, los cargos que cambiaron se anulan con su
 *      reversa y se asientan los corregidos (ADR-0004): existencia,
 *      honorarios y cuenta dicen lo mismo que el papel.
 *   3. Se cobra la diferencia del paciente, si la hay.
 *   4. La factura y sus renglones se escriben de nuevo, y la cuenta
 *      vuelve a quedar cerrada como estaba.
 *
 * Si algo falla no queda nada a medias.
 *
 * ⏳ Es temporal: cada operación exige `PlazoDeEdicion`.
 */
final class EditorDeFactura
{
    private const PORQUE = 'CORREGIDO AL EDITAR LA FACTURA';

    /** Lo que se escribe de nuevo en la factura, y por eso se copia antes. */
    private const LO_QUE_CAMBIA = [
        'cliente_nombre', 'cliente_documento', 'cliente_documento_tipo', 'cliente_direccion', 'cliente_telefono',
        'cliente_codigo', 'cliente_orden_exenta', 'cliente_constancia_exonerado', 'cliente_registro_sag', 'nota',
        'comentarios', 'bruto', 'descuento_legal', 'descuento_comercial', 'exonerado', 'exento', 'gravado',
        'gravado_15', 'gravado_18', 'isv', 'isv_15', 'isv_18', 'total', 'a_cargo_del_seguro', 'lineas',
        'paquetes_desglosados',
    ];

    public function __construct(
        private readonly EmisorDeFactura $emisor,
        private readonly AnuladorDeCargo $anulador,
        private readonly RegistradorDeCargo $registrador,
        private readonly RegistradorDeAutorizacion $autorizaciones,
        private readonly ReceptorDeAbono $caja,
        private readonly AplicadorDeDescuentoDeFarmacia $enFarmacia,
        private readonly AplicadorDeDescuentoDeLaCuenta $enLaCuenta,
    ) {}

    /**
     * Guarda la factura con lo tecleado.
     *
     * @param array<string, mixed> $datos
     *
     * @throws SihlaException
     */
    public function editar(
        Factura $factura,
        array $datos,
        User $quien,
        ?FormaDePago $cobrarCon = null,
        ?string $banco = null,
        ?string $referencia = null,
        ?Decimal $loQueSeDijo = null,
    ): ResultadoDeCorreccion {
        return DB::transaction(function () use ($factura, $datos, $quien, $cobrarCon, $banco, $referencia, $loQueSeDijo): ResultadoDeCorreccion {
            $listo = $this->preparar($factura, $datos, $quien);
            $cuenta = $listo['cuenta'];
            $saldo = $cuenta->saldoPendienteDelPaciente();
            $recibo = null;

            $falta = $this->loQueFalta($cuenta, $listo['cliente'], $listo['descuentos']);

            if ($falta instanceof SihlaException) {
                throw $falta;
            }

            if ($loQueSeDijo instanceof Decimal && $saldo->redondeado(2) !== $loQueSeDijo->redondeado(2)) {
                throw FacturaException::elSaldoCambio($saldo->redondeado(2));
            }

            if ($saldo->mayorQue('0')) {
                $recibo = $this->cobrar($listo['factura'], $cuenta, $saldo, $cobrarCon, $banco, $referencia, $quien);
                $cuenta->refresh();
            }

            $this->escribir($listo['factura'], $cuenta, $listo['cliente'], $listo['nota'], $quien);

            /* Como estaba: cerrada el mismo día y por la misma persona. */
            $cuenta->forceFill($listo['cierre'])->save();

            $guardada = $listo['factura']->refresh();

            return new ResultadoDeCorreccion(
                total: Decimal::de($guardada->total),
                aCargoDelSeguro: Decimal::de($guardada->a_cargo_del_seguro),
                saldoDelPaciente: $cuenta->refresh()->saldoPendienteDelPaciente(),
                recibo: $recibo,
                factura: $guardada,
            );
        });
    }

    /**
     * Cómo quedaría, sin tocar nada: hace el camino entero y lo deshace.
     *
     * @param array<string, mixed> $datos
     *
     * @throws SihlaException
     */
    public function calcular(Factura $factura, array $datos, User $quien): ResultadoDeCorreccion
    {
        DB::beginTransaction();

        try {
            $listo = $this->preparar($factura, $datos, $quien);

            $sumas = $this->emisor->sumar($this->emisor->cargosAFacturar($listo['cuenta']));

            return new ResultadoDeCorreccion(
                total: $sumas['total'],
                aCargoDelSeguro: $this->emisor->aCargoDelSeguro($listo['cuenta'], $sumas['total']),
                saldoDelPaciente: $listo['cuenta']->saldoPendienteDelPaciente(),
                sumas: $sumas,
                renglones: $listo['renglones'],
                falta: $this->loQueFalta($listo['cuenta'], $listo['cliente'], $listo['descuentos'])?->getMessage(),
                descuentos: self::aplicados($listo['cuenta']),
                deLey: $this->elDeLey($listo['cuenta']),
                maximos: $this->maximos($listo['cuenta'], $listo['descuentos']),
                yaPago: $listo['cuenta']->abonado(),
            );
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Los cargos que la factura cobra, en el orden en que se cargaron.
     *
     * @return ColeccionDeModelos<int, Cargo>
     *
     * @throws FacturaException
     */
    public function cargosDe(Factura $factura): ColeccionDeModelos
    {
        $detalle = $factura->detalle()->get();

        $cargos = Cargo::query()
            ->with(['item', 'presentacion', 'almacen', 'lote'])
            ->where('cuenta_id', $factura->cuenta_id)
            ->whereIn('id', $detalle->pluck('cargo_id')->filter()->unique()->values())
            ->orderBy('id')
            ->get();

        foreach ($detalle as $linea) {
            if (! $cargos->contains('id', $linea->cargo_id)) {
                throw FacturaException::unRenglonSinCargo($linea->descripcion);
            }
        }

        return $cargos;
    }

    /**
     * @throws FacturaException
     */
    public static function exigirQueSePuedaEditar(Factura $factura): void
    {
        PlazoDeEdicion::exigir();

        if (! $factura->esDeSeguro()) {
            throw FacturaException::soloSeEditanLasDeSeguro();
        }

        if ($factura->estado === EstadoFactura::Anulada) {
            throw FacturaException::laFacturaYaEstaAnulada($factura->numero);
        }

        if ($factura->yaSeDeclaro()) {
            throw FacturaException::elPeriodoYaSeDeclaro(
                $factura->numero,
                $factura->periodoFiscal(),
                $factura->limiteParaAnular()->format('d/m/Y'),
            );
        }
    }

    // ── Hasta tener la cuenta como tiene que quedar ───────────────────

    /**
     * @param array<string, mixed> $datos
     *
     * @return array{factura: Factura, cuenta: Cuenta, cierre: array<string, mixed>, cliente: ClienteDeFactura, nota: string|null, renglones: array<string, RenglonDeCuenta>, descuentos: array<string, DescuentoEditado>}
     *
     * @throws SihlaException
     */
    private function preparar(Factura $factura, array $datos, User $quien): array
    {
        $bloqueada = Factura::query()->whereKey($factura->id)->lockForUpdate()->firstOrFail();

        self::exigirQueSePuedaEditar($bloqueada);

        $correccion = FormularioDeCorreccion::leer($bloqueada, $datos);
        $cuenta = Cuenta::query()->whereKey($bloqueada->cuenta_id)->lockForUpdate()->firstOrFail();
        $cierre = [
            'estado'      => $cuenta->estado->value,
            'cerrada_en'  => $cuenta->cerrada_en,
            'cerrada_por' => $cuenta->cerrada_por,
        ];

        $this->emisor->devolverLaCuentaAComoEstaba($bloqueada);
        $cuenta->refresh();

        if (! $cuenta->estado->estaViva()) {
            throw FacturaException::laCuentaNoSeAbreParaEditar($cuenta->numero, $cuenta->estado->etiqueta());
        }

        $cargos = $this->emisor->cargosAFacturar($cuenta);
        $cargos->load(['item', 'presentacion', 'almacen', 'lote']);

        /* Dos personas editando la misma: la segunda vuelve a mirar antes de pisar. */
        $vistos = $correccion->cargosVistos;
        $hay = $cargos->modelKeys();
        sort($vistos);
        sort($hay);

        if ($vistos !== $hay) {
            throw FacturaException::cambioMientrasSeEditaba($bloqueada->numero);
        }

        $deMas = self::loQuePoniaDeMas($bloqueada, $cuenta);

        $renglones = $this->corregirLosCargos($bloqueada, $cuenta, $cargos, $correccion, $quien);

        $this->ponerLoDelSeguro($cuenta->refresh(), $correccion->cubreElSeguro, $deMas, $quien);

        $cuenta->refresh();

        return [
            'factura'    => $bloqueada,
            'cuenta'     => $cuenta,
            'cierre'     => $cierre,
            'cliente'    => $this->emisor->conElRtnDelPagador($cuenta, $correccion->cliente),
            'nota'       => $correccion->nota,
            'renglones'  => $renglones,
            'descuentos' => $correccion->descuentos,
        ];
    }

    /**
     * Si el seguro ponía todo, cuánto era de lo que no cubre: cero si puso
     * solo lo suyo, y lo que no cubría si se escribió que lo pagara
     * también. Nulo si había autorizado una parte.
     */
    private static function loQuePoniaDeMas(Factura $factura, Cuenta $cuenta): ?Decimal
    {
        $noCubre = $cuenta->totalQueElSeguroNoCubre()->cantidad();
        $pone = Decimal::de($factura->a_cargo_del_seguro)->redondeado(2);

        if ($cuenta->monto_autorizado === null || ! Decimal::de($pone)->mayorQue('0')) {
            return null;
        }

        return match ($pone) {
            Decimal::de($factura->total)->redondeado(2)                   => $noCubre,
            Decimal::de($factura->total)->restar($noCubre)->redondeado(2) => Decimal::cero(),
            default                                                       => null,
        };
    }

    /**
     * Cuánto pone el seguro después de los cambios. El resto es copago.
     *
     *   · Se escribió un monto → ese, hasta el total de la factura
     *     (Mauricio, 24-dic-2026: «todo eso se maneja desde Hospital
     *     Militar pone»). Lo que un renglón diga que no cubre es un aviso.
     *   · No se escribió, y ponía todo → lo sigue poniendo todo. Si no,
     *     subir un renglón le dejaría la diferencia al paciente, que ya se
     *     fue. Lo que se agregue y el seguro no cubra sí es del paciente.
     *   · En cualquier otro caso → lo que dice la cuenta: el monto o el
     *     porcentaje que autorizó, o el del convenio.
     */
    private function ponerLoDelSeguro(Cuenta $cuenta, ?Monto $escrito, ?Decimal $deMas, User $quien): void
    {
        $total = Decimal::de($cuenta->total);
        $noCubre = $cuenta->totalQueElSeguroNoCubre()->cantidad();

        if ($escrito instanceof Monto) {
            $pone = $escrito->cantidad()->mayorQue($total) ? $total : $escrito->cantidad();
        } elseif ($deMas instanceof Decimal) {
            $pone = $noCubre->mayorQue($deMas) ? $total->restar($noCubre)->sumar($deMas) : $total;
        } else {
            return;
        }

        $this->autorizaciones->registrar(
            $cuenta,
            null,
            Monto::de($pone->redondeado(2)),
            $quien,
            hastaElTotal: $pone->mayorQue($total->restar($noCubre)),
        );
    }

    /**
     * La factura de nuevo, sobre la misma fila.
     *
     * @throws SihlaException
     */
    private function escribir(Factura $factura, Cuenta $cuenta, ClienteDeFactura $cliente, ?string $nota, User $quien): void
    {
        $copia = $this->copiar($factura, $quien);

        /* La llave que mira el trigger. Vale solo hasta el final de esta transacción. */
        DB::select("SELECT set_config('sihla.edicion_factura', ?, true)", [(string) $copia->id]);

        $this->emisor->reescribir($factura, $cuenta, $cliente, $nota);

        DB::select("SELECT set_config('sihla.edicion_factura', '', true)");
    }

    /**
     * Cómo estaba la factura antes de editarla. No se le muestra a nadie:
     * es lo que el hospital tiene si el SAR o el seguro preguntan por el
     * papel que ya se había impreso (Acuerdo 481-2017, art. 53).
     */
    private function copiar(Factura $factura, User $quien): FacturaCopia
    {
        return FacturaCopia::query()->forceCreate([
            'sede_id'      => $factura->sede_id,
            'factura_id'   => $factura->id,
            'factura'      => array_intersect_key($factura->getRawOriginal(), array_flip(self::LO_QUE_CAMBIA)),
            'renglones'    => $factura->detalle()->get()->map(static fn (FacturaLinea $linea): array => $linea->getRawOriginal())->all(),
            'guardada_en'  => now(),
            'guardada_por' => $quien->id,
        ]);
    }

    /**
     * Lo que impide guardarla, o nada.
     *
     * @param array<string, DescuentoEditado> $descuentos
     */
    private function loQueFalta(Cuenta $cuenta, ClienteDeFactura $cliente, array $descuentos): ?SihlaException
    {
        foreach ($descuentos as $cual => $descuento) {
            if ($descuento->leFaltaElMotivo()) {
                return FacturaException::faltaElPorqueDelDescuento($cual);
            }
        }

        $cargos = $this->emisor->cargosAFacturar($cuenta);

        $hayExonerado = $cargos->contains(static fn (Cargo $cargo): bool => $cargo->regimen_isv === RegimenIsv::Exonerado);

        if ($hayExonerado && trim((string) $cliente->constanciaExonerado) === '') {
            return FacturaException::faltaLaConstancia();
        }

        try {
            $this->emisor->exigirDocumentoSiCorresponde($cliente, $this->emisor->sumar($cargos)['total']);
        } catch (SihlaException $e) {
            return $e;
        }

        return null;
    }

    /**
     * Qué cargo se quita, cuál se rehace y cuál queda igual.
     *
     * @param ColeccionDeModelos<int, Cargo> $cargos
     *
     * @return array{quitar: list<Cargo>, rehacer: list<array{cargo: Cargo, linea: LineaCorregida}>, igual: list<Cargo>}
     */
    private function plan(ColeccionDeModelos $cargos, CorreccionDeFactura $correccion): array
    {
        $pedidas = [];

        foreach ($correccion->renglones as $linea) {
            $cargo = $cargos->firstWhere('id', $linea->cargoId);

            /* El id llega del navegador: que sea de esta cuenta se verifica acá. */
            if (! $cargo instanceof Cargo || $cargo->presupuesto_id !== null || isset($pedidas[$cargo->id])) {
                throw FacturaException::eseRenglonNoSeCorrige();
            }

            $pedidas[$cargo->id] = $linea;
        }

        $quitar = [];
        $rehacer = [];
        $igual = [];

        foreach ($cargos as $cargo) {
            if ($cargo->presupuesto_id !== null) {
                continue;
            }

            $linea = $pedidas[$cargo->id] ?? null;

            if (! $linea instanceof LineaCorregida) {
                $quitar[] = $cargo;

                continue;
            }

            if ($this->cambio($cargo, $linea)) {
                $rehacer[] = ['cargo' => $cargo, 'linea' => $linea];
            } else {
                $igual[] = $cargo;
            }
        }

        if (count($quitar) === $cargos->count() && $correccion->nuevos === []) {
            throw FacturaException::quedariaSinRenglones();
        }

        return ['quitar' => $quitar, 'rehacer' => $rehacer, 'igual' => $igual];
    }

    private function cambio(Cargo $cargo, LineaCorregida $linea): bool
    {
        $papel = $this->emisor->renglonDelCargo($cargo);

        return ! self::iguales($papel['cantidad'], $linea->cantidad, 4)
            || ! self::iguales($papel['precio_unitario'], $linea->precio, 4);
    }

    private static function iguales(mixed $uno, ?Decimal $otro, int $decimales): bool
    {
        return $otro instanceof Decimal
            && is_string($uno)
            && is_numeric($uno)
            && Decimal::de($uno)->redondeado($decimales) === $otro->redondeado($decimales);
    }

    /**
     * @param ColeccionDeModelos<int, Cargo> $cargos
     *
     * @return array<string, RenglonDeCuenta> cómo quedó cada renglón
     */
    private function corregirLosCargos(
        Factura $factura,
        Cuenta $cuenta,
        ColeccionDeModelos $cargos,
        CorreccionDeFactura $correccion,
        User $quien,
    ): array {
        $plan = $this->plan($cargos, $correccion);
        $renglones = [];
        $tocados = [];

        /* Lo que no se cambia: el renglón igual y el de la cirugía. */
        foreach ($cargos as $cargo) {
            if ($cargo->presupuesto_id !== null) {
                $renglones['p'.$cargo->id] = [$cargo];
            }
        }

        foreach ($plan['igual'] as $cargo) {
            $renglones['c'.$cargo->id] = [$cargo];
        }

        /*
         * Todas las anulaciones primero y las altas después: lo que se
         * devuelve al estante alcanza para lo que se vuelve a sacar.
         */
        foreach ([...$plan['quitar'], ...array_column($plan['rehacer'], 'cargo')] as $cargo) {
            $tocados[] = self::descuentoQueLeToca($cargo->item);
            $this->anulador->anular($cargo->refresh(), self::PORQUE);
        }

        foreach ($plan['rehacer'] as ['cargo' => $cargo, 'linea' => $linea]) {
            $renglones['c'.$cargo->id] = array_values(
                $this->registrador->registrar($cuenta, $this->laMismaCorregida($cargo, $linea, $quien))->all(),
            );
        }

        foreach ($correccion->nuevos as $posicion => $linea) {
            $tocados[] = self::descuentoQueLeToca($linea->item);
            $renglones['n'.$posicion] = array_values(
                $this->registrador->registrar($cuenta, $this->unaNueva($factura, $linea))->all(),
            );
        }

        return $this->ponerLosDescuentos($cuenta, $correccion->descuentos, array_filter($tocados), $quien)
            ? $this->comoQuedaron($cuenta, $renglones)
            : array_map(static fn (array $suyos): RenglonDeCuenta => RenglonDeCuenta::de(collect($suyos)), $renglones);
    }

    // ── Los descuentos: los mismos tres de la cuenta ──────────────────

    /** Cuál de los tres le alcanza a un producto. El paquete no: lo lleva por dentro. */
    private static function descuentoQueLeToca(?Item $item): ?string
    {
        return match (true) {
            ! $item instanceof Item => null,
            $item->se_almacena      => 'farmacia',
            default                 => AplicadorDeDescuentoDeLaCuenta::rubroDe($item)?->value,
        };
    }

    /**
     * Deja la cuenta con los descuentos que se teclearon, por los mismos
     * servicios que usa la cuenta abierta: mismos topes, mismo reparto.
     *
     * Solo toca lo que cambió. Un descuento igual al de la cuenta se
     * vuelve a poner al día solo si se movió algún renglón suyo; y el que
     * se quedó sin renglones se va con ellos, como en la cuenta.
     *
     * @param array<string, DescuentoEditado> $descuentos
     * @param array<int, string> $tocados
     *
     * @return bool si pudo rehacer algún renglón
     */
    private function ponerLosDescuentos(Cuenta $cuenta, array $descuentos, array $tocados, User $quien): bool
    {
        $cuenta->refresh();
        $seMovio = $this->ponerElDeFarmacia($cuenta, $descuentos['farmacia'] ?? null, in_array('farmacia', $tocados, true), $quien);

        foreach (RubroDeDescuento::cases() as $rubro) {
            $pedido = $descuentos[$rubro->value] ?? null;
            $fraccion = AplicadorDeDescuentoDeLaCuenta::fraccionDe($cuenta, $rubro);
            $monto = AplicadorDeDescuentoDeLaCuenta::montoDe($cuenta, $rubro);
            $tenia = $fraccion instanceof Decimal || $monto instanceof Decimal;

            $cambio = $pedido instanceof DescuentoEditado
                && ! $pedido->leFaltaElMotivo()
                && ! $pedido->esElMismo($fraccion, $monto, AplicadorDeDescuentoDeLaCuenta::motivoDe($cuenta, $rubro));

            if ($cambio && $rubro === RubroDeDescuento::Honorarios && ! $quien->can('DescontarHonorarios:Cuenta')) {
                throw FacturaException::noPuedeRebajarHonorarios();
            }

            if (! $cambio && ! ($tenia && in_array($rubro->value, $tocados, true))) {
                continue;
            }

            $sigue = $cambio ? $pedido->hay() : $tenia;

            if ($sigue && $this->enLaCuenta->alcanzaAAlgo($cuenta, $rubro)) {
                $cambio
                    ? $this->enLaCuenta->fijar($cuenta, $rubro, $pedido->fraccion, $pedido->monto, $pedido->motivo, $quien->id)
                    : $this->enLaCuenta->ponerAlDia($cuenta, $rubro);
            } elseif ($tenia) {
                $this->enLaCuenta->quitar($cuenta, $rubro);
            }

            $seMovio = true;
            $cuenta->refresh();
        }

        return $seMovio;
    }

    private function ponerElDeFarmacia(Cuenta $cuenta, ?DescuentoEditado $pedido, bool $tocado, User $quien): bool
    {
        $tiene = AplicadorDeDescuentoDeFarmacia::fraccionDe($cuenta);

        $cambio = $pedido instanceof DescuentoEditado
            && ! $pedido->leFaltaElMotivo()
            && ! $pedido->esElMismo($tiene, null, $cuenta->motivo_descuento_hospital);

        if (! $cambio && ! ($tocado && $tiene instanceof Decimal)) {
            return false;
        }

        $queda = $cambio ? $pedido->fraccion : $tiene;

        if (! $this->enFarmacia->alcanzaAAlgo($cuenta)) {
            $queda = null;
        }

        if ($cambio || ! $queda instanceof Decimal) {
            $cuenta->forceFill([
                'descuento_hospital'        => $queda?->redondeado(4),
                'motivo_descuento_hospital' => $queda instanceof Decimal ? $pedido?->motivo : null,
                'descuento_hospital_por'    => $queda instanceof Decimal ? $quien->id : null,
                'descuento_hospital_en'     => $queda instanceof Decimal ? now() : null,
            ])->save();
        }

        $this->enFarmacia->rehacer($cuenta, $this->enFarmacia->porRehacer($cuenta), conSuFecha: true);

        foreach ($this->enFarmacia->paquetesDe($cuenta) as $paquete) {
            app(AgregadorDePresupuestoALaCuenta::class)->sincronizar($paquete);
        }

        $cuenta->refresh();

        return true;
    }

    /**
     * Poner un descuento anula y vuelve a cargar: a cada renglón del
     * edición se le busca el cargo que lo reemplazó.
     *
     * El que sigue vivo es él mismo. El que no, es el primero libre que
     * diga lo mismo en todo menos en la rebaja; se rehacen en orden, así
     * que dos iguales no se cruzan.
     *
     * @param array<string, list<Cargo>> $renglones
     *
     * @return array<string, RenglonDeCuenta>
     */
    private function comoQuedaron(Cuenta $cuenta, array $renglones): array
    {
        $vivos = $this->emisor->cargosAFacturar($cuenta)->sortBy('id')->keyBy('id');
        $antes = collect($renglones)->flatten(1)->sortBy('id');
        $libres = [];

        foreach ($vivos->except($antes->pluck('id')->all()) as $cargo) {
            $libres[self::firma($cargo)][] = $cargo;
        }

        $quedo = [];

        foreach ($antes as $cargo) {
            $quedo[$cargo->id] = $vivos->get($cargo->id) ?? array_shift($libres[self::firma($cargo)]);
        }

        $finales = [];

        foreach ($renglones as $llave => $suyos) {
            $ahora = array_filter(array_map(static fn (Cargo $cargo): ?Cargo => $quedo[$cargo->id] ?? null, $suyos));

            if ($ahora !== []) {
                $finales[$llave] = RenglonDeCuenta::de(collect(array_values($ahora)));
            }
        }

        return $finales;
    }

    private static function firma(Cargo $cargo): string
    {
        return implode('|', [
            $cargo->item_id, $cargo->presupuesto_id, $cargo->medico_id, $cargo->lote_id,
            $cargo->cantidad, $cargo->bruto, $cargo->texto,
        ]);
    }

    /**
     * @return array<string, string|null>
     */
    private static function aplicados(Cuenta $cuenta): array
    {
        $aplicados = ['farmacia' => AplicadorDeDescuentoDeFarmacia::fraccionDe($cuenta)?->redondeado(4)];

        foreach (RubroDeDescuento::cases() as $rubro) {
            $aplicados[$rubro->value] = AplicadorDeDescuentoDeLaCuenta::aplicadoEn($cuenta, $rubro);
        }

        return $aplicados;
    }

    /**
     * El descuento de ley que llevan los renglones, por cada uno de los
     * tres descuentos y aparte el de una cirugía. No se escribe: sale de
     * la edad del paciente. Se muestra porque es parte de lo que se le
     * rebajó (Mauricio, 22-dic-2026).
     *
     * @return array<string, string> «40 %», o «25 % a 40 %» si no es parejo
     */
    private function elDeLey(Cuenta $cuenta): array
    {
        $fracciones = [];

        /* El ítem entero: el emisor trae solo su código, y sin `se_almacena` una medicina se leía como servicio (§9.M6). */
        foreach ($this->emisor->cargosAFacturar($cuenta)->load('item') as $cargo) {
            $rebaja = Decimal::de($cargo->descuento_legal);

            if (! $rebaja->mayorQue('0')) {
                continue;
            }

            /* La fracción de la ley, salvo que por el pagador haya llegado solo una parte. */
            $bruto = Decimal::de($cargo->bruto);
            $deLaLey = Decimal::de($cargo->descuento_legal_fraccion);
            $entera = $bruto->por($deLaLey)->redondeado(2) === $rebaja->redondeado(2);

            $cual = self::descuentoQueLeToca($cargo->item) ?? 'cirugia';
            $fracciones[$cual][] = ($entera ? $deLaLey : $rebaja->entre($bruto))->redondeado(3);
        }

        return array_map(static function (array $suyas): string {
            $menor = Decimal::de(min($suyas))->comoPorcentaje();
            $mayor = Decimal::de(max($suyas))->comoPorcentaje();

            return $menor === $mayor ? $mayor : $menor.' a '.$mayor;
        }, $fracciones);
    }

    /**
     * @param array<string, DescuentoEditado> $descuentos
     *
     * @return array<string, string>
     */
    private function maximos(Cuenta $cuenta, array $descuentos): array
    {
        $maximos = [];

        foreach (RubroDeDescuento::cases() as $rubro) {
            if (($descuentos[$rubro->value] ?? null)?->enLempiras === true) {
                $maximos[$rubro->value] = $this->enLaCuenta->maximoEnLempiras($cuenta, $rubro)->redondeado(2);
            }
        }

        return $maximos;
    }

    /**
     * El mismo cargo —producto, lote, estante, médico, fecha y texto— con
     * lo que se corrigió.
     */
    private function laMismaCorregida(Cargo $cargo, LineaCorregida $linea, User $quien): LineaDeCargo
    {
        $item = Item::query()->withTrashed()->findOrFail($cargo->item_id);
        $papel = $this->emisor->renglonDelCargo($cargo);
        $envases = $cargo->comoSeCobro()['envases'] ?? null;

        $enElPapel = $envases ?? Decimal::de($cargo->cantidad);
        $cambioLaCantidad = ! self::iguales($papel['cantidad'], $linea->cantidad, 4);
        $cambioElPrecio = ! self::iguales($papel['precio_unitario'], $linea->precio, 4);

        /* Dos cajas de cien son doscientas tabletas en el kardex. */
        $cantidad = $cambioLaCantidad
            ? Decimal::de(Decimal::de($cargo->cantidad)->entre($enElPapel)->por($linea->cantidad)->redondeado(4))
            : Decimal::de($cargo->cantidad);

        $corregido = null;
        $rebaja = Decimal::de($cargo->descuento_comercial);

        if ($cambioLaCantidad || $cambioElPrecio) {
            /*
             * Si el precio no se tocó, el exacto: la caja de L 25.00 de
             * catorce tabletas no es 14 × 1.7857.
             */
            $unitario = $cambioElPrecio && $linea->precio instanceof Decimal
                ? $linea->precio
                : Decimal::de($cargo->bruto)->entre($enElPapel);

            $corregido = Monto::de($unitario->por($linea->cantidad)->entre($cantidad));

            /* La rebaja que traía, en la misma proporción: diez con L 10, cinco con L 5. */
            $rebaja = $rebaja->mayorQue('0')
                ? Decimal::de($rebaja->por($unitario->por($linea->cantidad))->entre($cargo->bruto)->redondeado(2))
                : $rebaja;
        }

        $hayRebaja = $rebaja->mayorQue('0');

        return new LineaDeCargo(
            item: $item,
            cantidad: $cantidad,
            claveIdempotencia: (string) Str::uuid(),
            almacen: $cargo->almacen_id === null ? null : $cargo->almacen,
            lote: $cargo->lote_id === null ? null : $cargo->lote,
            descuentoComercial: $hayRebaja ? Monto::de($rebaja->redondeado(2)) : null,
            motivoDescuento: $hayRebaja ? $cargo->motivo_descuento ?? self::PORQUE : null,
            autorizadoPor: $hayRebaja ? $cargo->autorizado_por ?? $quien->id : null,
            servicioId: $cargo->servicio_id,
            ocurridoEn: $cargo->ocurrido_en,
            medicoId: $cargo->medico_id,
            presentacion: $cargo->item_presentacion_id === null ? null : $cargo->presentacion,
            envases: $envases instanceof Decimal ? $linea->cantidad : null,
            politica: $cargo->politica_cargo,
            textoDelCargo: $cargo->texto,
            mismoPrecioQue: $cargo,
            descuentoDeLaCuenta: $hayRebaja ? AplicadorDeDescuentoDeLaCuenta::rubroDe($item) : null,
            precioCorregido: $corregido,
            regimenIsv: $cargo->regimen_isv,
        );
    }

    private function unaNueva(Factura $factura, LineaCorregida $linea): LineaDeCargo
    {
        $item = $linea->item;

        if (! $item instanceof Item) {
            throw FacturaException::eseRenglonNoSeCorrige();
        }

        CatalogoDelRol::exigirQuePuedaCargar($item);

        if ($item->tipo === TipoItem::Honorario
            && $linea->medicoId === null
            && ! $item->esHonorarioDelPersonal()
            && ! $item->aceptaSinMedico()) {
            throw CargoException::honorarioSinMedico();
        }

        $trae = $linea->presentacion?->unidades_por_presentacion;

        $cantidad = $linea->presentacion instanceof ItemPresentacion && is_numeric($trae)
            ? Decimal::de($linea->cantidad->por((string) $trae)->redondeado(4))
            : $linea->cantidad;

        /* Sin descuento: el de la cuenta le llega después, en `ponerLosDescuentos()`. */
        return new LineaDeCargo(
            item: $item,
            cantidad: $cantidad,
            claveIdempotencia: (string) Str::uuid(),
            almacen: $linea->almacen,

            /*
             * Con la fecha de la factura y no la de hoy:
             * es algo que se le dio al paciente antes de emitirla, y el
             * precio y el descuento de ley son los de ese día (§8.5-3).
             */
            ocurridoEn: $factura->emitida_en,
            medicoId: $linea->medicoId,
            presentacion: $linea->presentacion,
            envases: $linea->presentacion instanceof ItemPresentacion ? $linea->cantidad : null,
            precioCorregido: $linea->precio instanceof Decimal
                ? Monto::de($linea->precio->por($linea->cantidad)->entre($cantidad))
                : null,
        );
    }

    private function cobrar(
        Factura $factura,
        Cuenta $cuenta,
        Decimal $saldo,
        ?FormaDePago $con,
        ?string $banco,
        ?string $referencia,
        User $quien,
    ): Abono {
        if (! $con instanceof FormaDePago) {
            throw FacturaException::alEditarFaltaCobrar($saldo->redondeado(2));
        }

        return $this->caja->recibir(
            cuenta: $cuenta,
            medios: [new MedioDePago(
                forma: $con,
                monto: $saldo,
                banco: $con->exigeBanco() ? $banco : null,
                referencia: $con->exigeReferencia() ? $referencia : null,
            )],
            quienRecibe: $quien,
            nota: 'Diferencia de la factura '.$factura->numero.'.',
        );
    }
}
