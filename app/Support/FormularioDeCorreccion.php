<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoIdentificador;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\CargoException;
use App\Domain\Exceptions\FacturaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\CorreccionDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaCorregida;
use App\Domain\ValueObjects\Monto;
use App\Models\Almacen;
use App\Models\Cargo;
use App\Models\Convenio;
use App\Models\Factura;
use App\Models\FacturaBorrador;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Medico;
use App\Services\ConsultorDeExistencias;
use App\Services\EmisorDeBorrador;
use App\Services\EmisorDeFactura;
use App\Services\FormasDeCobro;
use Illuminate\Database\Eloquent\Collection as ColeccionDeModelos;

/**
 * El puente entre la pantalla del borrador y el motor (ADR-0010).
 *
 * Vive acá y no en la página: PHPStan no analiza
 * las páginas de los Resources, y lo que traduce lo tecleado a plata tiene
 * que estar analizado y probado.
 */
final class FormularioDeCorreccion
{
    /** Lo que se guarda de la pantalla. Lo demás se descarta. */
    private const CAMPOS = [
        'cliente_nombre', 'cliente_documento_tipo', 'cliente_documento', 'cliente_direccion', 'cliente_telefono',
        'cliente_orden_exenta', 'cliente_constancia_exonerado', 'cliente_registro_sag', 'nota', 'cubre_el_seguro',
        'renglones', 'nuevos', 'cargos_vistos',
    ];

    /** Lo de cada renglón que sí se teclea. */
    private const TECLEADO = ['cantidad', 'precio', 'descuento', 'regimen_isv'];

    /**
     * Lo que se ve al abrir el borrador: los cargos de hoy, con lo que se
     * haya guardado encima.
     *
     * Lo que se le cargó a la cuenta después de guardar aparece como un
     * renglón más; lo que se quitó del borrador sigue quitado.
     *
     * @return array<string, mixed>
     */
    public static function llenar(FacturaBorrador $borrador): array
    {
        $emisor = app(EmisorDeFactura::class);
        $guardado = $borrador->datos ?? [];
        $vistos = self::ids($guardado['cargos_vistos'] ?? null);
        $guardados = [];

        foreach (self::filas($guardado['renglones'] ?? null) as $fila) {
            if (is_numeric($fila['cargo_id'] ?? null)) {
                $guardados[(int) $fila['cargo_id']] = $fila;
            }
        }

        $cargos = app(EmisorDeBorrador::class)->cargosDe($borrador);
        $renglones = [];

        $deUnoEnUno = $cargos
            ->filter(static fn (Cargo $cargo): bool => $cargo->presupuesto_id === null)
            ->sort(static fn (Cargo $uno, Cargo $otro): int => NormalizadorDeTexto::compararAlfabetico($uno->texto, $otro->texto)
                ?: $uno->id <=> $otro->id);

        foreach ($deUnoEnUno as $cargo) {
            $tecleado = $guardados[$cargo->id] ?? null;

            if ($tecleado === null && in_array($cargo->id, $vistos, true)) {
                continue;
            }

            $papel = $emisor->renglonDelCargo($cargo);
            $bruto = Decimal::de($cargo->bruto);

            $renglones[] = array_merge([
                'cargo_id'    => $cargo->id,
                'descripcion' => $cargo->texto,
                'cantidad'    => self::sinCerosDeMas($papel['cantidad']),
                'precio'      => self::sinCerosDeMas($papel['precio_unitario'], 2),
                'descuento'   => $cargo->descuento_comercial,
                'regimen_isv' => $cargo->regimen_isv->value,
                'ley'         => $bruto->esCero() ? '0' : Decimal::de($cargo->descuento_legal)->entre($bruto)->exacto(),
            ], array_intersect_key($tecleado ?? [], array_flip(self::TECLEADO)));
        }

        return array_merge(
            self::cliente($borrador),
            ['nuevos' => [], 'cubre_el_seguro' => null],
            array_intersect_key($guardado, array_flip(self::CAMPOS)),
            [
                'renglones'     => $renglones,
                'cargos_vistos' => array_values($cargos->map(static fn (Cargo $cargo): int => $cargo->id)->all()),
            ],
        );
    }

