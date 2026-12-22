<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoCargo;
use App\Domain\Enums\EstadoCuenta;
use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\CargoException;
use App\Domain\Exceptions\FacturaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\CorreccionDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaCorregida;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Domain\ValueObjects\MedioDePago;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\ResultadoDeCorreccion;
use App\Models\Abono;
use App\Models\Cargo;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\FacturaEdicion;
use App\Models\FacturaLinea;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\User;
use App\Support\CatalogoDelRol;
use App\Support\NormalizadorDeTexto;
use App\Support\TextoCanonico;
use BackedEnum;
use Illuminate\Database\Eloquent\Collection as ColeccionDeModelos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Corrige una factura ya emitida, con su mismo número (ADR-0010).
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 NO SE EDITAN LOS RENGLONES: SE CORRIGEN LOS CARGOS
 * ─────────────────────────────────────────────────────────────────────
 *
 * Un renglón de la factura es la foto de un cargo de la cuenta. Del cargo
 * salen el saldo del paciente, lo que descuenta el kardex y el honorario
 * del médico. Cambiar solo el renglón dejaría la factura diciendo dos
 * cajas y la farmacia, el médico y la cuenta diciendo tres.
 *
 * Y el cargo no se edita (ADR-0004): se anula con su reversa y se asienta
 * el corregido, por las mismas puertas de siempre —`AnuladorDeCargo` y
 * `RegistradorDeCargo`—. La factura se vuelve a armar desde ahí con las
 * reglas de `EmisorDeFactura`.
 *
 * ─────────────────────────────────────────────────────────────────────
 * TODO O NADA
 * ─────────────────────────────────────────────────────────────────────
 *
 * Una sola transacción, con la factura y la cuenta bloqueadas en ese
 * orden, que es el mismo de `EmisorDeFactura::anular()`. La cuenta se
 * reabre adentro y se vuelve a cerrar antes de salir: nadie la ve abierta.
 *
 * Qué facturas se pueden tocar no se decide acá: es de
 * `RestriccionFiscalDeFactura`.
 */
final class EditorDeFactura
{
    /** Lo de la cabecera que se guarda en el historial. */
    private const CABECERA = [
        'cliente_nombre', 'cliente_documento', 'cliente_documento_tipo', 'cliente_direccion', 'cliente_telefono',
        'cliente_orden_exenta', 'cliente_constancia_exonerado', 'cliente_registro_sag', 'nota', 'comentarios',
        'bruto', 'descuento_legal', 'descuento_comercial', 'exonerado', 'exento', 'gravado_15', 'gravado_18',
        'isv_15', 'isv_18', 'total', 'a_cargo_del_seguro',
    ];

    /** Lo de cada renglón. */
    private const RENGLON = [
        'encabezado', 'cargo_id', 'codigo', 'descripcion', 'cantidad', 'precio_unitario', 'bruto', 'descuento_legal',
        'descuento_comercial', 'regimen_isv', 'tasa_isv', 'exento', 'gravado', 'isv', 'total',
    ];

    public function __construct(
        private readonly EmisorDeFactura $emisor,
        private readonly AnuladorDeCargo $anulador,
        private readonly RegistradorDeCargo $registrador,
        private readonly RegistradorDeAutorizacion $autorizaciones,
        private readonly ReceptorDeAbono $caja,
        private readonly RestriccionFiscalDeFactura $restriccion,
    ) {}

    public function editar(Factura $factura, CorreccionDeFactura $correccion, User $quien): ResultadoDeCorreccion
    {
        return DB::transaction(fn (): ResultadoDeCorreccion => $this->aplicar($factura, $correccion, $quien, soloVer: false));
    }

