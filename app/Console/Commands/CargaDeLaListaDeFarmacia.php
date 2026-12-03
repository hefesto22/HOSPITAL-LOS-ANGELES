<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Enums\AmbitoCatalogo;
use App\Domain\Enums\MagnitudDeMedida;
use App\Domain\Enums\PoliticaCargo;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\PrecioDeForma;
use App\Domain\ValueObjects\PreciosPorForma;
use App\Models\CategoriaItem;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Unidad;
use App\Services\AsignadorDeCodigoDeItem;
use App\Services\BuscadorDeProductosParecidos;
use App\Services\RedondeoDePrecio;
use App\Services\RegistradorDeProducto;
use App\Support\NormalizadorDeTexto;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Una pestaña de la hoja «Farmacia HLA Medicamentos» (Google Sheets) que
 * el hospital llena para cargar su catálogo de farmacia: Insumos
 * (`catalogo:insumos`, 2-dic-2026) y Productos (`catalogo:medicamentos`,
 * 3-dic-2026). Las dos tienen las mismas columnas y se cargan igual; lo
 * que cambia —el tipo, la copia de la hoja, lo que la hoja trae mal— lo
 * dice cada comando.
 *
 * ─────────────────────────────────────────────────────────────────────
 * QUÉ HACE CON CADA RENGLÓN
 * ─────────────────────────────────────────────────────────────────────
 *
 * Lo mismo que «Farmacia → Productos → Nuevo producto», por la misma
 * puerta: `RegistradorDeProducto` crea la ficha, los envases, dónde hay y
 * el precio en una sola transacción. Ningún atajo que la pantalla no
 * tenga.
 *
 *   · ISV EXENTO: medicamentos, material de curación y jeringas lo son
 *     por ley (Art. 15 b), y Mauricio confirmó el resto de los insumos
 *     (1-dic-2026).
 *   · Lo de la hoja es el precio de cada forma. La lista sale de ahí
 *     dividida por lo que el precio cubre del descuento de ley («Márgenes
 *     y recargos»); con 0 % es el mismo número, al centavo
 *     (`RedondeoDePrecio::listaDesde()`).
 *   · El envase más grande es el principal. Los recargos de la suelta y
 *     del envase chico NO son los de «Márgenes y recargos»: salen de la
 *     misma hoja (`PreciosDesdeLosMinimos`, el mismo cálculo que el alta
 *     en pantalla), para que cada forma cueste lo que el hospital escribió.
 *     Antes de guardar se comprueba que cada lista sea exactamente la que
 *     da el precio de la hoja; si una no cuadra, ese producto no se carga.
 *   · Stock infinito o contado, igual que al crear desde la pantalla
 *     (`SIHLA_STOCK_INFINITO_AL_CREAR`).
 *
 * ─────────────────────────────────────────────────────────────────────
 * LAS MEDIDAS SE DAN VUELTA
 * ─────────────────────────────────────────────────────────────────────
 *
 * La hoja dice «se dispensa en ROLLO, el envase YARDA trae 200». En el
 * sistema un envase trae VARIAS unidades de lo que se despacha, así que
 * cuando el envase es una medida (yarda, centímetro, metro) se invierte:
 * se despacha la YARDA y el ROLLO es el envase que trae 200. Los demás
 * envases se multiplican: el TUBO de 4 rollos de 1000 cm es TUBO X 4000.
 *
 * ─────────────────────────────────────────────────────────────────────
 * POR QUÉ UN COMANDO
 * ─────────────────────────────────────────────────────────────────────
 *
 * Se corre en pruebas y en producción, donde el hospital ya creó
 * productos a mano:
 *
 *   · `--revisar` crea todo dentro de una transacción y la deshace: dice
 *     código, nombre y precios tal como quedarían, sin escribir nada.
 *   · Lo que ya existe VIGENTE con ese mismo nombre no se toca. Correrlo
 *     dos veces no duplica, y lo que no entró la primera vez entra la
 *     segunda.
 *   · Uno RETIRADO con el mismo nombre no lo frena: retirado quiere decir
 *     que ya no se ofrece, y la lista dice que sí. Se crea el nuevo y el
 *     viejo queda explicando su historial; sale entre los parecidos.
 *   · Lo que se PARECE a algo del catálogo se crea igual, pero se avisa:
 *     el duplicado con otra grafía solo lo reconoce una persona.
 *   · Cada producto va en su propio punto de guardado: el que no cuadra se
 *     deshace solo y los demás siguen.
 */