    /**
     * Los datos del cliente con que arranca: los de la factura que
     * corrige o, en una cuenta sin facturar, los que propone la caja.
     *
     * @return array<string, string|null>
     */
    private static function cliente(FacturaBorrador $borrador): array
    {
        $factura = $borrador->factura_id === null ? null : $borrador->factura;

        if ($factura instanceof Factura) {
            return [
                'cliente_nombre'               => $factura->cliente_nombre,
                'cliente_documento_tipo'       => $factura->cliente_documento_tipo?->value,
                'cliente_documento'            => $factura->cliente_documento,
                'cliente_direccion'            => $factura->cliente_direccion,
                'cliente_telefono'             => $factura->cliente_telefono,
                'cliente_orden_exenta'         => $factura->cliente_orden_exenta,
                'cliente_constancia_exonerado' => $factura->cliente_constancia_exonerado,
                'cliente_registro_sag'         => $factura->cliente_registro_sag,
                'nota'                         => $factura->nota,
            ];
        }

        $convenio = $borrador->cuenta->convenio;
        $delSeguro = $convenio instanceof Convenio && $convenio->tipo->facturaANombreDelSeguro();

        return [
            'cliente_nombre'               => $delSeguro ? $convenio->nombre : ClienteDeFactura::consumidorFinal()->nombre,
            'cliente_documento_tipo'       => $delSeguro ? TipoIdentificador::Rtn->value : null,
            'cliente_documento'            => $delSeguro ? $convenio->rtn : null,
            'cliente_direccion'            => null,
            'cliente_telefono'             => null,
            'cliente_orden_exenta'         => null,
            'cliente_constancia_exonerado' => null,
            'cliente_registro_sag'         => null,
            'nota'                         => null,
        ];
    }

    /**
     * @param array<string, mixed> $datos
     *
     * @return array<string, mixed>
     */
    public static function soloLoDelBorrador(array $datos): array
    {
        $limpio = array_intersect_key($datos, array_flip(self::CAMPOS));
        $limpio['renglones'] = self::filas($limpio['renglones'] ?? null);
        $limpio['nuevos'] = self::filas($limpio['nuevos'] ?? null);

        return $limpio;
    }

    /**
     * Lo tecleado, convertido en algo que el motor entiende.
     *
     * @param array<string, mixed> $datos
     *
     * @throws FacturaException
     * @throws CargoException
     */
    public static function leer(FacturaBorrador $borrador, array $datos): CorreccionDeFactura
    {
        $renglones = [];
        $nuevos = [];

        foreach (self::filas($datos['renglones'] ?? null) as $fila) {
            $renglones[] = self::renglon($fila);
        }

        foreach (self::filas($datos['nuevos'] ?? null) as $fila) {
            $nuevos[] = self::nuevo($borrador, $fila);
        }

        $documento = self::texto($datos['cliente_documento'] ?? null);

        $seguro = self::texto($datos['cubre_el_seguro'] ?? null) === null
            ? null
            : self::numero($datos['cubre_el_seguro'], 'lo que pone el seguro');

        return new CorreccionDeFactura(
            cliente: new ClienteDeFactura(
                nombre: self::texto($datos['cliente_nombre'] ?? null) ?? '',
                documento: $documento,
                tipoDocumento: $documento === null
                    ? null
                    : TipoIdentificador::tryFrom(self::texto($datos['cliente_documento_tipo'] ?? null) ?? ''),
                direccion: self::texto($datos['cliente_direccion'] ?? null),
                telefono: self::texto($datos['cliente_telefono'] ?? null),
                ordenExenta: self::texto($datos['cliente_orden_exenta'] ?? null),
                constanciaExonerado: self::texto($datos['cliente_constancia_exonerado'] ?? null),
                registroSag: self::texto($datos['cliente_registro_sag'] ?? null),
            ),
            renglones: $renglones,
            nuevos: $nuevos,
            cargosVistos: self::ids($datos['cargos_vistos'] ?? null),
            nota: self::texto($datos['nota'] ?? null),
            cubreElSeguro: $seguro instanceof Decimal ? Monto::de($seguro->redondeado(2)) : null,
        );
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $ids): array
    {
        return array_values(array_map('intval', array_filter(is_array($ids) ? $ids : [], 'is_numeric')));
    }

    /**
     * Cuánto da un renglón mientras se escribe. Es una estimación para la
     * fila; el total exacto lo da «Calcular», que corre el motor.
     */
    public static function importe(mixed $cantidad, mixed $precio, mixed $descuento, mixed $ley, mixed $regimen): ?Decimal
    {
        $cuantos = NumeroDeFormulario::aDecimal($cantidad);
        $aCuanto = NumeroDeFormulario::aDecimal($precio);
        $tasa = RegimenIsv::tryFrom(is_string($regimen) ? $regimen : '');

        if (! $cuantos instanceof Decimal || ! $aCuanto instanceof Decimal || ! $tasa instanceof RegimenIsv) {
            return null;
        }

        $bruto = Decimal::de($cuantos->por($aCuanto)->redondeado(2));
        $deLey = Decimal::de($bruto->por(is_string($ley) && is_numeric($ley) ? $ley : '0')->redondeado(2));
        $neto = $bruto->restar($deLey)->restar(NumeroDeFormulario::aDecimal($descuento) ?? Decimal::cero());

        return Decimal::de($neto->sumar($neto->por($tasa->tasaComoTexto()))->redondeado(2));
    }