    /**
     * Cómo quedaría, sin guardar nada.
     *
     * Hace la corrección completa y la deshace. Así el número que se
     * muestra es el que después se guarda —con el descuento de ley, el
     * ISV y lo que pone el seguro—, y no una cuenta parecida.
     */
    public function simular(Factura $factura, CorreccionDeFactura $correccion, User $quien): ResultadoDeCorreccion
    {
        DB::beginTransaction();

        try {
            return $this->aplicar($factura, $correccion, $quien, soloVer: true);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Los cargos de la factura que se pueden corregir uno por uno: todos
     * menos los de una cirugía presupuestada.
     *
     * @return ColeccionDeModelos<int, Cargo>
     */
    public function cargosQueSeCorrigen(Factura $factura): ColeccionDeModelos
    {
        return $this->cargosDe($factura)
            ->filter(static fn (Cargo $cargo): bool => $cargo->presupuesto_id === null)
            ->values();
    }

    private function aplicar(Factura $factura, CorreccionDeFactura $correccion, User $quien, bool $soloVer): ResultadoDeCorreccion
    {
        /** @var Factura $bloqueada */
        $bloqueada = Factura::query()->whereKey($factura->id)->lockForUpdate()->firstOrFail();

        $this->restriccion->exigirQueSePuedaEditar($bloqueada);

        $version = (int) $bloqueada->ediciones()->max('version');

        if ($version !== $correccion->versionVista) {
            throw FacturaException::alguienLaCorrigioAntes($bloqueada->numero);
        }

        $motivo = TextoCanonico::parrafoEnMayusculas($correccion->motivo) ?? '';

        if (! $soloVer) {
            if (mb_strlen($motivo) < 10) {
                throw FacturaException::faltaElMotivoDeLaCorreccion();
            }

            if (! $correccion->papelEnElHospital) {
                throw FacturaException::faltaConfirmarElPapel();
            }
        }

        /** @var Cuenta $cuenta */
        $cuenta = Cuenta::query()->whereKey($bloqueada->cuenta_id)->lockForUpdate()->firstOrFail();

        if ($cuenta->estado !== EstadoCuenta::Cerrada) {
            throw FacturaException::laCuentaNoEstaFacturada($cuenta->numero, $cuenta->estado->etiqueta());
        }

        $detalle = $bloqueada->detalle()->get();
        $antes = $this->foto($bloqueada, array_values($detalle->map(self::comoRenglon(...))->all()));

        $cliente = $this->emisor->conElRtnDelPagador($cuenta, $correccion->cliente);

        /*
         * El motivo de la rebaja y el de quitar un cargo exigen texto; al
         * simular todavía no se escribió.
         */
        $porQue = mb_strlen($motivo) >= 10 ? $motivo : 'CORRECCION DE LA FACTURA';

        $cargos = $this->cargosDe($bloqueada);
        $plan = $this->plan($bloqueada, $cargos, $correccion);

        $movioRenglones = $plan['quitar'] !== [] || $plan['rehacer'] !== [] || $correccion->nuevos !== [];
        $movioPlata = $movioRenglones || $correccion->cubreElSeguro instanceof Monto;

        /** @var array<int, int> $reemplazos cargo nuevo ⇒ el que reemplaza */
        $reemplazos = [];
        $recibo = null;
        $saldo = $cuenta->saldoPendienteDelPaciente();

        if ($movioPlata) {
            $this->reabrir($cuenta, $movioRenglones);

            if ($movioRenglones) {
                [$cargos, $reemplazos] = $this->corregirLosCargos($bloqueada, $cuenta, $cargos, $plan, $correccion, $porQue, $quien);
            }

            if ($correccion->cubreElSeguro instanceof Monto) {
                $this->autorizaciones->registrar($cuenta, null, $correccion->cubreElSeguro, $quien);
            }

            $cuenta->refresh();
            $saldo = $cuenta->saldoPendienteDelPaciente();

            if ($saldo->mayorQue('0') && ! $soloVer) {
                $recibo = $this->cobrarLaDiferencia($bloqueada, $cuenta, $saldo, $correccion, $quien);
                $saldo = $cuenta->saldoPendienteDelPaciente();
            }

            $this->cerrarOtraVez($cuenta, $cargos);
        }

        $totales = $this->emisor->sumar($cargos);
        $lineas = $this->renglones($detalle, $cargos, $reemplazos);

        $this->exigirQueCuadre($bloqueada, $cargos, $lineas, $totales['total'], $cliente);

        $cabecera = $this->cabecera($bloqueada, $cuenta, $cliente, $totales, $correccion->nota, $movioPlata);

        $bloqueada->fill($cabecera + [
            'lineas' => count(array_filter($lineas, static fn (array $linea): bool => $linea['encabezado'] !== true)),
        ]);

        $despues = $this->foto($bloqueada, $lineas, $reemplazos);

        if (! $soloVer) {
            /* Con `==`: jsonb y PHP no garantizan el mismo orden de llaves. */
            if ($antes == $this->foto($bloqueada, $lineas)) {
                throw FacturaException::noHayNadaQueCorregir($bloqueada->numero);
            }

            $this->guardar($bloqueada, $lineas, $version + 1, $motivo, $antes, $despues, $quien);
        }

        return new ResultadoDeCorreccion(
            totalAntes: Decimal::de((string) $antes['cabecera']['total']),
            totalAhora: Decimal::de($totales['total']->redondeado(2)),
            aCargoDelSeguro: Decimal::de($bloqueada->a_cargo_del_seguro),
            saldoDelPaciente: $saldo,
            recibo: $recibo,
        );
    }

    // ── Los cargos ────────────────────────────────────────────────────

    /**
     * Los cargos que esta factura se llevó, en el orden del papel.
     *
     * ⚠️ También por `cuenta_id`: `cargos` está particionada y
     * `factura_lineas.cargo_id` no tiene FK.
     *
     * @return ColeccionDeModelos<int, Cargo>
     */
    private function cargosDe(Factura $factura): ColeccionDeModelos
    {
        $detalle = $factura->detalle()->get();

        foreach ($detalle as $linea) {
            if ($linea->cargo_id === null) {
                throw FacturaException::unRenglonSinCargo($linea->descripcion);
            }
        }

        $ids = $detalle->pluck('cargo_id')->unique()->values();

        /** @var ColeccionDeModelos<int, Cargo> $cargos */
        $cargos = Cargo::query()
            ->with(['item', 'presentacion', 'almacen', 'lote'])
            ->where('cuenta_id', $factura->cuenta_id)
            ->whereIn('id', $ids)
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
     * @return array{quitar: list<Cargo>, rehacer: list<array{cargo: Cargo, linea: LineaCorregida}>}
     */
    private function plan(Factura $factura, ColeccionDeModelos $cargos, CorreccionDeFactura $correccion): array
    {
        $pedidas = [];

        foreach ($correccion->renglones as $linea) {
            $cargo = $cargos->firstWhere('id', $linea->cargoId);

            /* El id llega del navegador: que sea de esta factura se verifica acá. */
            if (! $cargo instanceof Cargo || $cargo->presupuesto_id !== null || isset($pedidas[$cargo->id])) {
                throw FacturaException::eseRenglonNoSeCorrige();
            }

            $pedidas[$cargo->id] = $linea;
        }

        $quitar = [];
        $rehacer = [];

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
            }
        }

        if (count($quitar) === $cargos->count() && $correccion->nuevos === []) {
            throw FacturaException::quedariaSinRenglones($factura->numero);
        }

        return ['quitar' => $quitar, 'rehacer' => $rehacer];
    }

    private function cambio(Cargo $cargo, LineaCorregida $linea): bool
    {
        $papel = $this->emisor->renglonDelCargo($cargo);

        return ! self::iguales($papel['cantidad'], $linea->cantidad, 4)
            || ! self::iguales($papel['precio_unitario'], $linea->precio, 4)
            || ! self::iguales($cargo->descuento_comercial, $linea->descuento, 2)
            || $cargo->regimen_isv !== $linea->regimen;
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
     * @param array{quitar: list<Cargo>, rehacer: list<array{cargo: Cargo, linea: LineaCorregida}>} $plan
     *
     * @return array{0: ColeccionDeModelos<int, Cargo>, 1: array<int, int>}
     */
    private function corregirLosCargos(
        Factura $factura,
        Cuenta $cuenta,
        ColeccionDeModelos $cargos,
        array $plan,
        CorreccionDeFactura $correccion,
        string $porQue,
        User $quien,
    ): array {
        $tocados = [...$plan['quitar'], ...array_column($plan['rehacer'], 'cargo')];

        /*
         * Solo los que cambian vuelven a `pendiente`: es el único estado
         * desde el que `AnuladorDeCargo` acepta anular. Los demás siguen
         * `facturado` todo el tiempo.
         */
        $this->pasarA($cuenta, array_map(static fn (Cargo $cargo): int => $cargo->id, $tocados), EstadoCargo::Facturado, EstadoCargo::Pendiente);

        $motivoDelCargo = mb_substr('Corrección de la factura '.$factura->numero.': '.$porQue, 0, 200);

        /*
         * Todas las anulaciones primero y las altas después: lo que se
         * devuelve al estante alcanza para lo que se vuelve a sacar.
         */
        foreach ($tocados as $cargo) {
            $this->anulador->anular($cargo->refresh(), $motivoDelCargo);
        }

        $ids = $cargos->pluck('id')->diff(array_map(static fn (Cargo $cargo): int => $cargo->id, $tocados))->values()->all();
        $reemplazos = [];

        foreach ($plan['rehacer'] as ['cargo' => $cargo, 'linea' => $linea]) {
            foreach ($this->registrador->registrar($cuenta, $this->laMismaCorregida($cargo, $linea, $porQue, $quien)) as $nuevo) {
                $ids[] = $nuevo->id;
                $reemplazos[$nuevo->id] = $cargo->id;
            }
        }

        foreach ($correccion->nuevos as $linea) {
            foreach ($this->registrador->registrar($cuenta, $this->unaNueva($factura, $linea, $porQue, $quien)) as $nuevo) {
                $ids[] = $nuevo->id;
            }
        }

        /** @var ColeccionDeModelos<int, Cargo> $quedaron */
        $quedaron = Cargo::query()
            ->with(['item', 'presentacion'])
            ->where('cuenta_id', $cuenta->id)
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get();

        return [$quedaron, $reemplazos];
    }

    /**
     * El mismo cargo —producto, lote, estante, médico, fecha y texto— con
     * lo que se corrigió.
     */
    private function laMismaCorregida(Cargo $cargo, LineaCorregida $linea, string $porQue, User $quien): LineaDeCargo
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

        if ($cambioLaCantidad || $cambioElPrecio) {
            /*
             * Si el precio no se tocó, el exacto: la caja de L 25.00 de
             * catorce tabletas no es 14 × 1.7857.
             */
            $unitario = $cambioElPrecio && $linea->precio instanceof Decimal
                ? $linea->precio
                : Decimal::de($cargo->bruto)->entre($enElPapel);

            $corregido = Monto::de($unitario->por($linea->cantidad)->entre($cantidad));
        }

        $mismaRebaja = self::iguales($cargo->descuento_comercial, $linea->descuento, 2);
        $hayRebaja = $linea->descuento->mayorQue('0');

        return new LineaDeCargo(
            item: $item,
            cantidad: $cantidad,
            claveIdempotencia: (string) Str::uuid(),
            almacen: $cargo->almacen_id === null ? null : $cargo->almacen,
            lote: $cargo->lote_id === null ? null : $cargo->lote,
            descuentoComercial: $hayRebaja ? Monto::de($linea->descuento->redondeado(2)) : null,
            motivoDescuento: $hayRebaja ? ($mismaRebaja ? $cargo->motivo_descuento ?? $porQue : mb_substr($porQue, 0, 200)) : null,
            autorizadoPor: $hayRebaja ? ($mismaRebaja ? $cargo->autorizado_por ?? $quien->id : $quien->id) : null,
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
            regimenIsv: $linea->regimen,
        );
    }

    private function unaNueva(Factura $factura, LineaCorregida $linea, string $porQue, User $quien): LineaDeCargo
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

        $hayRebaja = $linea->descuento->mayorQue('0');

        return new LineaDeCargo(
            item: $item,
            cantidad: $cantidad,
            claveIdempotencia: (string) Str::uuid(),
            almacen: $linea->almacen,
            descuentoComercial: $hayRebaja ? Monto::de($linea->descuento->redondeado(2)) : null,
            motivoDescuento: $hayRebaja ? mb_substr($porQue, 0, 200) : null,
            autorizadoPor: $hayRebaja ? $quien->id : null,

            /*
             * Con la fecha de la factura y no la de hoy: es algo que se le
             * dio al paciente antes de emitirla, y el precio y el
             * descuento de ley son los de ese día (§8.5-3).
             */
            ocurridoEn: $factura->emitida_en,
            medicoId: $linea->medicoId,
            presentacion: $linea->presentacion,
            envases: $linea->presentacion instanceof ItemPresentacion ? $linea->cantidad : null,
            descuentoDeLaCuenta: $hayRebaja ? AplicadorDeDescuentoDeLaCuenta::rubroDe($item) : null,
            precioCorregido: $linea->precio instanceof Decimal
                ? Monto::de($linea->precio->por($linea->cantidad)->entre($cantidad))
                : null,
            regimenIsv: $linea->regimen,
        );
    }