abstract class CargaDeLaListaDeFarmacia extends Command
{
    private const COLUMNAS = 13;

    /**
     * El tipo de lo que se carga: Insumo o Medicamento.
     */
    abstract protected function tipo(): TipoItem;

    /**
     * La copia de la pestaña, relativa a `database/`.
     */
    abstract protected function archivo(): string;

    /**
     * El motivo que queda en el historial de cada precio.
     */
    abstract protected function motivo(): string;

    /**
     * «insumo(s)», «medicamento(s)»: para lo que se escribe en pantalla.
     */
    abstract protected function enPlural(): string;

    /**
     * El encabezado de la columna del nombre en la tabla de lo creado.
     */
    abstract protected function encabezado(): string;

    /**
     * Lo que la hoja trae mal escrito: como viene => como queda.
     *
     * @return array<string, string>
     */
    protected function nombres(): array
    {
        return [];
    }

    /**
     * Categoría corregida, por renglón de la hoja.
     *
     * @return array<string, string>
     */
    protected function categoriasCorregidas(): array
    {
        return [];
    }

    /**
     * Precio corregido de lo que se despacha, por renglón de la hoja.
     *
     * @return array<string, string>
     */
    protected function preciosCorregidos(): array
    {
        return [];
    }

    /**
     * Renglones con envases que «traen 1» porque nadie sabe cuántas
     * salen: renglón => cómo se llama el producto, en qué se despacha y
     * cuántas unidades trae cada envase (ver `CargarInsumos`).
     *
     * @return array<string, array{nombre: string, despacho: string, envases: array<string, string>}>
     */
    protected function sinProporcion(): array
    {
        return [];
    }

    /**
     * Renglones con un envase que se vende aparte, como producto propio:
     * renglón => qué envase sale y cómo se llama el producto nuevo (ver
     * `separar()`).
     *
     * @return array<string, array{envase: string, nombre: string}>
     */
    protected function separados(): array
    {
        return [];
    }

    /**
     * Renglones que no se cargan hasta que el hospital los corrija en la
     * hoja: renglón => por qué. Se dicen aparte de los errores y no hacen
     * fallar la carga: es una decisión, no un problema de la hoja que el
     * comando no entendió.
     *
     * @return array<string, string>
     */
    protected function apartados(): array
    {
        return [];
    }