    /**
     * La rebaja que le toca a la cantidad o al precio nuevos: si eran diez
     * con L 10 y ahora son cinco, L 5. Se puede volver a escribir.
     */
    public static function rebajaEnProporcion(mixed $rebaja, mixed $antes, mixed $ahora): ?string
    {
        $era = NumeroDeFormulario::aDecimal($antes);
        $es = NumeroDeFormulario::aDecimal($ahora);
        $monto = NumeroDeFormulario::aDecimal($rebaja);

        if (! $era instanceof Decimal || ! $es instanceof Decimal || ! $monto instanceof Decimal
            || $era->esCero() || $monto->esCero()) {
            return null;
        }

        return $monto->por($es)->entre($era)->redondeado(2);
    }

    /**
     * Las cirugías presupuestadas, que se ven y no se cambian.
     *
     * @return list<string>
     */
    public static function paquetes(FacturaBorrador $borrador): array
    {
        $paquetes = [];

        foreach (app(EmisorDeBorrador::class)->cargosDe($borrador) as $cargo) {
            if ($cargo->presupuesto_id !== null) {
                $paquetes[] = $cargo->texto.' · L '.number_format((float) $cargo->total, 2);
            }
        }

        return $paquetes;
    }

    // ── Lo que ofrecen los selectores del renglón nuevo ───────────────

    public static function item(mixed $id): ?Item
    {
        return is_numeric($id) ? Item::query()->find((int) $id) : null;
    }

    /**
     * Sin los paquetes: una cirugía entra a la cuenta por su presupuesto.
     *
     * @return array<int, string>
     */
    public static function buscarItems(string $texto): array
    {
        return Item::buscar($texto, soloVigentes: true, soloDelRol: true, soloLoQueSeCobra: true, sinPaquetes: true)
            ->mapWithKeys(static fn (Item $item): array => [(int) $item->id => $item->etiqueta()])
            ->all();
    }

    /**
     * Suelto o por envase sin abrir.
     *
     * @return array<string, string>
     */
    public static function formas(?Item $item): array
    {
        if (! $item instanceof Item) {
            return [];
        }

        $presentaciones = self::presentaciones($item);
        $formas = app(FormasDeCobro::class);
        $opciones = [];

        foreach ($formas->de($item, $presentaciones) as $clave) {
            if ($clave === FormasDeCobro::SUELTA) {
                $opciones[$clave] = $item->unidad_dispensacion_id === null ? 'UNIDAD' : $item->unidadDispensacion->nombre;
            }

            $envase = $formas->presentacionDe($clave, $presentaciones);

            if ($envase instanceof ItemPresentacion) {
                $opciones[$clave] = $envase->unidad->codigo.' X '
                    .ItemPresentacion::sinCerosDeMas((string) $envase->unidades_por_presentacion);
            }
        }

        return $opciones;
    }

    /**
     * De qué estante sale, con lo que hay en cada uno.
     *
     * @return array<int, string>
     */
    public static function estantes(?Item $item, int $sedeId): array
    {
        if (! $item instanceof Item || ! $item->mueveInventario()) {
            return [];
        }

        $opciones = [];

        /** @var ColeccionDeModelos<int, Almacen> $almacenes */
        $almacenes = AlmacenesDelUsuario::elegibles()->vigentes()->where('sede_id', $sedeId)->orderBy('nombre')->get();

        foreach ($almacenes as $almacen) {
            $hay = app(ConsultorDeExistencias::class)->totalEn($item, $almacen);

            if ($item->tieneStockInfinito()) {
                $opciones[(int) $almacen->id] = $almacen->nombre;
            } elseif ($hay->mayorQue('0')) {
                $opciones[(int) $almacen->id] = $almacen->nombre.' · hay '.self::sinCerosDeMas($hay->redondeado(4));
            }
        }

        return $opciones;
    }

    public static function pideMedico(?Item $item): bool
    {
        return $item instanceof Item && $item->tipo === TipoItem::Honorario && ! $item->esHonorarioDelPersonal();
    }