    /**
     * @param list<int> $ids
     */
    private function pasarA(Cuenta $cuenta, array $ids, EstadoCargo $desde, EstadoCargo $hasta): void
    {
        if ($ids === []) {
            return;
        }

        Cargo::query()
            ->where('cuenta_id', $cuenta->id)
            ->whereIn('id', $ids)
            ->where('estado', $desde->value)
            ->update(['estado' => $hasta->value]);
    }

    // ── La cuenta ─────────────────────────────────────────────────────

    /**
     * Abre la cuenta por lo que dura la transacción: ni los cargos ni los
     * abonos entran en una cerrada.
     */
    private function reabrir(Cuenta $cuenta, bool $movioRenglones): void
    {
        /* `cuentas_una_abierta_por_encuentro`: mejor un aviso que un error de índice. */
        $otra = Cuenta::query()
            ->where('encuentro_id', $cuenta->encuentro_id)
            ->whereKeyNot($cuenta->id)
            ->where('estado', EstadoCuenta::Abierta->value)
            ->first();

        if ($otra instanceof Cuenta) {
            throw FacturaException::hayOtraCuentaAbierta($otra->numero);
        }

        $cuenta->forceFill(['estado' => EstadoCuenta::Abierta->value])->save();

        if ($movioRenglones) {
            $cuenta->load(['encuentro', 'convenio']);
        }
    }

