<?php

declare(strict_types=1);

namespace App\Filament\Resources\Items\Schemas;

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\MagnitudDeMedida;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\PrecioNoFijableException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\PrecioDeForma;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Producto;
use App\Models\Unidad;
use App\Services\FormasDeCobro;
use App\Services\PreciosDesdeLosMinimos;
use App\Services\SincronizadorDeFormasDeVenta;
use App\Support\ContextoSede;
use App\Support\LoQueCubreElPrecio;
use App\Support\NumeroDeFormulario;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Size;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * «Formas de venta» en la ficha del producto.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 TODAS JUNTAS Y EN LA FICHA (Mauricio, 11-oct-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «Al seleccionar, que diga formas de venta: blíster, tableta y caja.
 * Tableta se sabe que es uno; al agregar blíster dirá de cuánto es el
 * blíster, y caja pues es el total de pastillas. Así en automático se
 * crean como se vende, y es más fácil marcar qué mercadería entra.»
 *
 *   Formas de venta
 *     TABLETA          1 TAB     suelta
 *     BLÍSTER  ▾   [  10 ] TAB    1 BLISTER = 10 TAB · sale también de CAJA X 100
 *     CAJA     ▾   [ 100 ] TAB    1 CAJA = 100 TAB · trae 10 BLISTER
 *     [+ Blíster] [+ Caja] [+ Frasco] [+ Otra]
 *
 * Antes cada envase era un modal propio —envase, cantidad, nombre,
 * vigencia— que solo se podía abrir con el producto ya guardado. Ahora
 * se cargan con el producto, también al crearlo, y al guardar quedan las
 * presentaciones creadas (`SincronizadorDeFormasDeVenta`).
 *
 * La unidad suelta NO es una fila: es «Se dispensa en», que ya está en
 * la ficha. Una fila de «TABLETA X 1» sería lo mismo dicho dos veces.
 *
 * ⚠️ Una forma por la que ya entró mercadería se puede cambiar de envase
 * o de tamaño (Mauricio, 13-oct-2026: «si cambio el blíster a 12, que se
 * pueda y que actualice el precio»), pero no en su fila: al guardar, el
 * servicio la REEMPLAZA desde hoy y lo que entró sigue como entró (§9.G11,
 * `SincronizadorDeFormasDeVenta`). La fila lo dice mientras se edita. Lo
 * que no tiene es botón de quitar.
 *
 * ─────────────────────────────────────────────────────────────────────
 * LA PRINCIPAL SE ELIGE CON LA ESTRELLA (11-oct-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «¿cómo se selecciona cuál es el envase principal? En las
 * tabletas es la caja, pero en otros es el frasco, la bolsa de suero».
 * La regla «la más grande» acierta con las tabletas y se equivoca con
 * el suero que se dispensa por BOLSA y llega en CAJA X 12: ahí la
 * principal es la bolsa, que es la unidad suelta.
 *
 * Por eso la estrella está en cada fila Y en la línea de la suelta.
 * Mientras nadie elija, la principal es la más grande —o la suelta si
 * no hay envases— y la estrella lo muestra igual, con la aclaración en
 * el globo. Guardada, es `es_predeterminada` de la presentación; si la
 * principal es la suelta, ninguna presentación la lleva.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 EN EL ALTA, EL PRECIO VA AL LADO DE CADA FORMA (2-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «que registrar un producto sea más sencillo, profesional y
 * rápido». Cada forma lleva su «Precio», como en la hoja
 * de precios del hospital, y debajo se ve en vivo lo que queda: la lista
 * y lo que paga cada edad. Se guarda con el producto
 * (`RegistradorDeProducto`).
 *
 * Y desde el mismo día también en la ficha ya guardada (Mauricio: «de
 * acá que se cambie el precio a cada presentación, así más fácil»): cada
 * forma abre con su precio escrito, el que cambia dice cuánto era, y
 * solo entonces aparece «Por qué cambia el precio». Se guarda con la
 * ficha (`CambiadorDePrecioDesdeLaFicha`). «Cambiar el precio», en
 * «Precios», sigue ahí para elegir la fecha o los recargos.
 *
 *   · La principal es obligatoria.
 *   · Las más chicas —la suelta, el blíster de una caja— son opcionales:
 *     vacías, llevan el recargo de «Márgenes y recargos».
 *   · Las más grandes que la principal no se escriben: salen de ella.
 */
final class FormasDeVenta
{
    public const CAMPO = 'formas_de_venta';

    /**
     * El mínimo de la unidad suelta, en el alta. El de cada envase va en
     * su fila, como `minimo`.
     */
    public const MINIMO_SUELTA = 'minimo_suelta';

    /**
     * Lo que valía la suelta al abrir la ficha; el de cada envase va en
     * su fila, como `minimo_era`. Es lo que dice si un precio cambió.
     */
    public const MINIMO_SUELTA_ERA = 'minimo_suelta_era';

    /**
     * El porqué de un precio cambiado en la ficha.
     */
    public const MOTIVO = 'precio_motivo';

    /**
     * Si la principal es la unidad suelta —la bolsa de suero, la
     * ampolla— y no un envase.
     */
    public const SUELTA_PRINCIPAL = 'la_suelta_es_principal';

    /**
     * La clave con que se nombra a la suelta donde se habla de filas.
     */
    private const LA_SUELTA = 'suelta';

    /**
     * Los envases que se agregan con un clic, por el código de su
     * unidad. Si el hospital no tiene esa unidad, el botón no sale.
     */
    private const DE_UN_CLIC = [
        'BLISTER' => 'Blíster',
        'CAJA'    => 'Caja',
        'FRASCO'  => 'Frasco',
    ];

    /**
     * @return list<Component>
     */
    public static function componentes(): array
    {
        return [
            Hidden::make(self::SUELTA_PRINCIPAL)
                ->default(false),

            Hidden::make(self::MINIMO_SUELTA_ERA),

            Placeholder::make('forma_suelta')
                ->label('Formas de venta y precios')
                ->hintIcon(
                    'heroicon-o-information-circle',
                    'Cómo sale del estante. La unidad suelta la da «Se dispensa en»; cada envase que '
                    .'agregues se recibe y se vende sin abrir. Un blíster sale también de una caja '
                    .'que lo trae. La estrella marca la principal: la caja en las tabletas, el frasco '
                    .'en un jarabe, la bolsa en un suero.',
                )
                ->columnSpan(['default' => 'full', 'lg' => 4])
                ->content(fn (Get $get): HtmlString => self::laSuelta(
                    $get('unidad_dispensacion_id'),
                    self::principalEfectiva($get(self::CAMPO), $get(self::SUELTA_PRINCIPAL)) === self::LA_SUELTA,
                ))
                ->afterContent(self::estrella(self::LA_SUELTA)),

            TextInput::make(self::MINIMO_SUELTA)
                ->label('Precio')
                ->columnSpan(['default' => 'full', 'lg' => 2])
                ->prefix('L')
                ->numeric()
                ->minValue(0.01)
                ->live(onBlur: true)
                /*
                 * Obligatorio solo en el alta: en la ficha, un producto sin
                 * precio —un kit de laboratorio, que no se vende— tiene que
                 * poder guardarse igual.
                 */
                ->required(fn (Get $get, string $operation): bool => $operation === 'create'
                    && self::laPrincipalEs($get, self::LA_SUELTA))
                ->placeholder(fn (Get $get): string => self::laPrincipalEs($get, self::LA_SUELTA) ? '0.00' : 'Opcional')
                ->helperText(fn (Get $get): ?string => self::antes($get(self::MINIMO_SUELTA), $get(self::MINIMO_SUELTA_ERA)))
                ->hintIcon(
                    'heroicon-o-information-circle',
                    'El precio de esta forma, como en la hoja de precios. Debajo se ve lo que paga '
                    .'cada edad; una forma más chica vacía lleva el recargo de «Márgenes y recargos».',
                ),

            Repeater::make(self::CAMPO)
                ->hiddenLabel()
                ->columnSpanFull()
                /*
                 * ⚠️ Las columnas van en el MISMO orden que los campos
                 * visibles: la tabla las empareja por posición, y los
                 * `Hidden` no cuentan.
                 */
                ->table([
                    TableColumn::make('Envase')->width('22%')->markAsRequired(),
                    TableColumn::make('Trae')->width('16%')->markAsRequired(),
                    TableColumn::make('Precio')->width('18%'),
                    TableColumn::make('Así se vende')->width('44%'),
                ])
                ->schema([
                    Hidden::make('presentacion_id'),
                    Hidden::make('usada'),
                    Hidden::make('principal'),
                    /*
                     * Cómo era al abrir la ficha, para decir «antes era
                     * BLISTER X 10» mientras se cambia una ya usada.
                     */
                    Hidden::make('era'),
                    Hidden::make('era_clave'),
                    Hidden::make('minimo_era'),

                    Select::make('unidad_id')
                        ->hiddenLabel()
                        ->options(fn (Get $get): array => self::envasesPosibles(
                            $get('../../unidad_dispensacion_id'),
                            $get('unidad_id'),
                        ))
                        ->required()
                        ->native(false)
                        ->live(),

                    TextInput::make('unidades_por_presentacion')
                        ->hiddenLabel()
                        ->placeholder('¿Cuántas?')
                        ->required()
                        ->numeric()
                        ->minValue(0.0001)
                        ->suffix(fn (Get $get): ?string => self::codigoDe($get('../../unidad_dispensacion_id')))
                        ->live(onBlur: true)
                        /*
                         * La fila que se acaba de agregar con «+ Caja»
                         * llega con el cursor puesto acá: el envase ya
                         * está elegido y lo único que falta es el número.
                         * Solo si está vacío, para que al abrir la ficha
                         * el cursor no salte a la primera fila.
                         */
                        ->extraInputAttributes([
                            'x-init' => "\$el.value === '' && \$nextTick(() => \$el.focus())",
                        ]),

                    TextInput::make('minimo')
                        ->hiddenLabel()
                        ->prefix('L')
                        ->numeric()
                        ->minValue(0.01)
                        ->live(onBlur: true)
                        ->required(fn (Get $get, TextInput $component, string $operation): bool => $operation === 'create'
                            && self::esLaPrincipal($get, $component))
                        ->disabled(fn (Get $get, TextInput $component): bool => self::esMasGrandeQueLaPrincipal($get, $component))
                        ->placeholder(fn (Get $get, TextInput $component): string => match (true) {
                            self::esMasGrandeQueLaPrincipal($get, $component) => 'Sale de la principal',
                            self::esLaPrincipal($get, $component)             => '0.00',
                            default                                           => 'Opcional',
                        })
                        ->helperText(fn (Get $get): ?string => self::antes($get('minimo'), $get('minimo_era'))),

                    Placeholder::make('asi_se_vende')
                        ->hiddenLabel()
                        ->content(fn (Get $get, Placeholder $component): HtmlString => self::comoSeVende(
                            $get,
                            self::principalEfectiva($get('../../'.self::CAMPO), $get('../../'.self::SUELTA_PRINCIPAL))
                                === Str::afterLast($component->getContainer()->getStatePath(), '.'),
                        )),
                ])
                ->addable(false)
                ->reorderable(false)
                ->defaultItems(0)
                ->extraItemActions([self::estrella()])
                ->deleteAction(fn (Action $action): Action => $action
                    ->tooltip('Quitar esta forma de venta')
                    ->visible(fn (array $arguments, Repeater $component): bool => ! self::filaUsada(
                        $component->getRawState(),
                        $arguments['item'] ?? null,
                    )))
                ->rules([
                    fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        self::sinRepetidas($value, $fail);
                    },
                ]),

            Actions::make(self::botonesDeAgregar())
                ->columnSpanFull(),

            Placeholder::make('asi_queda_el_precio')
                ->label('Así queda el precio')
                ->columnSpanFull()
                ->content(fn (Get $get): HtmlString => self::vistaPrevia($get)),

            /*
             * Solo en la ficha y solo si un precio cambió: un porqué que
             * se pide siempre termina escrito «NADA» (§15).
             */
            CampoMayusculas::make(self::MOTIVO)
                ->label('Por qué cambia el precio')
                ->required()
                ->minLength(10)
                ->maxLength(150)
                ->autocomplete(false)
                ->placeholder('PRECIO NUEVO DEL PROVEEDOR, AJUSTE DE LA LISTA DEL HOSPITAL…')
                ->helperText('Rige desde hoy. Lo de antes queda en el historial de precios.')
                ->columnSpanFull()
                ->visible(fn (Get $get, string $operation): bool => $operation === 'edit'
                    && self::cambiaronLosPrecios($get(self::CAMPO), $get(self::MINIMO_SUELTA), $get(self::MINIMO_SUELTA_ERA))),
        ];
    }

    /**
     * Las filas con que abre la ficha: una por envase, de la más chica a
     * la más grande —se lee igual que en el estante: tableta, blíster,
     * caja—.
     *
     * @return array<string, array{presentacion_id: int, usada: bool, principal: bool, era: string, era_clave: string, unidad_id: int, unidades_por_presentacion: string}>
     */
    public static function filasDe(Item $item): array
    {
        $presentaciones = ItemPresentacion::query()
            ->where('item_id', $item->id)
            ->orderBy('unidades_por_presentacion')
            ->orderBy('id')
            ->get();

        $usadas = app(SincronizadorDeFormasDeVenta::class)->usadas(array_map(
            static fn (ItemPresentacion $presentacion): int => $presentacion->id,
            $presentaciones->all(),
        ));

        $filas = [];

        foreach ($presentaciones as $presentacion) {
            $filas[(string) Str::uuid()] = [
                'presentacion_id'           => $presentacion->id,
                'usada'                     => in_array($presentacion->id, $usadas, true),
                'principal'                 => $presentacion->es_predeterminada,
                'era'                       => $presentacion->envase(),
                'era_clave'                 => self::clave($presentacion->unidad_id, $presentacion->unidades_por_presentacion),
                'unidad_id'                 => $presentacion->unidad_id,
                'unidades_por_presentacion' => ItemPresentacion::sinCerosDeMas($presentacion->unidades_por_presentacion),
            ];
        }

        return $filas;
    }

    /**
     * Lo que la ficha muestra al abrirse: las filas y si la principal es
     * la suelta.
     *
     * Con envases y ninguno marcado, la principal es la suelta: es lo
     * que se guardó cuando alguien le puso la estrella a la bolsa de
     * suero. Sin envases no se marca nada: la suelta es la única forma.
     *
     * @return array<string, mixed>
     */
    public static function estadoDe(Item $item): array
    {
        $filas = self::filasDe($item);

        $ningunaMarcada = array_filter($filas, static fn (array $fila): bool => $fila['principal']) === [];

        /*
         * Con el precio escrito de cada forma (2-dic-2026): el de la sede
         * de quien mira, que es el que se cobra en su mostrador.
         */
        $minimos = app(PreciosDesdeLosMinimos::class)->minimosDe($item, now(), ContextoSede::actualId());
        $conPrecio = [];

        foreach ($filas as $clave => $fila) {
            $trae = Decimal::de($fila['unidades_por_presentacion']);
            $minimo = ($minimos['envases'][PreciosDesdeLosMinimos::clave($fila['unidad_id'], $trae)] ?? null)?->redondeado(2);

            $conPrecio[$clave] = [...$fila, 'minimo' => $minimo, 'minimo_era' => $minimo];
        }

        $suelta = $minimos['suelta']?->redondeado(2);

        return [
            self::CAMPO             => $conPrecio,
            self::SUELTA_PRINCIPAL  => $filas !== [] && $ningunaMarcada,
            self::MINIMO_SUELTA     => $suelta,
            self::MINIMO_SUELTA_ERA => $suelta,
        ];
    }

    /**
     * ¿Algún precio quedó distinto de como abrió la ficha? Una fila sin
     * `minimo` —el campo apagado de un envase más grande que la
     * principal— no cuenta: no se puede escribir.
     */
    public static function cambiaronLosPrecios(mixed $filas, mixed $suelta, mixed $sueltaEra): bool
    {
        if (self::distinto($suelta, $sueltaEra)) {
            return true;
        }

        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (is_array($fila) && array_key_exists('minimo', $fila) && self::distinto($fila['minimo'], $fila['minimo_era'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lo escrito en cada envase, por `PreciosDesdeLosMinimos::clave()`.
     *
     * @return array<string, Decimal|null>
     */
    public static function minimosPorEnvase(mixed $filas): array
    {
        $porEnvase = [];

        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $unidad = self::entero($fila['unidad_id'] ?? null);
            $trae = NumeroDeFormulario::aDecimal($fila['unidades_por_presentacion'] ?? null);
            $minimo = NumeroDeFormulario::aDecimal($fila['minimo'] ?? null);

            if ($unidad !== null && $trae instanceof Decimal && $minimo instanceof Decimal) {
                $porEnvase[PreciosDesdeLosMinimos::clave($unidad, $trae)] = $minimo;
            }
        }

        return $porEnvase;
    }

    /**
     * «Antes: L 8.00», debajo de un precio que se cambió.
     */
    private static function antes(mixed $ahora, mixed $era): ?string
    {
        $antes = NumeroDeFormulario::aDecimal($era);

        return $antes instanceof Decimal && self::distinto($ahora, $era)
            ? 'Antes: L '.$antes->redondeado(2)
            : null;
    }

    private static function distinto(mixed $uno, mixed $otro): bool
    {
        $uno = NumeroDeFormulario::aDecimal($uno);
        $otro = NumeroDeFormulario::aDecimal($otro);

        if (! $uno instanceof Decimal || ! $otro instanceof Decimal) {
            return $uno instanceof Decimal || $otro instanceof Decimal;
        }

        return ! $uno->igualA($otro);
    }

    /**
     * Lo que mandó la ficha, limpio para el servicio.
     *
     * @return list<array{presentacion_id: int|null, unidad_id: int|null, unidades_por_presentacion: string|null, principal: bool}>
     */
    public static function paraGuardar(mixed $filas): array
    {
        if (! is_array($filas)) {
            return [];
        }

        $limpias = [];

        foreach ($filas as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $limpias[] = [
                'presentacion_id'           => self::entero($fila['presentacion_id'] ?? null),
                'unidad_id'                 => self::entero($fila['unidad_id'] ?? null),
                'unidades_por_presentacion' => NumeroDeFormulario::aDecimal($fila['unidades_por_presentacion'] ?? null)?->exacto(),
                'principal'                 => self::esSi($fila['principal'] ?? null),
            ];
        }

        return $limpias;
    }

    /**
     * Lo que mandó el alta, con el mínimo de cada envase, para
     * `RegistradorDeProducto`.
     *
     * @return list<array{unidad_id: int|null, unidades_por_presentacion: string|null, principal: bool, minimo: Decimal|null}>
     */
    public static function paraRegistrar(mixed $filas): array
    {
        $limpias = [];

        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $limpias[] = [
                'unidad_id'                 => self::entero($fila['unidad_id'] ?? null),
                'unidades_por_presentacion' => NumeroDeFormulario::aDecimal($fila['unidades_por_presentacion'] ?? null)?->exacto(),
                'principal'                 => self::esSi($fila['principal'] ?? null),
                'minimo'                    => NumeroDeFormulario::aDecimal($fila['minimo'] ?? null),
            ];
        }

        return $limpias;
    }

    // ── Lo que se lee ─────────────────────────────────────────────────

    /**
     * «TABLETA · 1 TAB · suelta». La primera forma de venta, que no se
     * agrega: es la de «Se dispensa en».
     */
    private static function laSuelta(mixed $dispensacion, bool $esLaPrincipal): HtmlString
    {
        $unidad = self::unidad($dispensacion);

        if (! $unidad instanceof Unidad) {
            return new HtmlString(
                '<span style="font-size:.8125rem;opacity:.7">Elegí «Se dispensa en» y acá aparece la '
                .'unidad suelta.</span>'
            );
        }

        return new HtmlString(
            '<div style="display:flex;gap:.75rem;align-items:baseline;font-size:.875rem">'
            .'<strong>'.e($unidad->nombre).'</strong>'
            .'<span style="opacity:.75">1 '.e($unidad->codigo).' · se vende suelta</span>'
            .($esLaPrincipal ? self::marcaDePrincipal() : '')
            .'</div>'
        );
    }

    /**
     * «1 CAJA = 100 TAB · trae 10 BLISTER», con lo que hay escrito
     * ahora mismo en la ficha.
     *
     * La relación entre envases se dice acá porque es lo que decide de
     * dónde sale un blíster sin abrir (`FormasDeCobro::cuantosTrae()`), y
     * quien carga el producto tiene que poder verla antes de guardar.
     */
    private static function comoSeVende(Get $get, bool $esLaPrincipal): HtmlString
    {
        $envase = self::unidad($get('unidad_id'));
        $trae = NumeroDeFormulario::aDecimal($get('unidades_por_presentacion'));
        $suelta = self::codigoDe($get('../../unidad_dispensacion_id')) ?? 'unidades';

        if (! $envase instanceof Unidad || ! $trae instanceof Decimal || ! $trae->mayorQue('0')) {
            return new HtmlString(
                '<span style="font-size:.8125rem;opacity:.6">Elegí el envase y cuántas trae.</span>'
            );
        }

        $partes = ['<strong>'.e(sprintf(
            '1 %s = %s %s',
            $envase->codigo,
            ItemPresentacion::sinCerosDeMas($trae->paraBase()),
            $suelta,
        )).'</strong>'];

        $formas = app(FormasDeCobro::class);
        $filas = $get('../../'.self::CAMPO);

        foreach (is_array($filas) ? $filas : [] as $otra) {
            $suUnidad = is_array($otra) ? self::unidad($otra['unidad_id'] ?? null) : null;
            $suContenido = is_array($otra) ? NumeroDeFormulario::aDecimal($otra['unidades_por_presentacion'] ?? null) : null;

            if (! $suUnidad instanceof Unidad || ! $suContenido instanceof Decimal) {
                continue;
            }

            $adentro = $formas->cuantosTrae($envase, $trae, $suUnidad->id, $suContenido);

            if ($adentro instanceof Decimal) {
                $partes[] = 'trae '.ItemPresentacion::sinCerosDeMas($adentro->paraBase()).' '.e($suUnidad->codigo);
            }

            if ($formas->cuantosTrae($suUnidad, $suContenido, $envase->id, $trae) instanceof Decimal) {
                $partes[] = 'sale también de '.e($suUnidad->codigo.' X '.ItemPresentacion::sinCerosDeMas($suContenido->paraBase()));
            }
        }

        if (self::esSi($get('usada'))) {
            $era = $get('era');
            $cambio = is_string($era) && $get('era_clave') !== self::clave($envase->id, $trae->paraBase());

            $partes[] = $cambio
                ? '<span style="color:rgb(217 119 6)">antes era '.e($era).': desde hoy se vende este y los precios se '
                    .'recalculan solos con el mismo mínimo; lo que ya entró sigue como entró</span>'
                : '<span style="opacity:.6">ya entró mercadería así; si cambia, los precios se ajustan solos</span>';
        }

        return new HtmlString(
            '<div style="font-size:.875rem;line-height:1.4">'.implode(' · ', $partes)
            .($esLaPrincipal ? self::marcaDePrincipal() : '').'</div>'
        );
    }

    // ── El precio, en el alta ─────────────────────────────────────────

    /**
     * ¿Esta fila es la principal? Su mínimo es obligatorio.
     */
    private static function esLaPrincipal(Get $get, Component $component): bool
    {
        return self::principalEfectiva($get('../../'.self::CAMPO), $get('../../'.self::SUELTA_PRINCIPAL))
            === self::claveDeLaFila($component);
    }

    /**
     * ¿Esta fila trae igual o más que la principal? Entonces no lleva
     * mínimo propio: sale de la principal, sin recargo
     * (`CalculadoraDePreciosPorForma`). Escribirlo no cambiaría nada.
     */
    private static function esMasGrandeQueLaPrincipal(Get $get, Component $component): bool
    {
        $filas = $get('../../'.self::CAMPO);
        $principal = self::principalEfectiva($filas, $get('../../'.self::SUELTA_PRINCIPAL));

        if ($principal === self::claveDeLaFila($component)) {
            return false;
        }

        $trae = NumeroDeFormulario::aDecimal($get('unidades_por_presentacion'));

        if (! $trae instanceof Decimal) {
            return false;
        }

        if ($principal === self::LA_SUELTA) {
            return $trae->mayorQue('1');
        }

        $fila = is_array($filas) ? ($filas[$principal] ?? null) : null;
        $deLaPrincipal = is_array($fila) ? NumeroDeFormulario::aDecimal($fila['unidades_por_presentacion'] ?? null) : null;

        return $deLaPrincipal instanceof Decimal && ! $trae->menorQue($deLaPrincipal);
    }

    private static function claveDeLaFila(Component $component): string
    {
        return Str::afterLast($component->getContainer()->getStatePath(), '.');
    }

    /**
     * «Así queda el precio»: cada forma con su lista y lo que paga cada
     * edad, calculado con lo que hay escrito ahora mismo, por el MISMO
     * cálculo que se guarda (`PreciosDesdeLosMinimos`).
     *
     * El producto todavía no existe: se arma en memoria, sin guardar, con
     * ids negativos para que la principal no se confunda con los demás
     * envases. Nada de esto toca la base salvo los descuentos de ley.
     */
    private static function vistaPrevia(Get $get): HtmlString
    {
        $estadoDelTipo = $get('tipo');
        $tipo = $estadoDelTipo instanceof TipoItem
            ? $estadoDelTipo
            : (is_string($estadoDelTipo) ? TipoItem::tryFrom($estadoDelTipo) : null);
        $suelta = self::unidad($get('unidad_dispensacion_id'));

        if (! $tipo instanceof TipoItem || ! $suelta instanceof Unidad) {
            return self::enGris('Elegí el tipo y en qué se dispensa, escribí el precio de la principal y acá aparece lo que paga cada edad.');
        }

        $filas = $get(self::CAMPO);
        $filas = is_array($filas) ? $filas : [];
        $principal = self::principalEfectiva($filas, $get(self::SUELTA_PRINCIPAL));

        $presentaciones = [];
        $porEnvase = [];
        $falso = 0;

        foreach ($filas as $clave => $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $unidad = self::unidad($fila['unidad_id'] ?? null);
            $trae = NumeroDeFormulario::aDecimal($fila['unidades_por_presentacion'] ?? null);

            if (! $unidad instanceof Unidad || ! $trae instanceof Decimal || ! $trae->mayorQue('1')) {
                continue;
            }

            $presentacion = new ItemPresentacion;
            $presentacion->forceFill([
                'id'                        => --$falso,
                'unidad_id'                 => $unidad->id,
                'unidades_por_presentacion' => $trae->paraBase(),
                'es_predeterminada'         => (string) $clave === $principal,
                'nombre'                    => ItemPresentacion::comoSeEnvasa(
                    $unidad->codigo,
                    ItemPresentacion::sinCerosDeMas($trae->paraBase()),
                    $suelta->codigo,
                ),
            ]);
            $presentacion->setRelation('unidad', $unidad);
            $presentaciones[] = $presentacion;

            $minimo = NumeroDeFormulario::aDecimal($fila['minimo'] ?? null);

            if ($minimo instanceof Decimal) {
                $porEnvase[PreciosDesdeLosMinimos::clave($unidad->id, $trae)] = $minimo;
            }
        }

        $producto = new Producto;
        $producto->forceFill([
            'tipo'                      => $tipo,
            'unidad_dispensacion_id'    => $suelta->id,
            'categoria_legal_descuento' => CategoriaLegalDeDescuento::sugeridaPara($tipo),
        ]);
        $producto->setRelation('unidadDispensacion', $suelta);

        try {
            $precios = app(PreciosDesdeLosMinimos::class)->calcular(
                $producto,
                collect($presentaciones),
                NumeroDeFormulario::aDecimal($get(self::MINIMO_SUELTA)),
                $porEnvase,
                now(),
            );
        } catch (PrecioNoFijableException $e) {
            return self::enGris($e->getMessage());
        }

        /*
         * Una tabla de verdad, con borde y encabezado, y los números
         * alineados por la derecha con cifras del mismo ancho: es lo que se
         * compara de una mirada (Mauricio, 2-dic-2026: «más profesional y
         * empresarial»).
         */
        $th = 'padding:.5rem .75rem;font-size:.6875rem;font-weight:600;letter-spacing:.04em;text-transform:uppercase;opacity:.7';
        $encabezado = '<th style="text-align:left;'.$th.'">Se vende</th>'
            .'<th style="text-align:right;'.$th.'">Precio</th>';

        $primera = $precios->formas === [] ? null : $precios->formas[0];

        foreach ($primera instanceof PrecioDeForma ? $primera->porEdad : [] as $edad) {
            $encabezado .= '<th style="text-align:right;'.$th.'">'.e($edad['rango']->etiqueta()).'</th>';
        }

        $td = 'padding:.55rem .75rem;text-align:right;font-variant-numeric:tabular-nums';
        $cuerpo = '';

        foreach ($precios->formas as $forma) {
            $cuerpo .= '<tr style="border-top:1px solid rgba(127,127,127,.2)">'
                .'<td style="padding:.55rem .75rem;font-weight:500">'.e($forma->rotulo)
                .($forma->esLaPrincipal ? self::marcaDePrincipal() : '').'</td>'
                .'<td style="'.$td.';font-weight:700">'.e($forma->lista->formateado()).'</td>';

            foreach ($forma->porEdad as $edad) {
                $cuerpo .= '<td style="'.$td.'">'.e($edad['paga']->formateado()).'</td>';
            }

            $cuerpo .= '</tr>';
        }

        return new HtmlString(
            '<div style="max-width:44rem;border:1px solid rgba(127,127,127,.25);border-radius:.75rem;overflow:hidden">'
            .'<table style="width:100%;font-size:.875rem;border-collapse:collapse">'
            .'<thead style="background:rgba(127,127,127,.08)"><tr>'.$encabezado.'</tr></thead>'
            .'<tbody>'.$cuerpo.'</tbody></table></div>'
            .'<p style="margin-top:.5rem;font-size:.8125rem;opacity:.7">'
            .e(LoQueCubreElPrecio::explicacion($precios->cubre)).'</p>'
        );
    }

    private static function enGris(string $texto): HtmlString
    {
        return new HtmlString('<span style="font-size:.8125rem;opacity:.7">'.e($texto).'</span>');
    }

    // ── Agregar ───────────────────────────────────────────────────────

    /**
     * «+ Blíster», «+ Caja», «+ Frasco» y «+ Otra». Cada uno agrega una
     * fila con el envase ya elegido: falta solo el número.
     *
     * @return list<Action>
     */
    private static function botonesDeAgregar(): array
    {
        $botones = [];

        foreach (self::DE_UN_CLIC as $codigo => $rotulo) {
            $botones[] = Action::make('agregar_'.mb_strtolower($codigo))
                ->label($rotulo)
                ->icon('heroicon-m-plus')
                ->color('gray')
                ->size(Size::Small)
                /*
                 * No se ofrece si la unidad no existe, ni si es la misma
                 * en que se dispensa: «FRASCO» de un producto que se
                 * vende por frasco sería la unidad suelta otra vez.
                 */
                ->visible(function (Get $get) use ($codigo): bool {
                    $unidad = self::delCodigo($codigo);

                    return $unidad instanceof Unidad
                        && $unidad->id !== self::entero($get('unidad_dispensacion_id'));
                })
                ->action(function (Get $get, Set $set) use ($codigo): void {
                    self::agregarFila($get, $set, self::delCodigo($codigo)?->id);
                });
        }

        $botones[] = Action::make('agregar_otra')
            ->label('Otra')
            ->icon('heroicon-m-plus')
            ->color('gray')
            ->size(Size::Small)
            ->action(function (Get $get, Set $set): void {
                self::agregarFila($get, $set, null);
            });

        return $botones;
    }

    private static function agregarFila(Get $get, Set $set, ?int $unidad): void
    {
        $filas = $get(self::CAMPO);
        $filas = is_array($filas) ? $filas : [];

        $filas[(string) Str::uuid()] = [
            'presentacion_id'           => null,
            'usada'                     => false,
            'principal'                 => false,
            'era'                       => null,
            'era_clave'                 => null,
            'unidad_id'                 => $unidad,
            'unidades_por_presentacion' => null,
            'minimo'                    => null,
            'minimo_era'                => null,
        ];

        $set(self::CAMPO, $filas);
    }

    // ── Validación ────────────────────────────────────────────────────

    /**
     * La misma forma dos veces —CAJA de 100 y CAJA de 100— es la misma
     * presentación cargada dos veces, y la base la rechaza con un error
     * de SQL. Acá se dice cuál está repetida.
     */
    private static function sinRepetidas(mixed $filas, Closure $fail): void
    {
        $vistas = [];

        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $unidad = self::unidad($fila['unidad_id'] ?? null);
            $trae = NumeroDeFormulario::aDecimal($fila['unidades_por_presentacion'] ?? null);

            if (! $unidad instanceof Unidad || ! $trae instanceof Decimal) {
                continue;
            }

            $clave = $unidad->id.':'.$trae->paraBase();

            if (isset($vistas[$clave])) {
                $fail(sprintf(
                    '«%s de %s» está dos veces. Quitá una de las dos filas.',
                    $unidad->codigo,
                    ItemPresentacion::sinCerosDeMas($trae->paraBase()),
                ));

                return;
            }

            $vistas[$clave] = true;
        }
    }

    // ── Unidades ──────────────────────────────────────────────────────

    /**
     * Los envases que se pueden elegir: lo que se cuenta, menos la unidad
     * suelta —que ya es la primera forma—. La que tiene la fila se deja
     * siempre, aunque no cumpla, para que no aparezca el campo en blanco.
     *
     * @return array<int, string>
     */
    private static function envasesPosibles(mixed $dispensacion, mixed $actual): array
    {
        $suelta = self::entero($dispensacion);
        $elegida = self::entero($actual);

        return self::unidades()
            ->filter(fn (Unidad $unidad): bool => $unidad->id === $elegida
                || ($unidad->magnitud === MagnitudDeMedida::Conteo && $unidad->id !== $suelta))
            ->mapWithKeys(fn (Unidad $unidad): array => [$unidad->id => $unidad->etiqueta()])
            ->all();
    }

    private static function codigoDe(mixed $unidad): ?string
    {
        return self::unidad($unidad)?->codigo;
    }

    private static function unidad(mixed $id): ?Unidad
    {
        $id = self::entero($id);

        if ($id === null) {
            return null;
        }

        $unidad = self::unidades()->firstWhere('id', $id);

        return $unidad instanceof Unidad ? $unidad : null;
    }

    private static function delCodigo(string $codigo): ?Unidad
    {
        $unidad = self::unidades()->firstWhere('codigo', $codigo);

        return $unidad instanceof Unidad ? $unidad : null;
    }

    /**
     * Todas las unidades, una vez por petición.
     *
     * Cada fila pregunta tres cosas —qué envases ofrecer, en qué se
     * cuenta y cómo se lee— y con una consulta por pregunta la ficha
     * hacía una decena por cada tecla. Son veinte y pico filas: se leen
     * enteras una vez. `once()` y no una propiedad estática, que en los
     * tests quedaba vieja de una prueba a la otra (§9.C8).
     *
     * @return Collection<int, Unidad>
     */
    private static function unidades(): Collection
    {
        return once(fn (): Collection => Unidad::query()
            ->orderBy('nombre')
            ->get(['id', 'codigo', 'nombre', 'simbolo', 'magnitud', 'contiene_envases']));
    }

    // ── La principal ──────────────────────────────────────────────────

    /**
     * La estrella: de una fila (sin clave, la pone el repetidor en
     * `$arguments`) o de la línea de la suelta.
     *
     * Llena si es la principal y vacía si no; el globo dice si la eligió
     * alguien o es la automática. Un clic la mueve acá.
     */
    private static function estrella(?string $deLaSuelta = null): Action
    {
        $cual = static fn (array $arguments): ?string => $deLaSuelta
            ?? (is_string($arguments['item'] ?? null) ? $arguments['item'] : null);

        return Action::make($deLaSuelta === null ? 'hacer_principal' : 'suelta_principal')
            ->iconButton()
            ->icon(fn (array $arguments, Get $get): string => self::laPrincipalEs($get, $cual($arguments))
                ? 'heroicon-s-star'
                : 'heroicon-o-star')
            ->color(fn (array $arguments, Get $get): string => self::laPrincipalEs($get, $cual($arguments))
                ? 'warning'
                : 'gray')
            ->tooltip(fn (array $arguments, Get $get): string => self::globoDeLaEstrella($get, $cual($arguments)))
            ->action(function (array $arguments, Get $get, Set $set) use ($cual): void {
                self::marcarLaPrincipal($get, $set, $cual($arguments));
            });
    }

    private static function laPrincipalEs(Get $get, ?string $cual): bool
    {
        return $cual !== null
            && self::principalEfectiva($get(self::CAMPO), $get(self::SUELTA_PRINCIPAL)) === $cual;
    }

    private static function globoDeLaEstrella(Get $get, ?string $cual): string
    {
        if (! self::laPrincipalEs($get, $cual)) {
            return 'Hacerla la principal';
        }

        if (self::hayUnaElegida($get(self::CAMPO), $get(self::SUELTA_PRINCIPAL))) {
            return 'Es la principal';
        }

        return $cual === self::LA_SUELTA
            ? 'Es la principal porque no hay envases.'
            : 'Es la principal porque es la más grande. Tocá la estrella de otra para cambiarla.';
    }

    private static function marcarLaPrincipal(Get $get, Set $set, ?string $cual): void
    {
        if ($cual === null) {
            return;
        }

        $filas = $get(self::CAMPO);
        $marcadas = [];

        foreach (is_array($filas) ? $filas : [] as $clave => $fila) {
            $marcadas[$clave] = is_array($fila)
                ? [...$fila, 'principal' => (string) $clave === $cual]
                : $fila;
        }

        $set(self::CAMPO, $marcadas);
        $set(self::SUELTA_PRINCIPAL, $cual === self::LA_SUELTA);
    }

    /**
     * Cuál es la principal ahora mismo: la fila marcada, la suelta si se
     * marcó, o —si nadie eligió— la más grande, y la suelta si no hay
     * envases. Es la misma regla que aplica el servicio al guardar.
     */
    private static function principalEfectiva(mixed $filas, mixed $sueltaPrincipal): string
    {
        $filas = is_array($filas) ? $filas : [];

        foreach ($filas as $clave => $fila) {
            if (is_array($fila) && self::esSi($fila['principal'] ?? null)) {
                return (string) $clave;
            }
        }

        if (self::esSi($sueltaPrincipal)) {
            return self::LA_SUELTA;
        }

        $mayor = self::LA_SUELTA;
        $mayorContenido = null;

        foreach ($filas as $clave => $fila) {
            $contenido = is_array($fila) ? NumeroDeFormulario::aDecimal($fila['unidades_por_presentacion'] ?? null) : null;

            if ($contenido instanceof Decimal
                && $contenido->mayorQue('0')
                && (! $mayorContenido instanceof Decimal || $contenido->mayorQue($mayorContenido))
            ) {
                $mayor = (string) $clave;
                $mayorContenido = $contenido;
            }
        }

        return $mayor;
    }

    private static function hayUnaElegida(mixed $filas, mixed $sueltaPrincipal): bool
    {
        if (self::esSi($sueltaPrincipal)) {
            return true;
        }

        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (is_array($fila) && self::esSi($fila['principal'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    private static function marcaDePrincipal(): string
    {
        return '<span style="margin-left:.5rem;display:inline-flex;align-items:center;gap:.25rem;padding:.0625rem .5rem;'
            .'border-radius:9999px;border:1px solid rgba(245,158,11,.4);background:rgba(245,158,11,.12);'
            .'color:rgb(245 158 11);font-size:.6875rem;font-weight:600;letter-spacing:.03em;vertical-align:middle">'
            .'★ PRINCIPAL</span>';
    }

    /**
     * ¿La fila de esta clave es de una forma por la que ya entró
     * mercadería? Se lee del estado crudo y no de la fila armada: el
     * botón de quitar se pregunta antes de que la fila se dibuje.
     */
    private static function filaUsada(mixed $filas, mixed $clave): bool
    {
        if (! is_array($filas) || ! is_string($clave) || ! is_array($filas[$clave] ?? null)) {
            return false;
        }

        return self::esSi($filas[$clave]['usada'] ?? null);
    }

    /**
     * «7:10.0000»: el envase y lo que trae, para saber si una fila usada
     * cambió desde que se abrió la ficha.
     */
    private static function clave(mixed $unidad, mixed $contenido): string
    {
        $decimal = NumeroDeFormulario::aDecimal($contenido);

        return self::entero($unidad).':'.($decimal instanceof Decimal ? $decimal->paraBase() : '');
    }

    public static function esSi(mixed $valor): bool
    {
        return $valor === true || $valor === 1 || $valor === '1';
    }

    private static function entero(mixed $valor): ?int
    {
        return is_numeric($valor) ? (int) $valor : null;
    }
}
