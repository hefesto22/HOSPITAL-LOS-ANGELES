<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RubroDeDescuento;
use App\Domain\Enums\TipoIdentificador;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\CargoException;
use App\Domain\Exceptions\FacturaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\CorreccionDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\DescuentoDelBorrador;
use App\Domain\ValueObjects\LineaCorregida;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\RenglonDeCuenta;
use App\Models\Almacen;
use App\Models\Cargo;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\FacturaBorrador;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Medico;
use App\Models\PrincipioActivo;
use App\Services\AplicadorDeDescuentoDeFarmacia;
use App\Services\AplicadorDeDescuentoDeLaCuenta;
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
        'descuentos', 'renglones', 'nuevos', 'cargos_vistos',
    ];

    /** Lo de cada renglón que sí se teclea. El impuesto lo trae el producto y el descuento sale de los tres de la cuenta. */
    private const TECLEADO = ['cantidad', 'precio'];

    /** Los de la sección «Descuentos», iguales a los de la cuenta. */
    public const DESCUENTOS = ['farmacia', 'servicios', 'honorarios'];

    /** Lo que además se elige en un renglón nuevo. */
    private const DEL_NUEVO = ['item_id', 'forma', 'almacen_id', 'medico_id'];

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
            $comoSeLee = RenglonDeCuenta::de(collect([$cargo]));

            $renglones[] = array_merge([
                'cargo_id'    => $cargo->id,
                'descripcion' => $comoSeLee->titulo(),
                'de_quien'    => $comoSeLee->deQuien(),
                'tipo'        => $comoSeLee->tipo()?->value,
                'unidad'      => $comoSeLee->unidad,
                'cantidad'    => self::sinCerosDeMas($papel['cantidad']),
                'precio'      => self::sinCerosDeMas($papel['precio_unitario'], 2),
            ], array_intersect_key($tecleado ?? [], array_flip(self::TECLEADO)));
        }

        return array_merge(
            self::cliente($borrador),
            ['cubre_el_seguro' => null, 'descuentos' => self::descuentosDe($borrador->cuenta)],
            array_intersect_key($guardado, array_flip(self::CAMPOS)),
            [
                'renglones'     => $renglones,
                'nuevos'        => self::conSuNombre(self::filas($guardado['nuevos'] ?? null)),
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
        $limpio['descuentos'] = self::soloLosDescuentos($limpio['descuentos'] ?? null);
        $limpio['renglones'] = self::soloEstas(self::filas($limpio['renglones'] ?? null), ['cargo_id', ...self::TECLEADO]);
        $limpio['nuevos'] = self::soloEstas(self::filas($limpio['nuevos'] ?? null), [...self::DEL_NUEVO, ...self::TECLEADO]);

        return $limpio;
    }

    /**
     * Los que la cuenta ya tenía: el borrador arranca con ellos puestos.
     *
     * @return array<string, array{modo: string, valor: string|null, motivo: string|null}>
     */
    private static function descuentosDe(Cuenta $cuenta): array
    {
        $enFarmacia = AplicadorDeDescuentoDeFarmacia::fraccionDe($cuenta);

        $descuentos = ['farmacia' => [
            'modo'   => 'porcentaje',
            'valor'  => $enFarmacia instanceof Decimal ? self::sinCerosDeMas($enFarmacia->por('100')->redondeado(2)) : null,
            'motivo' => $cuenta->motivo_descuento_hospital,
        ]];

        foreach (RubroDeDescuento::cases() as $rubro) {
            $monto = AplicadorDeDescuentoDeLaCuenta::montoDe($cuenta, $rubro);
            $fraccion = AplicadorDeDescuentoDeLaCuenta::fraccionDe($cuenta, $rubro);

            $descuentos[$rubro->value] = [
                'modo'  => $monto instanceof Decimal ? 'monto' : 'porcentaje',
                'valor' => $monto instanceof Decimal
                    ? $monto->redondeado(2)
                    : ($fraccion instanceof Decimal ? self::sinCerosDeMas($fraccion->por('100')->redondeado(2)) : null),
                'motivo' => AplicadorDeDescuentoDeLaCuenta::motivoDe($cuenta, $rubro),
            ];
        }

        return $descuentos;
    }

    /**
     * @return array<string, array{modo: string, valor: string|null, motivo: string|null}>
     */
    private static function soloLosDescuentos(mixed $descuentos): array
    {
        $limpios = [];

        foreach (self::DESCUENTOS as $cual) {
            $suyo = is_array($descuentos) ? ($descuentos[$cual] ?? null) : null;

            if (is_array($suyo)) {
                $limpios[$cual] = [
                    /* Farmacia va siempre en porcentaje, como en la cuenta. */
                    'modo'   => $cual !== 'farmacia' && ($suyo['modo'] ?? null) === 'monto' ? 'monto' : 'porcentaje',
                    'valor'  => self::texto($suyo['valor'] ?? null),
                    'motivo' => TextoCanonico::parrafoEnMayusculas(self::texto($suyo['motivo'] ?? null)),
                ];
            }
        }

        return $limpios;
    }

    /**
     * @return array<string, DescuentoDelBorrador>
     */
    private static function descuentos(mixed $descuentos): array
    {
        $leidos = [];

        foreach (self::soloLosDescuentos($descuentos) as $cual => $suyo) {
            $valor = self::numero($suyo['valor'], 'el descuento en '.$cual, vacioEsCero: true);
            $enLempiras = $suyo['modo'] === 'monto';
            $hay = $valor->mayorQue('0');

            if ($valor->esNegativo() || (! $enLempiras && $valor->mayorQue('100'))) {
                throw FacturaException::noSeEntiendeElNumero('el descuento en '.$cual);
            }

            $leidos[$cual] = new DescuentoDelBorrador(
                fraccion: $hay && ! $enLempiras ? $valor->entre('100') : null,
                monto: $hay && $enLempiras ? $valor : null,
                motivo: $suyo['motivo'] ?? '',
                enLempiras: $enLempiras,
            );
        }

        return $leidos;
    }

    /**
     * El nombre y el tipo son para la pantalla: no se guardan.
     *
     * @param list<array<array-key, mixed>> $filas
     * @param list<string> $llaves
     *
     * @return list<array<array-key, mixed>>
     */
    private static function soloEstas(array $filas, array $llaves): array
    {
        return array_map(static fn (array $fila): array => array_intersect_key($fila, array_flip($llaves)), $filas);
    }

    /**
     * @param list<array<array-key, mixed>> $filas
     *
     * @return list<array<array-key, mixed>>
     */
    private static function conSuNombre(array $filas): array
    {
        $items = Item::query()->whereKey(self::ids(array_column($filas, 'item_id')))->get()->keyBy('id');

        return array_map(static function (array $fila) use ($items): array {
            $item = is_numeric($fila['item_id'] ?? null) ? $items->get((int) $fila['item_id']) : null;

            return [
                ...$fila,
                'descripcion' => $item instanceof Item ? $item->nombre : 'Producto que ya no está en el catálogo',
                'tipo'        => $item instanceof Item ? $item->tipo->value : null,
            ];
        }, $filas);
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
            descuentos: self::descuentos($datos['descuentos'] ?? null),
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
     * Las cirugías presupuestadas, que se ven y no se cambian.
     *
     * @return list<array{cargo_id: int, texto: string, total: string}>
     */
    public static function paquetes(FacturaBorrador $borrador): array
    {
        $paquetes = [];

        foreach (app(EmisorDeBorrador::class)->cargosDe($borrador) as $cargo) {
            if ($cargo->presupuesto_id !== null) {
                $paquetes[] = ['cargo_id' => $cargo->id, 'texto' => $cargo->texto, 'total' => $cargo->total];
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
     * Lo que encontró lo escrito o escaneado, para las tarjetas.
     *
     * Un código —del hospital o de barras, del producto o de su envase—
     * da uno solo; la etiqueta de una gaveta, lo que lleva ese principio
     * activo; un nombre exacto, ese; y lo demás se busca como en la
     * cuenta. Sin los paquetes: una cirugía entra por su presupuesto.
     *
     * @return list<array{id: int, nombre: string, tipo: string, icono: string, detalle: string}>
     */
    public static function encontrar(string $texto): array
    {
        $texto = trim($texto);

        if ($texto === '') {
            return [];
        }

        $envase = ItemPresentacion::query()->with('item')->where('codigo_barras', $texto)->first();
        $porCodigo = $envase instanceof ItemPresentacion ? $envase->item : Item::porCodigo($texto);

        if ($porCodigo instanceof Item) {
            $encontrados = new ColeccionDeModelos([$porCodigo]);
        } elseif (PrincipioActivo::pareceUnCodigoSuyo($texto)) {
            $encontrados = PrincipioActivo::query()
                ->whereRaw('upper(codigo) = ?', [mb_strtoupper($texto)])
                ->first()?->productosVigentes() ?? new ColeccionDeModelos;
        } elseif (Item::alcanzaParaBuscar($texto)) {
            $encontrados = Item::buscar(
                $texto,
                limite: self::cuantosSeVen(),
                soloVigentes: true,
                soloDelRol: true,
                soloLoQueSeCobra: true,
                sinPaquetes: true,
            );

            $clave = NormalizadorDeTexto::clave($texto);
            $exactos = $encontrados->filter(static fn (Item $item): bool => NormalizadorDeTexto::clave($item->nombre) === $clave);

            $encontrados = $exactos->isNotEmpty() ? $exactos : $encontrados;
        } else {
            return [];
        }

        $encontrados->loadMissing('unidadDispensacion');

        return array_values($encontrados
            ->reject(static fn (Item $item): bool => $item->tipo === TipoItem::Paquete)
            ->map(static fn (Item $item): array => [
                'id'      => (int) $item->id,
                'nombre'  => $item->nombre,
                'tipo'    => $item->tipo->value,
                'icono'   => $item->tipo->icono(),
                'detalle' => implode(' · ', array_filter([
                    $item->codigo,
                    $item->unidad_dispensacion_id === null ? null : 'por '.mb_strtolower($item->unidadDispensacion->nombre),
                ])),
            ])
            ->all());
    }

    public static function cuantosSeVen(): int
    {
        $cuantos = config('sihla.facturacion.resultados_de_busqueda', 12);

        return max(1, is_numeric($cuantos) ? (int) $cuantos : 12);
    }

    /**
     * El renglón de un producto recién elegido.
     *
     * El precio va vacío: es «el del tarifario» hasta que alguien escriba
     * otro. Cómo se agrega queda sin marcar si hay más de una forma: la
     * caja y la tableta son plata distinta, y lo dice quien factura.
     *
     * @return array<string, mixed>
     */
    public static function filaNueva(Item $item, int $sedeId): array
    {
        $formas = self::formas($item);

        return [
            'item_id'     => (int) $item->id,
            'descripcion' => $item->nombre,
            'tipo'        => $item->tipo->value,
            'forma'       => count($formas) > 1 ? null : FormasDeCobro::SUELTA,
            'almacen_id'  => array_key_first(self::estantes($item, $sedeId)),
            'medico_id'   => null,
            'cantidad'    => '1',
            'precio'      => null,
        ];
    }

    /**
     * Lo que hay que elegir antes de poder cobrar un renglón nuevo.
     *
     * @param array<array-key, mixed> $fila
     */
    public static function loQueLeFalta(FacturaBorrador $borrador, array $fila): ?string
    {
        $item = self::item($fila['item_id'] ?? null);

        if (! $item instanceof Item) {
            return 'ese producto ya no está, quitá el renglón';
        }

        $formas = self::formas($item);

        if (count($formas) > 1 && ! array_key_exists(self::texto($fila['forma'] ?? null) ?? '', $formas)) {
            return 'elegí cómo se le agrega';
        }

        if ($item->mueveInventario() && ! $item->tieneStockInfinito()) {
            $estantes = self::estantes($item, $borrador->sede_id);

            if ($estantes === []) {
                return 'no hay existencia en ningún estante';
            }

            if (! is_numeric($fila['almacen_id'] ?? null) || ! array_key_exists((int) $fila['almacen_id'], $estantes)) {
                return 'elegí de qué estante sale';
            }
        }

        if (self::pideMedico($item) && ! $item->aceptaSinMedico() && ! is_numeric($fila['medico_id'] ?? null)) {
            return 'elegí de qué médico es';
        }

        return null;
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

        /* Primero los que dispensan a paciente: el primero es el que viene puesto. */
        foreach ($almacenes->sortByDesc(static fn (Almacen $almacen): bool => $almacen->tipo->dispensaAPaciente()) as $almacen) {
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

        if (! is_numeric($cargo)) {
            throw FacturaException::eseRenglonNoSeCorrige();
        }

        return LineaCorregida::delCargo(
            cargoId: (int) $cargo,
            cantidad: self::numero($fila['cantidad'] ?? null, 'la cantidad'),
            precio: self::numero($fila['precio'] ?? null, 'el precio'),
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

        $falta = self::loQueLeFalta($borrador, $fila);

        if ($falta !== null) {
            throw FacturaException::leFaltaAlRenglon($item->nombre, $falta);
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
        if ($valor instanceof FormaDePago || $valor instanceof TipoIdentificador) {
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