    private function cobrarLaDiferencia(
        Factura $factura,
        Cuenta $cuenta,
        Decimal $saldo,
        CorreccionDeFactura $correccion,
        User $quien,
    ): Abono {
        if (! $correccion->cobrarCon instanceof FormaDePago) {
            throw FacturaException::alCorregirFaltaCobrar($saldo->redondeado(2));
        }

        return $this->caja->recibir(
            cuenta: $cuenta,
            medios: [new MedioDePago(
                $correccion->cobrarCon,
                $saldo,
                $correccion->cobrarCon->exigeBanco() ? $correccion->banco : null,
            )],
            quienRecibe: $quien,
            nota: 'Diferencia por corregir la factura '.$factura->numero.'.',
        );
    }

    /**
     * `cerrada_en` y `cerrada_por` no se tocaron: la cuenta se cerró el
     * día que se facturó, no hoy.
     *
     * @param ColeccionDeModelos<int, Cargo> $cargos
     */
    private function cerrarOtraVez(Cuenta $cuenta, ColeccionDeModelos $cargos): void
    {
        $this->pasarA(
            $cuenta,
            array_values($cargos->map(static fn (Cargo $cargo): int => $cargo->id)->all()),
            EstadoCargo::Pendiente,
            EstadoCargo::Facturado,
        );

        $cuenta->forceFill(['estado' => EstadoCuenta::Cerrada->value])->save();
    }