    /**
     * @return array<int, string>
     */
    public static function medicos(): array
    {
        return Medico::query()
            ->with('especialidad')
            ->vigentes()
            ->orderBy('nombre')
            ->get()
            ->mapWithKeys(static fn (Medico $medico): array => [(int) $medico->id => $medico->etiqueta()])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function regimenes(): array
    {
        $opciones = [];

        foreach (RegimenIsv::cases() as $regimen) {
            $opciones[$regimen->value] = $regimen->etiqueta();
        }

        return $opciones;
    }

    /**
     * @return array<string, string>
     */
    public static function bancos(): array
    {
        $configurados = config('sihla.caja.bancos');
        $nombres = is_array($configurados) ? array_values(array_filter($configurados, 'is_string')) : [];

        return array_combine($nombres, $nombres);
    }

    // ── De la fila al motor ───────────────────────────────────────────

    /**
     * @param array<array-key, mixed> $fila
     */
    private static function renglon(array $fila): LineaCorregida
    {
        $cargo = $fila['cargo_id'] ?? null;
        $regimen = RegimenIsv::tryFrom(self::texto($fila['regimen_isv'] ?? null) ?? '');

        if (! is_numeric($cargo) || ! $regimen instanceof RegimenIsv) {
            throw FacturaException::eseRenglonNoSeCorrige();
        }

        return LineaCorregida::delCargo(
            cargoId: (int) $cargo,
            cantidad: self::numero($fila['cantidad'] ?? null, 'la cantidad'),
            precio: self::numero($fila['precio'] ?? null, 'el precio'),
            descuento: self::numero($fila['descuento'] ?? null, 'el descuento', vacioEsCero: true),
            regimen: $regimen,
        );
    }

    /**
     * @param array<array-key, mixed> $fila
     */
    private static function nuevo(FacturaBorrador $borrador, array $fila): LineaCorregida
    {
        $item = self::item($fila['item_id'] ?? null);

        if (! $item instanceof Item) {
            throw FacturaException::faltaElProductoDelRenglon();
        }

        $forma = self::texto($fila['forma'] ?? null);

        /* Solo los estantes de la sede que esta persona puede usar: el id llega del navegador. */
        $almacen = is_numeric($fila['almacen_id'] ?? null) && $item->mueveInventario()
            ? AlmacenesDelUsuario::elegibles()->where('sede_id', $borrador->sede_id)->find((int) $fila['almacen_id'])
            : null;

        return LineaCorregida::nueva(
            item: $item,
            cantidad: self::numero($fila['cantidad'] ?? null, 'la cantidad'),
            precio: self::texto($fila['precio'] ?? null) === null ? null : self::numero($fila['precio'], 'el precio'),
            descuento: self::numero($fila['descuento'] ?? null, 'el descuento', vacioEsCero: true),
            regimen: RegimenIsv::tryFrom(self::texto($fila['regimen_isv'] ?? null) ?? ''),
            presentacion: app(FormasDeCobro::class)->presentacionDe($forma, self::presentaciones($item)),
            almacen: $almacen instanceof Almacen ? $almacen : null,
            medicoId: self::pideMedico($item) && is_numeric($fila['medico_id'] ?? null) ? (int) $fila['medico_id'] : null,
        );
    }

    /**
     * @return ColeccionDeModelos<int, ItemPresentacion>
     */
    private static function presentaciones(Item $item): ColeccionDeModelos
    {
        return ItemPresentacion::query()
            ->with('unidad')
            ->where('item_id', $item->id)
            ->orderBy('unidades_por_presentacion')
            ->get();
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function filas(mixed $filas): array
    {
        return is_array($filas) ? array_values(array_filter($filas, 'is_array')) : [];
    }

    private static function texto(mixed $valor): ?string
    {
        if ($valor instanceof RegimenIsv || $valor instanceof FormaDePago || $valor instanceof TipoIdentificador) {
            return $valor->value;
        }

        if (! is_string($valor) && ! is_int($valor) && ! is_float($valor)) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    /**
     * Si no se entiende, se dice cuál: nunca se asume un cero.
     */
    private static function numero(mixed $valor, string $deQue, bool $vacioEsCero = false): Decimal
    {
        if ($vacioEsCero && self::texto($valor) === null) {
            return Decimal::cero();
        }

        return NumeroDeFormulario::aDecimal($valor) ?? throw FacturaException::noSeEntiendeElNumero($deQue);
    }

    private static function sinCerosDeMas(mixed $numero, int $minimos = 0): string
    {
        $texto = is_string($numero) && is_numeric($numero) ? $numero : '0';

        if (! str_contains($texto, '.')) {
            return $texto;
        }

        [$enteros, $decimales] = explode('.', $texto, 2);
        $decimales = str_pad(rtrim($decimales, '0'), $minimos, '0');

        return $decimales === '' ? $enteros : $enteros.'.'.$decimales;
    }
}
