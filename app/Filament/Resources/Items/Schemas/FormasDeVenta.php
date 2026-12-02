<?php

declare(strict_types=1);

namespace App\Filament\Resources\Items\Schemas;

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\MagnitudDeMedida;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\PrecioNoFijableException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\Monto;
use App\Domain\ValueObjects\PrecioDeForma;
use App\Domain\ValueObjects\PreciosPorForma;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\PrecioMinimo;
use App\Models\Producto;
use App\Models\Unidad;
use App\Services\FormasDeCobro;
use App\Services\PreciosDesdeLosMinimos;
use App\Services\SincronizadorDeFormasDeVenta;
use App\Support\ContextoSede;
use App\Support\LoQueCubreElPrecio;
use App\Support\NumeroDeFormulario;
use Carbon\Carbon;
use Carbon\CarbonInterface;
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
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Size;
use Illuminate\Database\Eloquent\Builder;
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
 * ─────────────────────────────────────────────────────────────────────
 * UNA SOLA TABLA, A TODO EL ANCHO (2-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «en precio debería poder cambiarse en esa tabla, usar todo
 * el espacio horizontal y el resto ser más compacto». La unidad suelta es
 * la primera fila de la misma tabla —no se quita, su forma la da «Se
 * dispensa en»— y cada fila trae su precio escrito y lo que paga la 3.ª y
 * la 4.ª edad, en vivo. Debajo, una sola línea: de dónde sale el precio, o
 * qué falta para calcularlo.
 *
 * ⚠️ La fila de la suelta se reconoce por `es_suelta`, NUNCA por su clave:
 * el repetidor de Filament le pone un uuid nuevo a cada fila al hidratar, y
 * al guardar entrega una lista sin claves. Donde se habla de «la
 * principal», la suelta se sigue llamando `suelta` (`LA_SUELTA`).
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
     * El porqué de un precio cambiado en la ficha.
     */
    public const MOTIVO = 'precio_motivo';

    /**
     * Si la principal es la unidad suelta —la bolsa de suero, la
     * ampolla— y no un envase.
     */
    public const SUELTA_PRINCIPAL = 'la_suelta_es_principal';

    /**
     * La clave de la fila de la unidad suelta: la primera de la tabla, la
     * que no se quita. Cada fila guarda su precio en `minimo` y lo que
     * valía al abrir la ficha en `minimo_era`.
     */
    public const LA_SUELTA = 'suelta';

    /**
     * Desde cuándo rigen los precios que muestra la tabla, si no es hoy.
     * Solo para mostrar: no se guarda.
     */
    public const RIGE_DESDE = 'precios_rigen_desde';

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

            Hidden::make(self::RIGE_DESDE)
                ->dehydrated(false),

            Repeater::make(self::CAMPO)
                ->label('Formas de venta y precios')
                ->hintIcon(
                    'heroicon-o-information-circle',
                    'Cómo sale del estante y a cuánto. La primera es la unidad suelta, la de «Se dispensa en»; '
                    .'cada envase que agregues se recibe y se vende sin abrir, y un blíster sale también de una '
                    .'caja que lo trae. La estrella marca la principal: la caja en las tabletas, el frasco en un '
                    .'jarabe, la bolsa en un suero. El precio es el de la hoja del hospital: una forma más chica '
                    .'vacía lleva el recargo de «Márgenes y recargos», y las más grandes que la principal salen de ella.',
                )
                ->columnSpanFull()
                ->default(fn (): array => [self::LA_SUELTA => self::filaDeLaSuelta(null, null)])
                /*
                 * ⚠️ Las columnas van en el MISMO orden que los campos: la
                 * tabla las empareja por posición, y los `Hidden` no
                 * cuentan.
                 */
                ->table([
                    TableColumn::make('Forma')->width('25%'),
                    TableColumn::make('Equivale a')->width('25%'),
                    TableColumn::make('Precio')->width('20%')->alignment(Alignment::End),
                    TableColumn::make('Tercera edad')->width('12%')->alignment(Alignment::End),
                    TableColumn::make('Cuarta edad')->width('12%')->alignment(Alignment::End),
                ])
                /*
                 * El aspecto es el de «Precio vigente» (`precios-del-item`):
                 * encabezado tenue, sin rayas verticales y la principal
                 * resaltada. Lo pone `estilos-formas-de-venta`, que el
                 * panel carga en el `<head>` (§9.A7).
                 */
                ->extraAttributes(['class' => 'fv'])
                ->schema([
                    Hidden::make('es_suelta'),
                    Hidden::make('presentacion_id'),
                    Hidden::make('usada'),
                    Hidden::make('principal'),
                    /*
                     * Cómo era al abrir la ficha, para decir «antes era
                     * BLISTER X 10» mientras se cambia una ya usada, y
                     * «Antes: L 8.00» mientras se cambia un precio.
                     */
                    Hidden::make('era'),
                    Hidden::make('era_clave'),
                    Hidden::make('minimo_era'),

                    /*
                     * La forma: en la suelta, su nombre en letra (es la de
                     * «Se dispensa en», no se elige); en un envase, el
                     * selector. La principal lleva su marca, que es también
                     * lo que pinta la fila (`estilos-formas-de-venta`).
                     */
                    Group::make([
                        Placeholder::make('forma_de_la_suelta')
                            ->hiddenLabel()
                            ->visible(fn (Get $get): bool => self::esLaSuelta($get))
                            ->content(fn (Get $get, Placeholder $component): HtmlString => self::nombreDeLaSuelta($get, $component)),

                        Select::make('unidad_id')
                            ->hiddenLabel()
                            ->visible(fn (Get $get): bool => ! self::esLaSuelta($get))
                            ->options(fn (Get $get): array => self::envasesPosibles(
                                $get('../../unidad_dispensacion_id'),
                                $get('unidad_id'),
                            ))
                            ->placeholder('Envase')
                            ->required()
                            ->native(false)
                            ->live()
                            ->helperText(fn (Get $get, Select $component): ?HtmlString => self::esLaPrincipal($get, $component)
                                ? new HtmlString(self::marcaDePrincipal())
                                : null),
                    ]),

                    Group::make([
                        Placeholder::make('trae_la_suelta')
                            ->hiddenLabel()
                            ->visible(fn (Get $get): bool => self::esLaSuelta($get))
                            ->content(new HtmlString('<div class="fv-texto fv-tenue">Se vende suelta</div>')),

                        TextInput::make('unidades_por_presentacion')
                            ->hiddenLabel()
                            ->visible(fn (Get $get): bool => ! self::esLaSuelta($get))
                            ->placeholder('¿Cuántas?')
                            ->required()
                            ->numeric()
                            /*
                             * Un envase trae MÁS de una: el ROLLO X 1 del
                             * algodón era la bolita otra vez, y el precio
                             * que se le escribía se perdía sin aviso
                             * (Mauricio, 2-dic-2026). Uno ya usado no se
                             * frena: se reemplaza (§9.M21).
                             */
                            ->rules([
                                fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    $trae = NumeroDeFormulario::aDecimal($value);

                                    if (! self::esSi($get('usada')) && (! $trae instanceof Decimal || ! $trae->mayorQue('1'))) {
                                        $fail(self::traeUnoSolo($get));
                                    }
                                },
                            ])
                            /*
                             * «1 ROLLO = 286 UND»: se lee cuántas de la
                             * suelta salen de un envase, no cuántos
                             * envases (Mauricio leía «1» como «1 rollo»).
                             */
                            ->prefix(fn (Get $get): ?string => ($envase = self::unidad($get('unidad_id'))) instanceof Unidad
                                ? '1 '.$envase->nombre.' ='
                                : null)
                            ->suffix(fn (Get $get): ?string => self::codigoDe($get('../../unidad_dispensacion_id')))
                            ->live(onBlur: true)
                            ->helperText(fn (Get $get): ?HtmlString => self::relacionDeLaFila($get))
                            /*
                             * La fila que se acaba de agregar con «+ Caja»
                             * llega con el cursor puesto acá: el envase ya
                             * está elegido y lo único que falta es el
                             * número. Solo si está vacío, para que al abrir
                             * la ficha el cursor no salte a la primera fila.
                             */
                            ->extraInputAttributes([
                                'x-init' => "\$el.value === '' && \$nextTick(() => \$el.focus())",
                            ]),
                    ]),

                    TextInput::make('minimo')
                        ->hiddenLabel()
                        ->prefix('L')
                        ->extraInputAttributes(['class' => 'fv-precio'])
                        ->numeric()
                        ->minValue(0.01)
                        ->live(onBlur: true)
                        /*
                         * Obligatorio solo en el alta: en la ficha, un
                         * producto sin precio —un kit de laboratorio, que no
                         * se vende— tiene que poder guardarse igual.
                         */
                        ->required(fn (Get $get, TextInput $component, string $operation): bool => $operation === 'create'
                            && self::esLaPrincipal($get, $component))
                        /*
                         * Cada forma con su precio (Mauricio, 2-dic-2026):
                         * una más grande que la principal también se
                         * escribe, y al escribirle su precio pasa a ser la
                         * principal. Las demás quedan con el suyo: las más
                         * chicas que la principal llevan precio propio.
                         */
                        ->afterStateUpdated(function (Get $get, Set $set, TextInput $component, mixed $state): void {
                            if (NumeroDeFormulario::aDecimal($state) instanceof Decimal
                                && self::esMasGrandeQueLaPrincipal($get, $component)) {
                                self::marcarLaPrincipal($get, $set, self::claveDeLaFila($get, $component), '../../');
                            }
                        })
                        ->placeholder(fn (Get $get, TextInput $component): string => match (true) {
                            self::esMasGrandeQueLaPrincipal($get, $component) => 'Sale de la principal',
                            self::esLaPrincipal($get, $component)             => '0.00',
                            default                                           => 'Opcional',
                        })
                        ->helperText(fn (Get $get, TextInput $component): ?string => self::notaDelPrecioDeLaFila($get, $component)),

                    Placeholder::make('tercera_edad')
                        ->hiddenLabel()
                        ->content(fn (Get $get, Placeholder $component): HtmlString => self::loQuePaga($get, $component, 0)),

                    Placeholder::make('cuarta_edad')
                        ->hiddenLabel()
                        ->content(fn (Get $get, Placeholder $component): HtmlString => self::loQuePaga($get, $component, 1)),
                ])
                ->addable(false)
                ->reorderable(false)
                ->extraItemActions([self::estrella()])
                ->deleteAction(fn (Action $action): Action => $action
                    ->tooltip('Quitar esta forma de venta')
                    ->visible(fn (array $arguments, Repeater $component): bool => ! self::filaDeLaSueltaEn(
                        $component->getRawState(),
                        $arguments['item'] ?? null,
                    ) && ! self::filaUsada($component->getRawState(), $arguments['item'] ?? null)))
                ->rules([
                    fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        self::sinRepetidas($value, $fail);
                    },
                ]),

            Actions::make(self::botonesDeAgregar())
                ->columnSpanFull(),

            Placeholder::make('asi_queda_el_precio')
                ->hiddenLabel()
                ->columnSpanFull()
                ->content(fn (Get $get): HtmlString => self::notaDelPrecio($get)),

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
                ->helperText('Rige desde hoy; si hoy ya se cobró con el precio de hoy, desde mañana. Lo de antes queda en el historial de precios.')
                ->columnSpanFull()
                ->visible(fn (Get $get, string $operation): bool => $operation === 'edit'
                    && self::cambiaronLosPrecios($get(self::CAMPO))),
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
         * de quien mira, que es el que se cobra en su mostrador. La suelta
         * va primero, en su propia fila.
         */
        $sedeId = ContextoSede::actualId();
        $desde = self::desdeCuandoRigeLoUltimo($item, $sedeId);
        $minimos = app(PreciosDesdeLosMinimos::class)->minimosDe($item, $desde ?? now(), $sedeId);
        $conPrecio = [self::LA_SUELTA => self::filaDeLaSuelta($item->unidad_dispensacion_id, $minimos['suelta']?->redondeado(2))];

        foreach ($filas as $clave => $fila) {
            $trae = Decimal::de($fila['unidades_por_presentacion']);
            $minimo = ($minimos['envases'][PreciosDesdeLosMinimos::clave($fila['unidad_id'], $trae)] ?? null)?->redondeado(2);

            $conPrecio[$clave] = [...$fila, 'es_suelta' => false, 'minimo' => $minimo, 'minimo_era' => $minimo];
        }

        return [
            self::CAMPO            => $conPrecio,
            self::SUELTA_PRINCIPAL => $filas !== [] && $ningunaMarcada,
            self::RIGE_DESDE       => $desde?->format('d/m/Y'),
        ];
    }

    /**
     * Si lo último que se escribió rige más adelante —con el precio de hoy
     * ya se cobró y el nuevo arranca mañana—, el día en que arranca. La
     * ficha muestra ESO: es lo que se escribió, y mostrar el de hoy hacía
     * creer que no se había guardado (Mauricio, 2-dic-2026). `null` si lo
     * último ya rige.
     */
    private static function desdeCuandoRigeLoUltimo(Item $item, ?int $sedeId): ?CarbonInterface
    {
        $hoy = now()->startOfDay();

        $ultimo = PrecioMinimo::query()
            ->where('item_id', $item->id)
            ->where(function (Builder $consulta) use ($sedeId): void {
                $consulta->whereNull('sede_id');

                if ($sedeId !== null) {
                    $consulta->orWhere('sede_id', $sedeId);
                }
            })
            ->whereDate('vigencia_desde', '>', $hoy->toDateString())
            ->max('vigencia_desde');

        return is_string($ultimo) ? Carbon::parse($ultimo)->startOfDay() : null;
    }

    /**
     * La fila de la unidad suelta: la primera, la que no se quita. Su
     * forma la da «Se dispensa en» y trae una.
     *
     * @return array{es_suelta: true, presentacion_id: null, usada: false, principal: false, era: null, era_clave: null, unidad_id: int|null, unidades_por_presentacion: string, minimo: string|null, minimo_era: string|null}
     */
    public static function filaDeLaSuelta(mixed $dispensacion, ?string $minimo): array
    {
        return [
            'es_suelta'                 => true,
            'presentacion_id'           => null,
            'usada'                     => false,
            'principal'                 => false,
            'era'                       => null,
            'era_clave'                 => null,
            'unidad_id'                 => self::entero($dispensacion),
            'unidades_por_presentacion' => '1',
            'minimo'                    => $minimo,
            'minimo_era'                => $minimo,
        ];
    }

    /**
     * ¿Algún precio quedó distinto de como abrió la ficha? Una fila sin
     * `minimo` —el campo apagado de un envase más grande que la
     * principal— no cuenta: no se puede escribir.
     */
    public static function cambiaronLosPrecios(mixed $filas): bool
    {
        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (is_array($fila) && array_key_exists('minimo', $fila) && self::distinto($fila['minimo'], $fila['minimo_era'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lo escrito en la fila de la suelta.
     */
    public static function minimoDeLaSuelta(mixed $filas): ?Decimal
    {
        foreach (is_array($filas) ? $filas : [] as $clave => $fila) {
            if (is_array($fila) && self::esDeLaSuelta($clave, $fila)) {
                return NumeroDeFormulario::aDecimal($fila['minimo'] ?? null);
            }
        }

        return null;
    }

    /**
     * Lo escrito en cada envase, por `PreciosDesdeLosMinimos::clave()`.
     *
     * @return array<string, Decimal|null>
     */
    public static function minimosPorEnvase(mixed $filas): array
    {
        $porEnvase = [];

        foreach (is_array($filas) ? $filas : [] as $clave => $fila) {
            if (! is_array($fila) || self::esDeLaSuelta($clave, $fila)) {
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
     * ¿Esta fila es la de la suelta? Por la clave o por la marca: la
     * marca es la que sobrevive si alguien arma las filas a mano.
     *
     * @param array<mixed> $fila
     */
    private static function esDeLaSuelta(int|string $clave, array $fila): bool
    {
        return $clave === self::LA_SUELTA || self::esSi($fila['es_suelta'] ?? null);
    }

    private static function esLaSuelta(Get $get): bool
    {
        return self::esSi($get('es_suelta'));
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

        foreach ($filas as $clave => $fila) {
            if (! is_array($fila) || self::esDeLaSuelta($clave, $fila)) {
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

        foreach (is_array($filas) ? $filas : [] as $clave => $fila) {
            if (! is_array($fila) || self::esDeLaSuelta($clave, $fila)) {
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
     * Debajo de «Trae»: «trae 10 BLISTER», con lo que hay escrito ahora
     * mismo en la ficha. La marca de la principal va en la forma.
     *
     * La relación entre envases se dice acá porque es lo que decide de
     * dónde sale un blíster sin abrir (`FormasDeCobro::cuantosTrae()`), y
     * quien carga el producto tiene que poder verla antes de guardar.
     */
    private static function relacionDeLaFila(Get $get): ?HtmlString
    {
        $envase = self::unidad($get('unidad_id'));
        $trae = NumeroDeFormulario::aDecimal($get('unidades_por_presentacion'));

        if (! $envase instanceof Unidad || ! $trae instanceof Decimal || ! $trae->mayorQue('0')) {
            return null;
        }

        $partes = [];
        $formas = app(FormasDeCobro::class);
        $filas = $get('../../'.self::CAMPO);

        foreach (is_array($filas) ? $filas : [] as $clave => $otra) {
            if (! is_array($otra) || self::esDeLaSuelta($clave, $otra)) {
                continue;
            }

            $suUnidad = self::unidad($otra['unidad_id'] ?? null);
            $suContenido = NumeroDeFormulario::aDecimal($otra['unidades_por_presentacion'] ?? null);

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
                ? '<span class="fv-ojo">antes era '.e($era).': desde hoy se vende este y los precios se '
                    .'recalculan solos con el mismo mínimo; lo que ya entró sigue como entró</span>'
                : 'ya entró mercadería así';
        }

        return $partes === []
            ? null
            : new HtmlString('<span class="fv-nota">'.implode(' · ', $partes).'</span>');
    }

    /**
     * La forma de la suelta, en letra: la unidad de «Se dispensa en», con
     * la marca si es la principal. Antes de elegir la unidad, lo que falta.
     */
    private static function nombreDeLaSuelta(Get $get, Component $component): HtmlString
    {
        $unidad = self::unidad($get('../../unidad_dispensacion_id'));

        if (! $unidad instanceof Unidad) {
            return new HtmlString('<div class="fv-texto fv-tenue">Primero «Se dispensa en»</div>');
        }

        return new HtmlString(
            '<div class="fv-texto"><span class="fv-forma">'.e($unidad->nombre).'</span>'
            .(self::esLaPrincipal($get, $component) ? self::marcaDePrincipal() : '')
            .'</div>'
        );
    }

    /**
     * Por qué no se acepta un envase que trae una sola: «Trae» no es
     * cuántos envases, es cuántas de la suelta salen de uno (Mauricio,
     * 2-dic-2026, leyó «1» como «1 rollo»).
     */
    private static function traeUnoSolo(Get $get): string
    {
        $suelta = self::unidad($get('../../unidad_dispensacion_id'))->nombre ?? 'UNIDAD';
        $envase = self::unidad($get('unidad_id'))->nombre ?? 'envase';

        return "1 {$envase} no es 1 {$suelta}: escribí cuántas {$suelta} salen de 1 {$envase} "
            .'(el rollo de algodón, 286). Es para llevar la existencia; el precio de cada una es el que escribís.';
    }

    // ── El precio, en el alta ─────────────────────────────────────────

    /**
     * ¿Esta fila es la principal? Su mínimo es obligatorio.
     */
    private static function esLaPrincipal(Get $get, Component $component): bool
    {
        return self::principalEfectiva($get('../../'.self::CAMPO), $get('../../'.self::SUELTA_PRINCIPAL))
            === self::claveDeLaFila($get, $component);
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

        if ($principal === self::claveDeLaFila($get, $component)) {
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

    /**
     * Cómo se llama esta fila al hablar de la principal: `suelta` la de la
     * suelta, su clave las demás.
     */
    private static function claveDeLaFila(Get $get, Component $component): string
    {
        return self::esLaSuelta($get)
            ? self::LA_SUELTA
            : Str::afterLast($component->getContainer()->getStatePath(), '.');
    }

    /**
     * Lo que queda de lo escrito ahora mismo, por el MISMO cálculo que se
     * guarda (`PreciosDesdeLosMinimos`): una forma cada una, con su lista y
     * lo que paga cada edad. O el porqué de que no se pueda calcular.
     *
     * Cada fila lo lee —sus dos columnas de edades y la nota del precio—,
     * así que se calcula una vez por petición para el mismo formulario
     * (`once()`, por el estado): son las mismas consultas de descuentos de
     * ley para todas.
     *
     * @param string $raiz «» desde la ficha, «../../» desde una fila
     */
    private static function calculo(Get $get, string $raiz): PreciosPorForma|string
    {
        $estado = [
            'tipo'            => $get($raiz.'tipo'),
            'dispensacion'    => $get($raiz.'unidad_dispensacion_id'),
            'filas'           => $get($raiz.self::CAMPO),
            'sueltaPrincipal' => $get($raiz.self::SUELTA_PRINCIPAL),
        ];

        return once(fn (): PreciosPorForma|string => self::calcular($estado));
    }

    /**
     * El producto todavía puede no existir: se arma en memoria, sin
     * guardar, con ids negativos para que la principal no se confunda con
     * los demás envases. Nada de esto toca la base salvo los descuentos de
     * ley.
     *
     * @param array{tipo: mixed, dispensacion: mixed, filas: mixed, sueltaPrincipal: mixed} $estado
     */
    private static function calcular(array $estado): PreciosPorForma|string
    {
        $tipo = $estado['tipo'] instanceof TipoItem
            ? $estado['tipo']
            : (is_string($estado['tipo']) ? TipoItem::tryFrom($estado['tipo']) : null);
        $suelta = self::unidad($estado['dispensacion']);

        if (! $tipo instanceof TipoItem || ! $suelta instanceof Unidad) {
            return 'Elegí el tipo y en qué se dispensa, escribí el precio de la principal y en la tabla aparece lo que paga cada edad.';
        }

        $filas = is_array($estado['filas']) ? $estado['filas'] : [];
        $principal = self::principalEfectiva($filas, $estado['sueltaPrincipal']);

        $presentaciones = [];
        $porEnvase = [];
        $falso = 0;

        foreach ($filas as $clave => $fila) {
            if (! is_array($fila) || self::esDeLaSuelta($clave, $fila)) {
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
            return app(PreciosDesdeLosMinimos::class)->calcular(
                $producto,
                collect($presentaciones),
                self::minimoDeLaSuelta($filas),
                $porEnvase,
                now(),
            );
        } catch (PrecioNoFijableException $e) {
            return $e->getMessage();
        }
    }

    /**
     * La forma calculada que corresponde a esta fila: la suelta por no
     * tener envase, cada envase por lo que es y lo que trae.
     */
    private static function formaDeLaFila(Get $get): ?PrecioDeForma
    {
        $calculo = self::calculo($get, '../../');

        if (! $calculo instanceof PreciosPorForma) {
            return null;
        }

        if (self::esLaSuelta($get)) {
            foreach ($calculo->formas as $forma) {
                if (! $forma->presentacion instanceof ItemPresentacion) {
                    return $forma;
                }
            }

            return null;
        }

        $unidad = self::entero($get('unidad_id'));
        $trae = NumeroDeFormulario::aDecimal($get('unidades_por_presentacion'));

        if ($unidad === null || ! $trae instanceof Decimal) {
            return null;
        }

        foreach ($calculo->formas as $forma) {
            if ($forma->presentacion instanceof ItemPresentacion
                && $forma->presentacion->unidad_id === $unidad
                && $forma->contenido->igualA($trae)) {
                return $forma;
            }
        }

        return null;
    }

    /**
     * Lo que paga la tercera (0) o la cuarta edad (1) por esta forma.
     */
    private static function loQuePaga(Get $get, Component $component, int $edad): HtmlString
    {
        $paga = self::formaDeLaFila($get)?->porEdad[$edad]['paga'] ?? null;

        return new HtmlString(
            '<div class="fv-texto fv-edad">'
            .($paga instanceof Monto ? e($paga->formateado()) : '<span class="fv-tenue">—</span>')
            .'</div>'
        );
    }

    /**
     * Debajo del precio: «Antes: L 8.00» si se cambió, y «Se cobra
     * L 13.50» si lo que paga cualquiera no es lo escrito (cuando el
     * precio cubre parte del descuento de ley), o lo que sale para un
     * envase más grande que la principal.
     */
    private static function notaDelPrecioDeLaFila(Get $get, Component $component): ?string
    {
        $notas = [];

        /*
         * Una forma más grande que la principal, vacía, sale de la
         * principal. Escribirle su precio la vuelve la principal (el
         * `afterStateUpdated` del precio) y las más chicas quedan con el
         * suyo.
         */
        if (self::esMasGrandeQueLaPrincipal($get, $component)) {
            $notas[] = 'Vacío sale de la principal; con su precio pasa a ser la principal';
        }

        $antes = self::antes($get('minimo'), $get('minimo_era'));

        if ($antes !== null) {
            $notas[] = $antes;
        }

        $forma = self::formaDeLaFila($get);
        $escrito = NumeroDeFormulario::aDecimal($get('minimo'));

        if ($forma instanceof PrecioDeForma && (! $escrito instanceof Decimal || ! $forma->lista->igualA(Monto::de($escrito->redondeado(2))))) {
            $notas[] = 'Se cobra '.$forma->lista->formateado();
        }

        return $notas === [] ? null : implode(' · ', $notas);
    }

    /**
     * La línea de abajo de la tabla: de dónde sale el precio, o qué falta
     * para poder calcularlo.
     */
    private static function notaDelPrecio(Get $get): HtmlString
    {
        $calculo = self::calculo($get, '');
        $desde = $get(self::RIGE_DESDE);

        $texto = $calculo instanceof PreciosPorForma
            ? LoQueCubreElPrecio::explicacion($calculo->cubre)
            : $calculo;

        return self::enGris(is_string($desde) && $desde !== ''
            ? "Estos precios rigen desde el {$desde}: hoy ya se cobró con los de antes. ".$texto
            : $texto);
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
            'es_suelta'                 => false,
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

        foreach (is_array($filas) ? $filas : [] as $clave => $fila) {
            if (! is_array($fila) || self::esDeLaSuelta($clave, $fila)) {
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
        $cual = static function (array $arguments, Get $get) use ($deLaSuelta): ?string {
            $item = $deLaSuelta ?? (is_string($arguments['item'] ?? null) ? $arguments['item'] : null);

            return $item !== null && self::filaDeLaSueltaEn($get(self::CAMPO), $item) ? self::LA_SUELTA : $item;
        };

        return Action::make($deLaSuelta === null ? 'hacer_principal' : 'suelta_principal')
            ->iconButton()
            ->icon(fn (array $arguments, Get $get): string => self::laPrincipalEs($get, $cual($arguments, $get))
                ? 'heroicon-s-star'
                : 'heroicon-o-star')
            ->color(fn (array $arguments, Get $get): string => self::laPrincipalEs($get, $cual($arguments, $get))
                ? 'warning'
                : 'gray')
            ->tooltip(fn (array $arguments, Get $get): string => self::globoDeLaEstrella($get, $cual($arguments, $get)))
            ->action(function (array $arguments, Get $get, Set $set) use ($cual): void {
                self::marcarLaPrincipal($get, $set, $cual($arguments, $get));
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

    private static function marcarLaPrincipal(Get $get, Set $set, ?string $cual, string $raiz = ''): void
    {
        if ($cual === null) {
            return;
        }

        $filas = $get($raiz.self::CAMPO);
        $marcadas = [];

        foreach (is_array($filas) ? $filas : [] as $clave => $fila) {
            $marcadas[$clave] = is_array($fila)
                ? [...$fila, 'principal' => (string) $clave === $cual]
                : $fila;
        }

        $set($raiz.self::CAMPO, $marcadas);
        $set($raiz.self::SUELTA_PRINCIPAL, $cual === self::LA_SUELTA);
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
                return self::esDeLaSuelta($clave, $fila) ? self::LA_SUELTA : (string) $clave;
            }
        }

        if (self::esSi($sueltaPrincipal)) {
            return self::LA_SUELTA;
        }

        $mayor = self::LA_SUELTA;
        $mayorContenido = null;

        foreach ($filas as $clave => $fila) {
            if (! is_array($fila) || self::esDeLaSuelta($clave, $fila)) {
                continue;
            }

            $contenido = NumeroDeFormulario::aDecimal($fila['unidades_por_presentacion'] ?? null);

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
        return '<span class="fv-chip fv-chip-principal">★ principal</span>';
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
     * ¿La fila de esta clave es la de la suelta? Del estado crudo, como
     * `filaUsada()`.
     */
    private static function filaDeLaSueltaEn(mixed $filas, mixed $clave): bool
    {
        if (! is_array($filas) || ! (is_string($clave) || is_int($clave)) || ! is_array($filas[$clave] ?? null)) {
            return false;
        }

        return self::esDeLaSuelta($clave, $filas[$clave]);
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