    // ── La factura ────────────────────────────────────────────────────

    /**
     * Los renglones del papel: los que no cambiaron salen como estaban
     * —la cirugía desglosada incluida—, y los demás se arman desde su
     * cargo. En orden alfabético, como al emitir.
     *
     * @param ColeccionDeModelos<int, FacturaLinea> $detalle
     * @param ColeccionDeModelos<int, Cargo> $cargos
     * @param array<int, int> $reemplazos
     *
     * @return list<array<string, mixed>>
     */
    private function renglones(ColeccionDeModelos $detalle, ColeccionDeModelos $cargos, array $reemplazos): array
    {
        $ordenados = $cargos->sort(
            static fn (Cargo $uno, Cargo $otro): int => NormalizadorDeTexto::compararAlfabetico($uno->texto, $otro->texto)
                ?: ($reemplazos[$uno->id] ?? $uno->id) <=> ($reemplazos[$otro->id] ?? $otro->id),
        );

        $lineas = [];

        foreach ($ordenados as $cargo) {
            $comoEstaban = $detalle->where('cargo_id', $cargo->id);

            if ($comoEstaban->isEmpty()) {
                $lineas[] = $this->emisor->renglonDelCargo($cargo);

                continue;
            }

            foreach ($comoEstaban as $linea) {
                $lineas[] = self::comoRenglon($linea);
            }
        }

        return $lineas;
    }

