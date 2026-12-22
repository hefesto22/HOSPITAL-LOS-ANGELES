<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoFactura;
use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\RubroDeDescuento;
use App\Domain\Enums\TipoDocumentoDeVenta;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\CargoException;
use App\Domain\Exceptions\FacturaException;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\CorreccionDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\DescuentoDelBorrador;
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
use App\Models\FacturaBorrador;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\User;
use App\Support\CatalogoDelRol;
use App\Support\FormularioDeCorreccion;
use App\Support\PlazoDeBorradores;
use Illuminate\Database\Eloquent\Collection as ColeccionDeModelos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Los borradores de factura, del primer clic a la factura (ADR-0010).
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 EL BORRADOR ES LIBRE; LA FACTURA EMITIDA NO SE TOCA
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mientras es borrador solo se guarda lo tecleado: se cambia cuantas
 * veces haga falta, sin motivo ni historial, y no se mueve nada más.
 *
 * Al EMITIR, en una sola transacción:
 *
 *   1. Si corrige una factura, esa se anula con `EmisorDeFactura::anular()`
 *      —con su motivo y su plazo de siempre— y queda guardada entera.
 *   2. Los cargos que cambiaron se anulan con su reversa y se asientan
 *      los corregidos (ADR-0004): existencia, honorarios y cuenta dicen
 *      lo mismo que el papel.
 *   3. Se cobra la diferencia, si la hay.
 *   4. Sale una factura nueva por `EmisorDeFactura::emitir()`, con el
 *      número que sigue y la fecha de hoy.
 *
 * Si algo falla no queda nada a medias: la factura vieja sigue viva.
 *
 * ⏳ Es temporal: cada operación exige `PlazoDeBorradores`.
 */
final class EmisorDeBorrador
{
    private const PORQUE = 'CORREGIDO EN EL BORRADOR DE LA FACTURA';

    public function __construct(
        private readonly EmisorDeFactura $emisor,
        private readonly AnuladorDeCargo $anulador,
        private readonly RegistradorDeCargo $registrador,
        private readonly RegistradorDeAutorizacion $autorizaciones,
        private readonly ReceptorDeAbono $caja,
        private readonly AplicadorDeDescuentoDeFarmacia $enFarmacia,
        private readonly AplicadorDeDescuentoDeLaCuenta $enLaCuenta,
    ) {}

    // ── El borrador ───────────────────────────────────────────────────

    /**
     * El borrador de una cuenta que todavía no se facturó. Uno por
     * cuenta: si ya había, es ese.
     */
    public function deLaCuenta(Cuenta $cuenta): FacturaBorrador
    {
        PlazoDeBorradores::exigir();

        if (! $cuenta->estado->estaViva()) {
            throw FacturaException::laCuentaNoEstaViva($cuenta->numero, $cuenta->estado->etiqueta());
        }

        if ($this->emisor->cargosAFacturar($cuenta)->isEmpty()) {
            throw FacturaException::noHayNadaQueFacturar($cuenta->numero);
        }

        return FacturaBorrador::query()->createOrFirst(
            ['cuenta_id' => $cuenta->id],
            ['sede_id' => $cuenta->sede_id],
        );
    }