    public function handle(
        AsignadorDeCodigoDeItem $codigos,
        RegistradorDeProducto $registrador,
        BuscadorDeProductosParecidos $buscador,
        RedondeoDePrecio $redondeo,
    ): int {
        $revisar = (bool) $this->option('revisar');
        $hoy = now()->startOfDay();
        $infinito = config('sihla.inventario.stock_infinito_al_crear') === true;

        $archivo = $this->option('archivo');
        $ruta = is_string($archivo) && $archivo !== '' ? $archivo : database_path($this->archivo());

        if (! is_file($ruta)) {
            $this->error("No se encontró la lista: {$ruta}");

            return self::FAILURE;
        }

        [$leidas, $noSeCargan] = self::leer($ruta);
        [$filas, $sinProporcion] = $this->conProporcion($leidas);
        [$filas, $noSeSeparan] = $this->separar($filas);
        $noSeCargan = [...$noSeCargan, ...$sinProporcion, ...$noSeSeparan];

        $unidades = self::unidades();
        $categorias = self::categorias($hoy);

        /** @var list<array{nombre: string, categoria: CategoriaItem, unidad: Unidad, precio: Decimal, envases: list<array{unidad: Unidad, trae: Decimal, precio: Decimal}>}> $planes */
        $planes = [];

        /** @var list<string> $corregidos */
        $corregidos = [];

        /** @var list<string> $yaEstaban */
        $yaEstaban = [];

        /** @var list<string> $apartados */
        $apartados = [];

        /** @var list<string> $parecidos */
        $parecidos = [];

        /** @var array<string, true> $vistos */
        $vistos = [];

        foreach ($filas as $fila) {
            $porQueNo = $this->apartados()[$fila['nombre']] ?? null;

            if ($porQueNo !== null) {
                $apartados[] = "{$fila['nombre']}: {$porQueNo}";

                continue;
            }

            $nombre = $this->nombres()[$fila['nombre']] ?? $fila['nombre'];

            if ($nombre !== $fila['nombre']) {
                $corregidos[] = $fila['nombre'].' → '.$nombre;
            }

            if (isset($vistos[$nombre])) {
                $noSeCargan[] = "{$nombre}: viene dos veces en la lista (línea {$fila['linea']}).";

                continue;
            }

            $vistos[$nombre] = true;

            $existente = Item::query()
                ->vigentesEn($hoy)
                ->whereRaw('upper(btrim(nombre)) = ?', [$nombre])
                ->orderBy('id')
                ->first(['id', 'codigo', 'nombre']);

            if ($existente instanceof Item) {
                $yaEstaban[] = $existente->codigo.' '.$existente->nombre;

                continue;
            }

            $plan = $this->plan($nombre, $fila, $unidades, $categorias);

            if (is_string($plan)) {
                $noSeCargan[] = "{$nombre}: {$plan}";

                continue;
            }

            $parecido = $buscador->para($nombre, cuantos: 1)->first();

            if ($parecido instanceof Item) {
                $parecidos[] = "{$nombre}  ≈  {$parecido->codigo} {$parecido->nombre}";
            }

            $planes[] = $plan;
        }

        /** @var list<array{0: string, 1: string, 2: string, 3: string}> $creados */
        $creados = [];

        DB::beginTransaction();

        try {
            foreach ($planes as $plan) {
                try {
                    /** @var array{0: string, 1: string, 2: string, 3: string} $renglon */
                    $renglon = DB::transaction(fn (): array => $this->crear(
                        $plan,
                        $hoy,
                        $infinito,
                        $codigos,
                        $registrador,
                        $redondeo,
                    ));

                    $creados[] = $renglon;
                } catch (SihlaException $e) {
                    $noSeCargan[] = "{$plan['nombre']}: {$e->getMessage()}";
                }
            }
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        if ($revisar) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        $this->informar($revisar, $infinito, $creados, $corregidos, $yaEstaban, $parecidos, $apartados, $noSeCargan);

        return $noSeCargan === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Un producto, por la misma puerta que el alta en pantalla
     * (`RegistradorDeProducto`). Si una lista no cuadra con la hoja, la
     * excepción deshace ese producto y nada más: va en su propio punto de
     * guardado.
     *
     * @param array{nombre: string, categoria: CategoriaItem, unidad: Unidad, precio: Decimal, envases: list<array{unidad: Unidad, trae: Decimal, precio: Decimal}>} $plan
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     *
     * @throws SihlaException si una lista no cuadra con la hoja, o si una puerta lo rechaza
     */
    private function crear(
        array $plan,
        CarbonInterface $hoy,
        bool $infinito,
        AsignadorDeCodigoDeItem $codigos,
        RegistradorDeProducto $registrador,
        RedondeoDePrecio $redondeo,
    ): array {
        $ultimo = count($plan['envases']) - 1;
        $deVenta = [];

        foreach ($plan['envases'] as $i => $envase) {
            $deVenta[] = [
                'unidad_id'                 => $envase['unidad']->id,
                'unidades_por_presentacion' => $envase['trae']->paraBase(),
                'principal'                 => $i === $ultimo,
                'minimo'                    => $envase['precio'],
            ];
        }

        [
            'producto' => $producto,
            'precios'  => $precios,
        ] = $registrador->registrar(
            atributos: [
                'codigo'                 => $codigos->siguiente($plan['categoria']),
                'nombre'                 => $plan['nombre'],
                'tipo'                   => $this->tipo(),
                'categoria_id'           => $plan['categoria']->id,
                'unidad_dispensacion_id' => $plan['unidad']->id,
                'regimen_isv'            => RegimenIsv::Exento,
                'politica_cargo'         => PoliticaCargo::Cobrable,
                'requiere_lote'          => $this->tipo()->requiereLote(),
                'stock_infinito'         => $infinito,
                'vigencia_desde'         => $hoy->toDateString(),
            ],
            formas: $deVenta,
            sueltaPrincipal: $plan['envases'] === [],
            minimoSuelto: $plan['precio'],
            lugares: null,
            motivo: $this->motivo(),
        );

        self::exigirLaHoja($plan, $precios, $redondeo);

        return [
            $producto->codigo,
            $producto->nombre,
            $plan['categoria']->nombre,
            implode(' · ', array_map(
                static fn (PrecioDeForma $forma): string => $forma->rotulo.' '.$forma->lista->formateado(),
                $precios->formas,
            )),
        ];
    }

    /**
     * 🔴 Cada forma tiene que quedar con la lista que da SU precio de la
     * hoja —no la de otra forma más un recargo aproximado—, dividido por
     * lo que el precio cubre del descuento de ley («Márgenes y recargos»).
     *
     * @param array{nombre: string, categoria: CategoriaItem, unidad: Unidad, precio: Decimal, envases: list<array{unidad: Unidad, trae: Decimal, precio: Decimal}>} $plan
     *
     * @throws SihlaException
     */
    private static function exigirLaHoja(array $plan, PreciosPorForma $precios, RedondeoDePrecio $redondeo): void
    {
        $divisor = Decimal::de('1')->restar($precios->cubre ?? $precios->descuentoMaximo);

        foreach ($precios->formas as $forma) {
            $deLaHoja = self::precioDeLaHoja($plan, $forma);

            if (! $deLaHoja instanceof Decimal) {
                throw new SihlaException("{$forma->rotulo} no viene en la lista.");
            }

            $esperada = Monto::de($redondeo->listaDesde($deLaHoja, $divisor));

            if (! $forma->lista->igualA($esperada)) {
                throw new SihlaException(sprintf(
                    '%s quedaría en %s y la hoja pide %s.',
                    $forma->rotulo,
                    $forma->lista->formateado(),
                    $esperada->formateado(),
                ));
            }
        }
    }

    /**
     * @param array{nombre: string, categoria: CategoriaItem, unidad: Unidad, precio: Decimal, envases: list<array{unidad: Unidad, trae: Decimal, precio: Decimal}>} $plan
     */
    private static function precioDeLaHoja(array $plan, PrecioDeForma $forma): ?Decimal
    {
        $presentacion = $forma->presentacion;

        if (! $presentacion instanceof ItemPresentacion) {
            return $plan['precio'];
        }

        foreach ($plan['envases'] as $envase) {
            if ($envase['unidad']->id === $presentacion->unidad_id && $envase['trae']->igualA($forma->contenido)) {
                return $envase['precio'];
            }
        }

        return null;
    }

    // ── La hoja ───────────────────────────────────────────────────────

    /**
     * Los renglones, tal como vienen. Las líneas con `#` son comentario.
     *
     * @return array{0: list<array{linea: int, nombre: string, unidad: string, precio: string, envases: list<array{unidad: string, trae: string, precio: string}>, categoria: string}>, 1: list<string>}
     */
    private static function leer(string $ruta): array
    {
        $lineas = file($ruta, FILE_IGNORE_NEW_LINES);

        $filas = [];
        $errores = [];

        foreach ($lineas === false ? [] : $lineas as $i => $linea) {
            if (trim($linea) === '' || str_starts_with(ltrim($linea), '#')) {
                continue;
            }

            $columnas = array_map(self::limpio(...), explode('|', $linea));
            $numero = $i + 1;

            if (count($columnas) !== self::COLUMNAS) {
                $errores[] = "Línea {$numero}: trae ".count($columnas).' columnas y deberían ser '.self::COLUMNAS.'.';

                continue;
            }

            $envases = [];

            foreach ([3, 6, 9] as $desde) {
                if ($columnas[$desde] === '' && $columnas[$desde + 1] === '' && $columnas[$desde + 2] === '') {
                    continue;
                }

                $envases[] = [
                    'unidad' => $columnas[$desde],
                    'trae'   => $columnas[$desde + 1],
                    'precio' => $columnas[$desde + 2],
                ];
            }

            $filas[] = [
                'linea'     => $numero,
                'nombre'    => $columnas[0],
                'unidad'    => $columnas[1],
                'precio'    => $columnas[2],
                'envases'   => $envases,
                'categoria' => $columnas[12],
            ];
        }

        return [$filas, $errores];
    }

    /**
     * Cada renglón de `sinProporcion()` queda como un producto despachado
     * en la unidad, con el precio que la hoja le pone a cada forma y lo que
     * trae cada envase. Si la hoja trae una forma que no está en la lista,
     * o le falta una, el renglón no entra. Los demás pasan como vienen.
     *
     * @param list<array{linea: int, nombre: string, unidad: string, precio: string, envases: list<array{unidad: string, trae: string, precio: string}>, categoria: string}> $filas
     *
     * @return array{0: list<array{linea: int, nombre: string, unidad: string, precio: string, envases: list<array{unidad: string, trae: string, precio: string}>, categoria: string}>, 1: list<string>}
     */
    private function conProporcion(array $filas): array
    {
        $arregladas = [];
        $errores = [];

        foreach ($filas as $fila) {
            $como = $this->sinProporcion()[$fila['nombre']] ?? null;

            if ($como === null) {
                $arregladas[] = $fila;

                continue;
            }

            /** @var array<string, array{unidad: string, precio: string}> $formas */
            $formas = [NormalizadorDeTexto::clave($fila['unidad']) => ['unidad' => $fila['unidad'], 'precio' => $fila['precio']]];

            foreach ($fila['envases'] as $envase) {
                $formas[NormalizadorDeTexto::clave($envase['unidad'])] = ['unidad' => $envase['unidad'], 'precio' => $envase['precio']];
            }

            $faltan = [];
            $despacho = $formas[NormalizadorDeTexto::clave($como['despacho'])] ?? null;

            if ($despacho === null) {
                $faltan[] = $como['despacho'];
            }

            $envases = [];

            foreach ($como['envases'] as $unidad => $trae) {
                $forma = $formas[NormalizadorDeTexto::clave($unidad)] ?? null;

                if ($forma === null) {
                    $faltan[] = $unidad;

                    continue;
                }

                $envases[] = ['unidad' => $forma['unidad'], 'trae' => $trae, 'precio' => $forma['precio']];
            }

            if ($faltan !== [] || $despacho === null) {
                $errores[] = "{$como['nombre']}: la hoja no trae ".implode(' ni ', $faltan)." en el renglón de {$fila['nombre']}.";

                continue;
            }

            if (count($formas) !== count($como['envases']) + 1) {
                $errores[] = "{$como['nombre']}: el renglón de {$fila['nombre']} trae formas que no se esperaban.";

                continue;
            }

            $arregladas[] = [
                ...$fila,
                'nombre'  => $como['nombre'],
                'unidad'  => $despacho['unidad'],
                'precio'  => $despacho['precio'],
                'envases' => $envases,
            ];
        }

        return [$arregladas, $errores];
    }

    /**
     * Cada renglón de `separados()` sale de la hoja como DOS productos: el
     * renglón sin ese envase, y el envase como producto propio que se
     * despacha entero a su precio.
     *
     * Es el FENTANILO 0.05MG/ML (Mauricio, 3-dic-2026): el frasco de 10 ml
     * se cobra por mililitro, y la ampolla —también de 10 ml, a otro
     * precio— «solo se vende completa». Dos envases del mismo tamaño con
     * precios distintos no caben en un producto: su precio sale de la
     * unidad, y 10 ml son 10 ml. Separados, la ampolla tiene su existencia
     * y su precio, y lo que se despacha de ella es la ampolla entera.
     *
     * Si el renglón no trae el envase que se separa, no entra: la hoja
     * cambió y hay que volver a mirarlo.
     *
     * @param list<array{linea: int, nombre: string, unidad: string, precio: string, envases: list<array{unidad: string, trae: string, precio: string}>, categoria: string}> $filas
     *
     * @return array{0: list<array{linea: int, nombre: string, unidad: string, precio: string, envases: list<array{unidad: string, trae: string, precio: string}>, categoria: string}>, 1: list<string>}
     */
    private function separar(array $filas): array
    {
        $separadas = [];
        $errores = [];

        foreach ($filas as $fila) {
            $como = $this->separados()[$fila['nombre']] ?? null;

            if ($como === null) {
                $separadas[] = $fila;

                continue;
            }

            $quedan = [];
            $sale = null;

            foreach ($fila['envases'] as $envase) {
                if ($sale === null && NormalizadorDeTexto::clave($envase['unidad']) === NormalizadorDeTexto::clave($como['envase'])) {
                    $sale = $envase;
                } else {
                    $quedan[] = $envase;
                }
            }

            if ($sale === null) {
                $errores[] = "{$fila['nombre']}: la hoja ya no trae el envase {$como['envase']} que se separa en {$como['nombre']}.";

                continue;
            }

            $separadas[] = [...$fila, 'envases' => $quedan];
            $separadas[] = [
                ...$fila,
                'nombre'  => $como['nombre'],
                'unidad'  => $sale['unidad'],
                'precio'  => $sale['precio'],
                'envases' => [],
            ];
        }

        return [$separadas, $errores];
    }

    /**
     * El renglón convertido en lo que se va a crear, o el porqué de que no
     * se pueda.
     *
     * @param array{linea: int, nombre: string, unidad: string, precio: string, envases: list<array{unidad: string, trae: string, precio: string}>, categoria: string} $fila
     * @param array<string, Unidad> $unidades
     * @param array<string, CategoriaItem> $categorias
     *
     * @return array{nombre: string, categoria: CategoriaItem, unidad: Unidad, precio: Decimal, envases: list<array{unidad: Unidad, trae: Decimal, precio: Decimal}>}|string
     */
    private function plan(string $nombre, array $fila, array $unidades, array $categorias): array|string
    {
        $nombreDeCategoria = $this->categoriasCorregidas()[$fila['nombre']] ?? $fila['categoria'];
        $categoria = $categorias[NormalizadorDeTexto::clave($nombreDeCategoria)] ?? null;

        if (! $categoria instanceof CategoriaItem) {
            return $nombreDeCategoria === ''
                ? 'no trae categoría.'
                : "la categoría «{$nombreDeCategoria}» no está entre las de farmacia.";
        }

        $despacho = ['unidad' => $fila['unidad'], 'precio' => $this->preciosCorregidos()[$fila['nombre']] ?? $fila['precio']];

        $unidad = $unidades[NormalizadorDeTexto::clave($despacho['unidad'])] ?? null;

        if (! $unidad instanceof Unidad) {
            return "no hay unidad «{$despacho['unidad']}» para despacharlo.";
        }

        $precio = self::lempiras($despacho['precio']);

        if (! $precio instanceof Decimal) {
            return "el precio por {$despacho['unidad']} no se entiende: «{$despacho['precio']}».";
        }

        $envases = [];

        foreach ($fila['envases'] as $crudo) {
            $deEnvase = $unidades[NormalizadorDeTexto::clave($crudo['unidad'])] ?? null;

            if (! $deEnvase instanceof Unidad) {
                return "no hay unidad «{$crudo['unidad']}» para el envase.";
            }

            $trae = self::numero($crudo['trae']);

            if (! $trae instanceof Decimal || ! $trae->mayorQue('1')) {
                return "el envase {$crudo['unidad']} dice que trae «{$crudo['trae']}»: un envase trae más de una.";
            }

            $deLaCaja = self::lempiras($crudo['precio']);

            if (! $deLaCaja instanceof Decimal) {
                return "el precio del envase {$crudo['unidad']} no se entiende: «{$crudo['precio']}».";
            }

            $envases[] = ['unidad' => $deEnvase, 'trae' => $trae, 'precio' => $deLaCaja];
        }

        /*
         * La medida se despacha; lo que la hoja despachaba pasa a ser el
         * envase que la trae, y los otros envases se multiplican.
         */
        $medidas = array_keys(array_filter(
            $envases,
            static fn (array $envase): bool => $envase['unidad']->magnitud !== MagnitudDeMedida::Conteo,
        ));

        if (count($medidas) > 1) {
            return 'trae más de un envase que es una medida.';
        }

        if ($medidas !== [] && $unidad->magnitud === MagnitudDeMedida::Conteo) {
            $medida = $envases[$medidas[0]];
            $invertidos = [['unidad' => $unidad, 'trae' => $medida['trae'], 'precio' => $precio]];

            foreach ($envases as $i => $envase) {
                if ($i !== $medidas[0]) {
                    $invertidos[] = [
                        'unidad' => $envase['unidad'],
                        'trae'   => $envase['trae']->por($medida['trae']),
                        'precio' => $envase['precio'],
                    ];
                }
            }

            $unidad = $medida['unidad'];
            $precio = $medida['precio'];
            $envases = $invertidos;
        }

        usort($envases, static fn (array $una, array $otra): int => $una['trae']->comparar($otra['trae']));

        $vistos = [];

        foreach ($envases as $envase) {
            $clave = $envase['unidad']->id.':'.$envase['trae']->paraBase();

            if (isset($vistos[$clave])) {
                return "trae dos veces el envase {$envase['unidad']->nombre} X ".ItemPresentacion::sinCerosDeMas($envase['trae']->paraBase()).'.';
            }

            $vistos[$clave] = true;
        }

        return [
            'nombre'    => $nombre,
            'categoria' => $categoria,
            'unidad'    => $unidad,
            'precio'    => $precio,
            'envases'   => $envases,
        ];
    }

    // ── Lo que ya hay ─────────────────────────────────────────────────

    /**
     * Por nombre y por código, sin tildes: «CENTÍMETRO» y «CENTIMETRO»
     * son la misma.
     *
     * @return array<string, Unidad>
     */
    private static function unidades(): array
    {
        $todas = Unidad::query()->orderBy('id')->get();
        $porClave = [];

        foreach ($todas as $unidad) {
            $porClave[NormalizadorDeTexto::clave($unidad->nombre)] ??= $unidad;
        }

        foreach ($todas as $unidad) {
            $porClave[NormalizadorDeTexto::clave($unidad->codigo)] ??= $unidad;
        }

        return $porClave;
    }

    /**
     * Las categorías de farmacia vigentes, por nombre.
     *
     * @return array<string, CategoriaItem>
     */
    private static function categorias(CarbonInterface $hoy): array
    {
        $porNombre = [];

        foreach (CategoriaItem::query()->delAmbito(AmbitoCatalogo::Productos)->vigentesEn($hoy)->orderBy('id')->get() as $categoria) {
            $porNombre[NormalizadorDeTexto::clave($categoria->nombre)] ??= $categoria;
        }

        return $porNombre;
    }

    // ── Lo que se escribe en pantalla ─────────────────────────────────

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $creados
     * @param list<string> $corregidos
     * @param list<string> $yaEstaban
     * @param list<string> $parecidos
     * @param list<string> $apartados
     * @param list<string> $noSeCargan
     */
    private function informar(
        bool $revisar,
        bool $infinito,
        array $creados,
        array $corregidos,
        array $yaEstaban,
        array $parecidos,
        array $apartados,
        array $noSeCargan,
    ): void {
        if ($creados !== []) {
            $this->table(['Código', $this->encabezado(), 'Categoría', 'Se vende (precio de lista)'], $creados);
        }

        $cuantos = count($creados);

        $this->info($revisar
            ? "{$cuantos} {$this->enPlural()} se crearían. No se escribió nada: corré sin --revisar para cargarlos."
            : "✓ {$cuantos} {$this->enPlural()} creados con sus formas de venta y su precio.");

        $this->line('ISV exento. Stock '.($infinito ? 'infinito' : 'contado').', como al crear desde la pantalla.');

        $this->lista('line', count($corregidos).' nombre(s) corregidos de la hoja:', $corregidos);
        $this->lista('line', count($yaEstaban).' ya estaban vigentes en el catálogo con ese nombre y no se tocaron:', $yaEstaban);
        $this->lista('warn', count($parecidos).' se parecen a algo que ya está en el catálogo (se crean igual; revisá que no sea el mismo):', $parecidos);
        $this->lista('warn', count($apartados).' se apartaron hasta que la hoja se corrija:', $apartados);
        $this->lista('error', count($noSeCargan).' no se cargaron:', $noSeCargan);
    }

    /**
     * @param 'line'|'warn'|'error' $tono
     * @param list<string> $renglones
     */
    private function lista(string $tono, string $titulo, array $renglones): void
    {
        if ($renglones === []) {
            return;
        }

        if ($tono === 'warn') {
            $this->warn($titulo);
        } elseif ($tono === 'error') {
            $this->error($titulo);
        } else {
            $this->line($titulo);
        }

        foreach ($renglones as $renglon) {
            $this->line('  · '.$renglon);
        }
    }

    // ── Números de la hoja ────────────────────────────────────────────

    private static function limpio(string $texto): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $texto) ?? ''));
    }

    /**
     * «L 1,100.00», «L 4.00» o «374», como los escribió el hospital.
     */
    private static function lempiras(string $texto): ?Decimal
    {
        $numero = self::numero(preg_replace('/^L\.?\s*/u', '', $texto) ?? '');

        return $numero instanceof Decimal && $numero->mayorQue('0') ? $numero : null;
    }

    private static function numero(string $texto): ?Decimal
    {
        $sinMiles = str_replace(',', '', trim($texto));

        return preg_match('/^\d+(\.\d+)?$/', $sinMiles) === 1 ? Decimal::de($sinMiles) : null;
    }
}