    /**
     * @return array<string, mixed>
     */
    private static function comoRenglon(FacturaLinea $linea): array
    {
        $renglon = [];

        foreach (self::RENGLON as $columna) {
            $valor = $linea->getAttribute($columna);
            $renglon[$columna] = $valor instanceof BackedEnum ? $valor->value : $valor;
        }

        return $renglon;
    }

    /**
     * @param ColeccionDeModelos<int, Cargo> $cargos
     * @param list<array<string, mixed>> $lineas
     */
    private function exigirQueCuadre(
        Factura $factura,
        ColeccionDeModelos $cargos,
        array $lineas,
        Decimal $total,
        ClienteDeFactura $cliente,
    ): void {
        $this->emisor->exigirDocumentoSiCorresponde($cliente, $total);

        $hayExonerado = $cargos->contains(static fn (Cargo $cargo): bool => $cargo->regimen_isv === RegimenIsv::Exonerado);

        if ($hayExonerado && trim((string) $cliente->constanciaExonerado) === '') {
            throw FacturaException::faltaLaConstancia();
        }

        $suma = Decimal::cero();

        foreach ($lineas as $linea) {
            $valor = $linea['total'] ?? null;
            $suma = $suma->sumar(is_string($valor) ? $valor : '0');
        }

        /* Lo que la base no puede verificar con un CHECK: son dos tablas. */
        if ($suma->redondeado(2) !== $total->redondeado(2)) {
            throw FacturaException::losRenglonesNoSuman($factura->numero);
        }
    }

    /**
     * Las columnas de la cabecera que cambian. Si no se movió plata, los
     * montos ni se mencionan: corregir un nombre no recalcula nada.
     *
     * @param array<string, Decimal> $totales
     *
     * @return array<string, mixed>
     */
    private function cabecera(
        Factura $factura,
        Cuenta $cuenta,
        ClienteDeFactura $cliente,
        array $totales,
        ?string $nota,
        bool $movioPlata,
    ): array {
        $columnas = $cliente->paraGuardar();
        $columnas['nota'] = TextoCanonico::parrafoEnMayusculas($nota);

        if ($movioPlata || $columnas['nota'] !== $factura->nota) {
            $columnas['comentarios'] = $this->emisor->comentariosDe($cuenta, $totales['total'], $nota);
        }

        if (! $movioPlata) {
            return $columnas;
        }

        foreach ($totales as $columna => $valor) {
            $columnas[$columna] = $valor->redondeado(2);
        }

        $columnas['a_cargo_del_seguro'] = $this->emisor->aCargoDelSeguro($cuenta, $totales['total'])->redondeado(2);

        return $columnas;
    }