    /**
     * El borrador que corrige una factura emitida. La factura sigue viva
     * y sin cambios hasta que el borrador se emita.
     */
    public function deLaFactura(Factura $factura): FacturaBorrador
    {
        PlazoDeBorradores::exigir();

        if ($factura->tipo !== TipoDocumentoDeVenta::Factura) {
            throw FacturaException::soloSeCorrigenFacturas();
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

        /* Si le falta un cargo, que se sepa ahora y no al emitir. */
        $this->cargosDeLaFactura($factura);

        $borrador = FacturaBorrador::query()->createOrFirst(
            ['cuenta_id' => $factura->cuenta_id],
            ['sede_id' => $factura->sede_id, 'factura_id' => $factura->id],
        );

        /*
         * Uno viejo de esta cuenta, de antes de facturarla: lo que decía
         * ya no viene al caso, porque la factura salió después.
         */
        if ($borrador->factura_id !== $factura->id) {
            $borrador->update(['factura_id' => $factura->id, 'datos' => null, 'total' => null]);
        }

        return $borrador;
    }

    /**
     * Guarda lo tecleado encima de lo que había.
     *
     * Un número que no se entiende no se guarda. Lo que falte para emitir
     * —un RTN, existencia— sí: para eso es un borrador. Eso se devuelve
     * como texto, para avisarlo.
     *
     * @param array<string, mixed> $datos
     *
     * @throws SihlaException
     */
    public function guardar(FacturaBorrador $borrador, array $datos, User $quien): ?string
    {
        PlazoDeBorradores::exigir();

        $datos = FormularioDeCorreccion::soloLoDelBorrador($datos);
        FormularioDeCorreccion::leer($borrador, $datos);

        $borrador->fill(['datos' => $datos, 'total' => null])->save();

        try {
            $resultado = $this->simular($borrador, $quien);
        } catch (SihlaException $e) {
            return $e->getMessage();
        }

        if ($resultado->falta !== null) {
            return $resultado->falta;
        }

        $borrador->update(['total' => $resultado->total->redondeado(2)]);

        return null;
    }

    public function descartar(FacturaBorrador $borrador): void
    {
        PlazoDeBorradores::exigir();

        $borrador->delete();
    }

    /**
     * Cómo saldría la factura, sin emitir ni guardar nada: hace todo el
     * camino menos tomar el número, y lo deshace. Así el total que se
     * muestra es el que después sale.
     */
    public function simular(FacturaBorrador $borrador, User $quien): ResultadoDeCorreccion
    {
        PlazoDeBorradores::exigir();

        DB::beginTransaction();

        try {
            $listo = $this->preparar($borrador, self::PORQUE, $quien);

            $sumas = $this->emisor->sumar($this->emisor->cargosAFacturar($listo['cuenta']));

            return new ResultadoDeCorreccion(
                total: $sumas['total'],
                aCargoDelSeguro: $this->emisor->aCargoDelSeguro($listo['cuenta'], $sumas['total']),
                saldoDelPaciente: $listo['cuenta']->saldoPendienteDelPaciente(),
                sumas: $sumas,
                renglones: $listo['renglones'],
                falta: $this->loQueFalta($listo['cuenta'], $listo['cliente'], $listo['descuentos'])?->getMessage(),
                descuentos: self::aplicados($listo['cuenta']),
                maximos: $this->maximos($listo['cuenta'], $listo['descuentos']),
            );
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Lo mismo con lo que está en pantalla y todavía no se guardó.
     *
     * @param array<string, mixed> $datos
     */
    public function calcular(FacturaBorrador $borrador, array $datos, User $quien): ResultadoDeCorreccion
    {
        $enPantalla = clone $borrador;
        $enPantalla->datos = FormularioDeCorreccion::soloLoDelBorrador($datos);

        return $this->simular($enPantalla, $quien);
    }

    /**
     * Emite la factura del borrador y borra el borrador.
     *
     * @param string $motivo por qué se anula la factura anterior; solo si corrige una
     * @param Decimal|null $loQueSeDijo lo que el botón dijo que se iba a cobrar: si cambió, no se cobra (§9.M14)
     */
    public function emitir(
        FacturaBorrador $borrador,
        User $quien,
        string $motivo = '',
        ?FormaDePago $cobrarCon = null,
        ?string $banco = null,
        ?Decimal $loQueSeDijo = null,
    ): ResultadoDeCorreccion {
        PlazoDeBorradores::exigir();

        return DB::transaction(function () use ($borrador, $quien, $motivo, $cobrarCon, $banco, $loQueSeDijo): ResultadoDeCorreccion {
            /* El segundo clic espera acá y encuentra que ya no está. */
            $bloqueado = FacturaBorrador::query()->whereKey($borrador->id)->lockForUpdate()->first()
                ?? throw FacturaException::eseBorradorYaNoEsta();

            $listo = $this->preparar($bloqueado, $motivo, $quien);
            $cuenta = $listo['cuenta'];
            $anterior = $listo['anterior'];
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
                $recibo = $this->cobrar($cuenta, $saldo, $cobrarCon, $banco, $quien);
                $cuenta->refresh();
            }

            $factura = $this->emisor->emitir(
                cuenta: $cuenta,
                cliente: $listo['cliente'],
                quien: $quien->id,
                nota: $listo['nota'],
                desglosar: $anterior?->paquetes_desglosados,
                poliza: $anterior?->paciente_poliza,
                tipoDePoliza: $anterior?->paciente_poliza === null ? null : $anterior->paciente_poliza_tipo,
                corrige: $anterior,
            );

            $bloqueado->delete();

            return new ResultadoDeCorreccion(
                total: Decimal::de($factura->total),
                aCargoDelSeguro: Decimal::de($factura->a_cargo_del_seguro),
                saldoDelPaciente: $cuenta->refresh()->saldoPendienteDelPaciente(),
                recibo: $recibo,
                factura: $factura,
            );
        });
    }

    /**
     * Los cargos que van en la factura de este borrador.
     *
     * Si corrige una factura viva, los de esa más lo que se le haya
     * cargado después a la cuenta: al anularla quedan todos juntos.
     *
     * @return ColeccionDeModelos<int, Cargo>
     */
    public function cargosDe(FacturaBorrador $borrador): ColeccionDeModelos
    {
        $cargos = $this->emisor->cargosAFacturar($borrador->cuenta);
        $factura = $borrador->factura_id === null ? null : $borrador->factura;

        if ($factura instanceof Factura && $factura->estaViva()) {
            $cargos = $cargos->merge($this->cargosDeLaFactura($factura));
        }

        $cargos->load(['item', 'presentacion', 'almacen', 'lote']);

        return $cargos;
    }

    // ── Hasta el número ───────────────────────────────────────────────

    /**
     * Todo lo que va antes de cobrar y de tomar el número.
     *
     * @return array{cuenta: Cuenta, anterior: Factura|null, cliente: ClienteDeFactura, nota: string|null, renglones: array<string, RenglonDeCuenta>, descuentos: array<string, DescuentoDelBorrador>}
     */
    private function preparar(FacturaBorrador $borrador, string $motivo, User $quien): array
    {
        /*
         * La factura antes que la cuenta: es el orden en que las bloquea
         * `EmisorDeFactura::anular()`.
         */
        $anterior = $borrador->factura_id === null
            ? null
            : Factura::query()->whereKey($borrador->factura_id)->lockForUpdate()->firstOrFail();

        $correccion = FormularioDeCorreccion::leer($borrador, $borrador->datos ?? FormularioDeCorreccion::llenar($borrador));

        if ($anterior instanceof Factura && $anterior->estaViva()) {
            $this->emisor->anular($anterior, $motivo, $quien->id);
        }

        /** @var Cuenta $cuenta */
        $cuenta = Cuenta::query()->whereKey($borrador->cuenta_id)->lockForUpdate()->firstOrFail();

        if (! $cuenta->estado->estaViva()) {
            throw FacturaException::laCuentaDelBorradorNoSeAbre($cuenta->numero, $cuenta->estado->etiqueta());
        }

        $cargos = $this->emisor->cargosAFacturar($cuenta);
        $cargos->load(['item', 'presentacion', 'almacen', 'lote']);

        /* Lo cargado, quitado o descontado después de guardar no se factura ni se pierde a ciegas. */
        $vistos = $correccion->cargosVistos;
        $hay = $cargos->modelKeys();
        sort($vistos);
        sort($hay);

        if ($vistos !== $hay) {
            throw FacturaException::laCuentaCambioDespuesDelBorrador($cuenta->numero);
        }

        $renglones = $this->corregirLosCargos($anterior, $cuenta, $cargos, $correccion, $quien);

        if ($correccion->cubreElSeguro instanceof Monto) {
            $this->autorizaciones->registrar($cuenta, null, $correccion->cubreElSeguro, $quien);
        }

        $cuenta->refresh();
        $cliente = $this->emisor->conElRtnDelPagador($cuenta, $correccion->cliente);

        return [
            'cuenta'     => $cuenta,
            'anterior'   => $anterior,
            'cliente'    => $cliente,
            'nota'       => $correccion->nota,
            'renglones'  => $renglones,
            'descuentos' => $correccion->descuentos,
        ];
    }

    /**
     * Lo que impide emitir aunque la factura ya esté armada: el RTN que
     * se pide por el monto, la constancia del exonerado, y el porqué de
     * un descuento a medio escribir.
     *
     * @param array<string, DescuentoDelBorrador> $descuentos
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
     * Los cargos que una factura viva se llevó.
     *
     * ⚠️ También por `cuenta_id`: `cargos` está particionada y
     * `factura_lineas.cargo_id` no tiene FK.
     *
     * @return ColeccionDeModelos<int, Cargo>
     */
    private function cargosDeLaFactura(Factura $factura): ColeccionDeModelos
    {
        $detalle = $factura->detalle()->get();

        /** @var ColeccionDeModelos<int, Cargo> $cargos */
        $cargos = Cargo::query()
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
        ?Factura $anterior,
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
                $this->registrador->registrar($cuenta, $this->unaNueva($anterior, $linea))->all(),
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
     * Deja la cuenta con los descuentos del borrador, por los mismos
     * servicios que usa la cuenta abierta: mismos topes, mismo reparto.
     *
     * Solo toca lo que cambió. Un descuento igual al de la cuenta se
     * vuelve a poner al día solo si se movió algún renglón suyo; y el que
     * se quedó sin renglones se va con ellos, como en la cuenta.
     *
     * @param array<string, DescuentoDelBorrador> $descuentos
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

            $cambio = $pedido instanceof DescuentoDelBorrador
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

    private function ponerElDeFarmacia(Cuenta $cuenta, ?DescuentoDelBorrador $pedido, bool $tocado, User $quien): bool
    {
        $tiene = AplicadorDeDescuentoDeFarmacia::fraccionDe($cuenta);

        $cambio = $pedido instanceof DescuentoDelBorrador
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
     * borrador se le busca el cargo que lo reemplazó.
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
     * @param array<string, DescuentoDelBorrador> $descuentos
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

    private function unaNueva(?Factura $factura, LineaCorregida $linea): LineaDeCargo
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
             * Si corrige una factura, con la fecha de esa y no la de hoy:
             * es algo que se le dio al paciente antes de emitirla, y el
             * precio y el descuento de ley son los de ese día (§8.5-3).
             */
            ocurridoEn: $factura?->emitida_en,
            medicoId: $linea->medicoId,
            presentacion: $linea->presentacion,
            envases: $linea->presentacion instanceof ItemPresentacion ? $linea->cantidad : null,
            precioCorregido: $linea->precio instanceof Decimal
                ? Monto::de($linea->precio->por($linea->cantidad)->entre($cantidad))
                : null,
        );
    }

    private function cobrar(Cuenta $cuenta, Decimal $saldo, ?FormaDePago $con, ?string $banco, User $quien): Abono
    {
        if (! $con instanceof FormaDePago) {
            throw FacturaException::alEmitirElBorradorFaltaCobrar($saldo->redondeado(2));
        }

        return $this->caja->recibir(
            cuenta: $cuenta,
            medios: [new MedioDePago($con, $saldo, $con->exigeBanco() ? $banco : null)],
            quienRecibe: $quien,
            nota: 'Cobrado al emitir la factura.',
        );
    }
}