    // ── El historial ──────────────────────────────────────────────────

    /**
     * La factura entera como queda escrita en el historial.
     *
     * @param list<array<string, mixed>> $lineas
     * @param array<int, int> $reemplazos
     *
     * @return array{cabecera: array<string, string|null>, lineas: list<array<string, string|int|bool|null>>}
     */
    private function foto(Factura $factura, array $lineas, array $reemplazos = []): array
    {
        $cabecera = [];

        foreach (self::CABECERA as $columna) {
            $valor = $factura->getAttribute($columna);
            $valor = $valor instanceof BackedEnum ? $valor->value : $valor;
            $cabecera[$columna] = is_scalar($valor) ? (string) $valor : null;
        }

        $fotos = [];

        foreach ($lineas as $linea) {
            $fila = [];

            foreach (self::RENGLON as $columna) {
                $valor = $linea[$columna] ?? null;

                /*
                 * El motor escribe la tasa como «0» y la base la devuelve
                 * «0.0000»: sin igualarlas, un renglón sin tocar saldría
                 * como cambiado.
                 */
                if (in_array($columna, ['cantidad', 'precio_unitario', 'tasa_isv'], true) && is_numeric($valor)) {
                    $valor = Decimal::de((string) $valor)->redondeado(4);
                }

                $fila[$columna] = is_scalar($valor) && ! is_float($valor) ? $valor : null;
            }

            $cargo = $fila['cargo_id'];

            if (is_int($cargo) && isset($reemplazos[$cargo])) {
                $fila['reemplaza_a'] = $reemplazos[$cargo];
            }

            $fotos[] = $fila;
        }

        return ['cabecera' => $cabecera, 'lineas' => $fotos];
    }

    /**
     * 🔴 Primero el historial y después la factura: los triggers
     * `facturas_inmutables` y `factura_lineas_fijas` rechazan el cambio si
     * la fila no está.
     *
     * @param list<array<string, mixed>> $lineas
     * @param array{cabecera: array<string, string|null>, lineas: list<array<string, string|int|bool|null>>} $antes
     * @param array{cabecera: array<string, string|null>, lineas: list<array<string, string|int|bool|null>>} $despues
     */
    private function guardar(
        Factura $factura,
        array $lineas,
        int $version,
        string $motivo,
        array $antes,
        array $despues,
        User $quien,
    ): void {
        $edicion = FacturaEdicion::query()->forceCreate([
            'sede_id'              => $factura->sede_id,
            'factura_id'           => $factura->id,
            'version'              => $version,
            'motivo'               => mb_substr($motivo, 0, 300),
            'papel_en_el_hospital' => true,
            'antes'                => $antes,
            'despues'              => $despues,
            'total_antes'          => $antes['cabecera']['total'],
            'total_despues'        => $despues['cabecera']['total'],
            'editada_en'           => now(),
            'editada_por'          => $quien->id,
        ]);

        $this->abrirLaCorreccion((string) $edicion->id);

        $factura->save();
        $factura->detalle()->delete();

        $orden = 1;

        foreach ($lineas as $linea) {
            $factura->detalle()->create(['orden' => $orden++] + $linea);
        }

        /* Cerrada apenas termina: lo que venga después en la transacción ya no pasa. */
        $this->abrirLaCorreccion('');
    }

    private function abrirLaCorreccion(string $id): void
    {
        DB::select("SELECT set_config('sihla.edicion_factura', ?, true)", [$id]);
    }
}
