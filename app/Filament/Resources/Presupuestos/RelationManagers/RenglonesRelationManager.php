<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\RelationManagers;

use App\Domain\Enums\EstadoPresupuesto;
use App\Domain\Enums\OrigenLineaPresupuesto;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\PresupuestoException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\ProyeccionDeLaCotizacion;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Presupuesto;
use App\Models\PresupuestoLinea;
use App\Services\AgregadorDePresupuestoALaCuenta;
use App\Services\ConsultorDeExistencias;
use App\Services\CotizadorDePresupuesto;
use App\Services\ProyectorDeLaCotizacion;
use App\Services\ResolutorDePrecio;
use App\Support\AlmacenesDelUsuario;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;
use Marcelorodrigo\FilamentBarcodeScannerField\Forms\Components\BarcodeInput;
use Throwable;

/**
 * Los renglones del presupuesto de ESTE paciente.
 *
 * ─────────────────────────────────────────────────────────────────────
 * ACÁ ES DONDE EL PRESUPUESTO SE VUELVE DE ESTE CASO
 * ─────────────────────────────────────────────────────────────────────
 *
 * La plantilla se copió UNA vez al crear. Estos renglones ya no le
 * pertenecen: se les cambia la cantidad, se borran los que no van, se
 * agregan los que aparecieron —la complicación que nadie esperaba, el
 * honorario que el cirujano acordó aparte—.
 *
 * ⚠️ Todo esto solo mientras el presupuesto está en BORRADOR. Después de
 * emitido lo rechaza un trigger de la base, y el camino es revisarlo.
 */
class RenglonesRelationManager extends RelationManager
{
    protected static string $relationship = 'detalle';

    protected static ?string $title = 'Renglones del presupuesto';

    protected static ?string $modelLabel = 'renglón';

    protected static ?string $pluralModelLabel = 'renglones';

    /** La forma «suelta» en «¿Cómo se cotiza?»: la unidad, sin envase. */
    private const string SUELTA = 'suelta';

    /**
     * Lo escrito en el buscador del modal cuando trajo varios resultados:
     * las tarjetas se arman con esto en cada pintada (3-dic-2026).
     */
    public ?string $busquedaEscrita = null;

    /**
     * Lo que el buscador tiene que decir debajo del campo: «no hay nada
     * con…». Debajo y no en una notificación, porque busca mientras se
     * escribe.
     */
    public ?string $avisoDelBuscador = null;

    /**
     * Memoria por pintada de lo que encontró cada búsqueda.
     *
     * @var array<string, array<int, string>>
     */
    private array $resultadosEnMemoria = [];

    /**
     * Lo que dice cada tarjeta debajo del nombre, por ítem.
     *
     * @var array<int, array{tipo: string, icono: string, detalle: string, falta: bool}>
     */
    private array $fichasDelBuscador = [];

    /**
     * Cuántos más encontró cada búsqueda además de los que se ven.
     *
     * @var array<string, int>
     */
    private array $restantesDelBuscador = [];

    /**
     * @var array{huella: string, proyeccion: ProyeccionDeLaCotizacion}|null
     */
    private ?array $proyeccionHecha = null;

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('orden')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('item:id,codigo,nombre,tipo,se_almacena'))
            /*
             * ─────────────────────────────────────────────────────────
             * EL RENGLÓN SE LEE COMO EN EL PAPEL (12-oct-2026)
             * ─────────────────────────────────────────────────────────
             *
             * Concepto grande y el código chico al lado; «opcional» y la
             * nota debajo del concepto, no en columnas sueltas que casi
             * siempre iban vacías. Los montos en lempiras como se
             * escriben acá —L 1,250.00—, no «1.250,00 HNL». Ajustar y
             * quitar, como íconos: dos palabras por renglón empujaban
             * la tabla hacia la derecha.
             *
             * Y sin barra de búsqueda, sin columnas ocultables y sin
             * páginas: un presupuesto son unas decenas de renglones y se
             * lee entero, de corrido, como el papel. El descuento de ley
             * solo aparece cuando hay alguno.
             *
             * Cantidad y precio se escriben en la tabla misma, sin abrir
             * nada (Mauricio, 12-oct-2026). Medicamentos y materiales
             * dejan cambiar la cantidad pero no el precio: van con el de
             * lista.
             */
            ->columns([
                TextColumn::make('item.codigo')
                    ->label('Código')
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->placeholder('—')
                    ->grow(false),

                TextColumn::make('texto')
                    ->label('Concepto')
                    ->weight('medium')
                    ->wrap()
                    ->description(fn (PresupuestoLinea $record): ?string => $this->debajoDelConcepto($record)),

                TextColumn::make('origen')
                    ->label('Precio')
                    ->badge()
                    ->formatStateUsing(fn (OrigenLineaPresupuesto $state): string => $state->etiqueta())
                    ->color(fn (OrigenLineaPresupuesto $state): string => $state->color())
                    ->grow(false),

                $this->cantidadEnLaTabla(),

                TextColumn::make('cantidad_leida')
                    ->label('Cant.')
                    ->alignEnd()
                    ->grow(false)
                    ->visible(fn (): bool => ! $this->esBorrador())
                    ->state(fn (PresupuestoLinea $record): string => self::cantidadLegible($record->cantidad)),

                $this->precioEnLaTabla(),

                TextColumn::make('precio_leido')
                    ->label('P. unit.')
                    ->alignEnd()
                    ->grow(false)
                    ->visible(fn (): bool => ! $this->esBorrador())
                    ->state(fn (PresupuestoLinea $record): string => self::lempiras($record->precio_unitario)),

                /*
                 * Lo de las cotizaciones de antes, que traían la ley
                 * restada adentro del renglón. Las de ahora cotizan en
                 * bruto y la ley va en la columna de al lado.
                 */
                TextColumn::make('descuento')
                    ->label('Desc.')
                    ->alignEnd()
                    ->grow(false)
                    ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))
                    ->placeholder('—')
                    ->visible(fn (): bool => Decimal::de($this->presupuesto()->total_descuento)->mayorQue('0')),

                /*
                 * ─────────────────────────────────────────────────────
                 * LA LEY DE CADA RENGLÓN (Mauricio, 21-dic-2026)
                 * ─────────────────────────────────────────────────────
                 *
                 * Con la tercera o cuarta edad, lo que el Art. 30 le
                 * rebaja a cada renglón con su porcentaje: el laboratorio
                 * al 30 %, el material al 25 %. Es lo que dice el papel y
                 * lo que va a cobrar la cuenta.
                 */
                TextColumn::make('ley_del_renglon')
                    ->label('Desc. ley')
                    ->alignEnd()
                    ->grow(false)
                    ->color('primary')
                    ->state(fn (PresupuestoLinea $record): ?string => $this->leyDelRenglon($record, 'monto'))
                    ->description(fn (PresupuestoLinea $record): ?string => $this->leyDelRenglon($record, 'fraccion'))
                    ->placeholder('—')
                    ->visible(fn (): bool => $this->proyeccion()->llevaDescuentoDeLey()),

                TextColumn::make('total')
                    ->label('Importe')
                    ->alignEnd()
                    ->grow(false)
                    ->weight('bold')
                    ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))
                    ->summarize(Sum::make()
                        ->label('Total')
                        ->formatStateUsing(fn (mixed $state): string => self::lempiras($state))),
            ])
            ->headerActions([
                $this->agregarDelCatalogo(),
                $this->agregarAMano(),
                $this->agregarHolgura(),
            ])
            ->striped()
            ->paginated(false)
            ->recordActions([
                $this->cambiarNombre(),
                $this->quitar(),
            ])
            ->emptyStateHeading('Sin renglones')
            ->emptyStateDescription('Agregá lo que lleva este caso. Si elegiste una plantilla al crear el presupuesto, deberían estar acá.');
    }

    // ── Acciones ──────────────────────────────────────────────────────

    /**
     * ─────────────────────────────────────────────────────────────────
     * AGREGAR COMO EN LA CUENTA (Mauricio, 3-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * «Mejora para agregar que sea más rápido y eficiente, así como el
     * agregar a cuenta». Antes eran tres campos —el escaneo, un selector
     * con su propia búsqueda y la presentación en un desplegable— y un
     * botón aparte para seguir agregando.
     *
     * Ahora es el buscador de la cuenta:
     *
     *   · UN campo. La pistola escribe un código y elige; una persona
     *     escribe dos letras y los resultados aparecen debajo, en las
     *     mismas tarjetas de la cuenta —el dibujo y el color del tipo, el
     *     código, en qué se cobra, cuánto hay—. Con un solo resultado se
     *     elige solo: «hemogr» + Enter agrega el hemograma.
     *   · La forma —suelta o el envase— solo se pregunta si hay más de
     *     una, y al lado de la cantidad se lee cuánto suma.
     *   · «Agregar» asienta el renglón y deja el campo listo para el
     *     siguiente; «Listo» cierra. Un presupuesto son diez, veinte
     *     renglones.
     *
     * El aspecto de las tarjetas vive en `estilos-buscador-de-la-cuenta`,
     * cargado también en esta página (`AdminPanelProvider`).
     */
    private function agregarDelCatalogo(): Action
    {
        return Action::make('agregar_del_catalogo')
            ->label('Agregar del catálogo')
            ->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => $this->esBorrador())
            ->modalHeading('Agregar a la cotización')
            ->modalDescription(fn (): string => 'Cada renglón entra con el precio de '.$this->presupuesto()->convenio->nombre.'.')
            ->modalWidth(Width::FourExtraLarge)
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Agregar')
            ->modalSubmitAction(fn (Action $action): Action => $action->icon(Heroicon::OutlinedPlus))
            /*
             * «Listo» y no «Cancelar»: cada renglón se asienta al apretar
             * Agregar, así que cerrar no deshace nada (igual que en la
             * cuenta).
             */
            ->modalCancelActionLabel('Listo')
            ->closeModalByClickingAway(false)
            ->mountUsing(function (Schema $schema): void {
                $this->limpiarElBuscador();
                $schema->fill();
            })
            ->schema([
                Placeholder::make('lo_que_va')
                    ->hiddenLabel()
                    ->content(fn (): HtmlString => $this->loQueVa()),

                /*
                 * ⚠️ Con pausa de 400 ms: busca cuando se deja de teclear,
                 * no en cada letra (§13.2). Y viaja con los datos: si el
                 * Enter de la pistola llega antes de que el ítem quede
                 * elegido, `itemDelEscaneo()` lo resuelve igual.
                 */
                BarcodeInput::make('escaneo')
                    ->label('Escaneá el código o escribí el nombre')
                    ->live(debounce: 400)
                    ->autofocus()
                    ->placeholder('Pistola, cámara, o escribí dos letras del nombre')
                    /*
                     * En MAYÚSCULAS mientras se escribe, como en la
                     * cuenta (6-dic-2026). Solo se ve: viaja lo tecleado.
                     */
                    ->extraInputAttributes(['data-buscador-del-renglon' => 'si', 'class' => 'sihla-mayusculas'])
                    ->afterStateUpdated(fn (mixed $state, Set $set) => $this->resolverLoEscrito($state, $set)),

                Placeholder::make('aviso_del_buscador')
                    ->hiddenLabel()
                    ->visible(fn (): bool => $this->avisoDelBuscador !== null)
                    ->content(fn (): HtmlString => new HtmlString(
                        '<span style="font-size:.8125rem;color:rgb(248 113 113)">'
                        .e((string) $this->avisoDelBuscador).'</span>'
                    )),

                Actions::make($this->tarjetasDelBuscador())
                    ->key('resultados_del_renglon')
                    ->extraAttributes(['class' => 'sihla-resultados']),

                Hidden::make('item_id'),

                /*
                 * Lo elegido en una línea, solo cuando no hay tarjetas a
                 * la vista —se escaneó, o la búsqueda dio uno—: con la
                 * lista, la tarjeta marcada ya lo dice.
                 */
                Placeholder::make('lo_elegido')
                    ->hiddenLabel()
                    ->visible(fn (Get $get): bool => $this->itemDe($get('item_id')) instanceof Item
                        && $this->resultadosDelBuscador() === [])
                    ->content(fn (Get $get): HtmlString => $this->loElegido($get)),

                Grid::make(['default' => 1, 'sm' => 12])
                    ->visible(fn (Get $get): bool => $this->itemDe($get('item_id')) instanceof Item)
                    ->schema([
                        /*
                         * 🔴 EN UN MEDICAMENTO, EL ENVASE ES EL PRECIO: el
                         * frasco de 60 ML y el de 120 ML costaron distinto
                         * el mililitro. Sin nada marcado, igual que en la
                         * cuenta: el envase o la unidad lo dice la persona.
                         */
                        ToggleButtons::make('forma')
                            ->label('¿Cómo se cotiza?')
                            ->grouped()
                            ->live()
                            ->columnSpanFull()
                            ->options(fn (Get $get): array => $this->formasDe($this->itemDe($get('item_id'))))
                            ->visible(fn (Get $get): bool => count($this->formasDe($this->itemDe($get('item_id')))) > 1)
                            ->required(fn (Get $get): bool => count($this->formasDe($this->itemDe($get('item_id')))) > 1)
                            ->validationMessages([
                                'required' => 'Elegí cómo se cotiza: suelto o el envase.',
                            ]),

                        TextInput::make('cantidad')
                            ->label('Cantidad')
                            ->columnSpan(['default' => 1, 'sm' => 3])
                            ->numeric()
                            ->minValue(0.0001)
                            ->default(1)
                            ->required()
                            ->live(debounce: 400)
                            /*
                             * 🔴 TOPADO EN LA EXISTENCIA (decisión de
                             * Mauricio, 26-ago-2026): no se presupuesta
                             * más de lo que hay en el estante. Salvo con
                             * stock infinito, que no lleva existencia
                             * (13-oct-2026): ahí no hay tope.
                             */
                            ->maxValue(function (Get $get): float|int {
                                $item = $this->itemDe($get('item_id'));

                                if (! $item instanceof Item || ! self::seTopaEnLaExistencia($item)) {
                                    return PHP_INT_MAX;
                                }

                                return (float) $this->cuantoHayDe($item)->redondeado(4);
                            }),

                        Placeholder::make('cuanto_suma')
                            ->label('Se cotiza')
                            ->columnSpan(['default' => 1, 'sm' => 9])
                            ->content(fn (Get $get): HtmlString => $this->resumenDelRenglon($get)),

                        Toggle::make('opcional')
                            ->label('Es opcional')
                            ->columnSpanFull()
                            ->helperText('Igual suma al total: el presupuesto dice el techo, no el piso.'),
                    ]),
            ])
            ->action(function (array $data, Schema $schema, Action $action): void {
                $presupuesto = $this->presupuesto();

                abort_unless(Gate::allows('update', $presupuesto), 403);

                if (! $this->esBorrador()) {
                    $this->avisarQueYaNoEsBorrador();

                    return;
                }

                $item = $this->itemDe($data['item_id'] ?? null) ?? $this->itemDelEscaneo($data['escaneo'] ?? null);

                if (! $item instanceof Item) {
                    Notification::make()
                        ->warning()
                        ->title('Elegí qué se agrega')
                        ->body('Escaneá el código, o escribí dos letras del nombre y tocá el resultado.')
                        ->send();

                    $action->halt();

                    return;
                }

                $formas = $this->formasDe($item);

                if (count($formas) > 1 && ! array_key_exists((string) ($data['forma'] ?? ''), $formas)) {
                    Notification::make()
                        ->warning()
                        ->title('Elegí cómo se cotiza')
                        ->body('Suelto o el envase: de eso depende el precio.')
                        ->send();

                    $action->halt();

                    return;
                }

                $cantidad = $this->comoCantidad($data['cantidad'] ?? null);

                /*
                 * El `maxValue` ya lo frena en el formulario, pero la
                 * acción es invocable desde el cliente: lo que protege es
                 * esta verificación, no el campo.
                 */
                if (! $this->hayParaCotizar($item, $cantidad)) {
                    $action->halt();

                    return;
                }

                $cotizador = app(CotizadorDePresupuesto::class);

                $cotizador->agregarDelCatalogo(
                    presupuesto: $presupuesto,
                    item: $item,
                    cantidad: $cantidad,
                    fecha: now(),
                    orden: $this->siguienteOrden(),
                    opcional: (bool) ($data['opcional'] ?? false),
                    presentacion: $this->presentacionDeLaForma($item, $data['forma'] ?? null),
                );

                $cotizador->recalcular($presupuesto);
                $this->sincronizarConLaCuenta();

                Notification::make()
                    ->success()
                    ->title('Agregado: '.$item->nombre)
                    ->send();

                /*
                 * El modal se queda abierto, vacío y con el cursor en el
                 * buscador: el siguiente renglón se escanea o se escribe
                 * sin tocar el mouse.
                 */
                $this->limpiarElBuscador();
                $schema->fill();
                $schema->dispatchClientSideStateReset();
                $this->js("setTimeout(() => document.querySelector('[data-buscador-del-renglon]')?.focus(), 60)");
                $action->halt();
            });
    }

    // ── El buscador del modal ─────────────────────────────────────────

    /**
     * Las mismas tarjetas a la vista que en la cuenta.
     */
    private static function tarjetasALaVista(): int
    {
        return max(1, (int) config('sihla.facturacion.resultados_de_busqueda', 12));
    }

    private function limpiarElBuscador(): void
    {
        $this->busquedaEscrita = null;
        $this->avisoDelBuscador = null;
        $this->resultadosEnMemoria = [];
        $this->fichasDelBuscador = [];
        $this->restantesDelBuscador = [];
    }

    /**
     * Lo escrito en el campo: un código elige, un nombre busca.
     *
     *   · Un código de envase o del producto → lo elige, con el envase
     *     leído ya marcado.
     *   · Tres letras o más → busca. Un resultado se elige solo; varios
     *     aparecen en tarjetas; ninguno se dice debajo del campo.
     *
     * ⚠️ Corre en cada pausa del teclado: no manda notificaciones.
     */
    private function resolverLoEscrito(mixed $escrito, Set $set): void
    {
        $this->busquedaEscrita = null;
        $this->avisoDelBuscador = null;

        $texto = is_string($escrito) ? trim($escrito) : '';

        if ($texto === '') {
            $this->soltarLoElegido($set);

            return;
        }

        $presentacion = $this->presentacionPorCodigo($texto);

        if ($presentacion instanceof ItemPresentacion) {
            $this->elegir($presentacion->item_id, $set, $presentacion->id);

            return;
        }

        $porCodigo = $this->itemPorCodigo($texto);

        if ($porCodigo instanceof Item) {
            $this->elegir($porCodigo->id, $set);

            return;
        }

        $this->soltarLoElegido($set);

        if (! Item::alcanzaParaBuscar($texto)) {
            return;
        }

        $encontrados = $this->buscarEnElCatalogo($texto);

        if ($encontrados === []) {
            $this->avisoDelBuscador = 'No hay nada con «'.$texto.'», ni como código ni como nombre.';

            return;
        }

        if (count($encontrados) === 1) {
            $this->elegir((int) array_key_first($encontrados), $set);

            return;
        }

        $this->busquedaEscrita = $texto;
    }

    /**
     * Deja el producto elegido con cantidad 1. Si se escaneó un envase,
     * queda marcado como la forma: es lo que se tiene en la mano.
     */
    private function elegir(int $id, Set $set, ?int $presentacionId = null): void
    {
        $set('item_id', $id);
        $set('cantidad', 1);
        $set('forma', $presentacionId);
    }

    private function soltarLoElegido(Set $set): void
    {
        $set('item_id', null);
        $set('forma', null);
    }

    /**
     * Respaldo del Enter: lo escrito todavía no eligió nada —la pausa del
     * teclado no había corrido— pero es un código, o una búsqueda que da
     * un solo resultado.
     */
    private function itemDelEscaneo(mixed $escrito): ?Item
    {
        $texto = is_string($escrito) ? trim($escrito) : '';

        if ($texto === '') {
            return null;
        }

        $porCodigo = $this->itemPorCodigo($texto);

        if ($porCodigo instanceof Item) {
            return $porCodigo;
        }

        if (! Item::alcanzaParaBuscar($texto)) {
            return null;
        }

        $encontrados = $this->buscarEnElCatalogo($texto);

        return count($encontrados) === 1 ? $this->itemDe(array_key_first($encontrados)) : null;
    }

    /**
     * Lo vigente que se puede cotizar, por nombre o código, en orden
     * natural —«1, 3, 10» y no «1, 10, 3»—. Sin el gasto del servicio
     * (el tanque, los kits) y sin paquetes.
     *
     * @return array<int, string>
     */
    private function buscarEnElCatalogo(string $texto): array
    {
        $clave = mb_strtolower($texto);

        if (array_key_exists($clave, $this->resultadosEnMemoria)) {
            return $this->resultadosEnMemoria[$clave];
        }

        $items = Item::buscar(
            $texto,
            limite: self::tarjetasALaVista(),
            soloVigentes: true,
            soloLoQueSeCobra: true,
            sinPaquetes: true,
        );

        $this->restantesDelBuscador[$clave] = $items->count() < self::tarjetasALaVista()
            ? 0
            : max(0, Item::contarBusqueda($texto, soloVigentes: true, soloLoQueSeCobra: true, sinPaquetes: true)
                - $items->count());

        $items->loadMissing('unidadDispensacion');

        $encontrados = [];

        foreach ($items as $item) {
            $encontrados[(int) $item->id] = $item->nombre;
            $this->fichasDelBuscador[(int) $item->id] = $this->fichaDe($item);
        }

        uasort($encontrados, strnatcasecmp(...));

        return $this->resultadosEnMemoria[$clave] = $encontrados;
    }

    /**
     * @return array<int, string>
     */
    private function resultadosDelBuscador(): array
    {
        return $this->busquedaEscrita === null ? [] : $this->buscarEnElCatalogo($this->busquedaEscrita);
    }

    /**
     * El renglón chico de la tarjeta: «LAB-025 · por unidad», «MED-101 ·
     * por tableta · stock infinito», con lo que no alcanza en rojo.
     *
     * @return array{tipo: string, icono: string, detalle: string, falta: bool}
     */
    private function fichaDe(Item $item): array
    {
        $partes = [];
        $falta = false;

        if ($item->codigo !== '') {
            $partes[] = e($item->codigo);
        }

        if ($item->unidad_dispensacion_id !== null) {
            $partes[] = 'por '.e(mb_strtolower($item->unidadDispensacion->nombre));
        }

        if ($item->tieneStockInfinito()) {
            $partes[] = 'stock infinito';
        } elseif ($item->mueveInventario()) {
            $hay = $this->cuantoHayDe($item);

            if ($hay->mayorQue('0')) {
                $partes[] = 'hay '.e(self::cantidadLegible($hay->redondeado(4)));
            } else {
                $falta = true;
                $partes[] = '<span class="sihla-resultado-falta">sin existencia</span>';
            }
        }

        return [
            'tipo'    => $item->tipo->value,
            'icono'   => $item->tipo->icono(),
            'detalle' => implode(' · ', $partes),
            'falta'   => $falta,
        ];
    }

    /**
     * Una tarjeta por resultado, en casilleros FIJOS (§9.M7): Filament
     * guarda los hijos de un componente durante la petición, y una lista
     * armada con lo escrito se pintaba con la búsqueda de la tecla
     * anterior. Lo que cambia —el rótulo, si se ve, si es la elegida— se
     * pregunta al pintar.
     *
     * @return list<Action>
     */
    private function tarjetasDelBuscador(): array
    {
        $tarjetas = [];

        for ($casillero = 0; $casillero < self::tarjetasALaVista(); $casillero++) {
            $tarjetas[] = Action::make('elegir_renglon_'.$casillero)
                ->label(fn (): HtmlString => $this->tarjetaDelCasillero($casillero))
                ->visible(fn (): bool => $this->resultadoEn($casillero) !== null)
                ->size(Size::Small)
                ->color('gray')
                ->extraAttributes(fn (Get $get): array => [
                    'class'        => 'sihla-resultado',
                    'data-tipo'    => $this->fichaDelCasillero($casillero)['tipo'] ?? 'otro',
                    'data-falta'   => ($this->fichaDelCasillero($casillero)['falta'] ?? false) ? 'si' : 'no',
                    'data-elegido' => $this->esElElegido($casillero, $get) ? 'si' : 'no',
                ])
                ->action(function (Set $set) use ($casillero): void {
                    $resultado = $this->resultadoEn($casillero);

                    if ($resultado !== null) {
                        $this->elegir($resultado['id'], $set);
                    }
                });
        }

        $tarjetas[] = Action::make('renglones_de_mas')
            ->label(fn (): HtmlString => self::tarjeta(
                icono: 'heroicon-o-magnifying-glass',
                nombre: 'Y '.$this->cuantosMasHay().' más',
                detalle: 'Escribí más letras para verlos',
            ))
            ->visible(fn (): bool => $this->cuantosMasHay() > 0)
            ->size(Size::Small)
            ->color('gray')
            ->disabled()
            ->extraAttributes(['class' => 'sihla-resultado sihla-resultado-mas']);

        return $tarjetas;
    }

    /**
     * @return array{id: int, nombre: string}|null
     */
    private function resultadoEn(int $casillero): ?array
    {
        $resultados = $this->resultadosDelBuscador();
        $id = array_keys($resultados)[$casillero] ?? null;

        return $id === null ? null : ['id' => $id, 'nombre' => $resultados[$id]];
    }

    /**
     * @return array{tipo: string, icono: string, detalle: string, falta: bool}|null
     */
    private function fichaDelCasillero(int $casillero): ?array
    {
        $resultado = $this->resultadoEn($casillero);

        return $resultado === null ? null : ($this->fichasDelBuscador[$resultado['id']] ?? null);
    }

    private function tarjetaDelCasillero(int $casillero): HtmlString
    {
        $resultado = $this->resultadoEn($casillero);

        if ($resultado === null) {
            return new HtmlString('');
        }

        $ficha = $this->fichaDelCasillero($casillero);

        return self::tarjeta(
            icono: $ficha['icono'] ?? TipoItem::Otro->icono(),
            nombre: $resultado['nombre'],
            detalle: $ficha['detalle'] ?? '',
        );
    }

    private function esElElegido(int $casillero, Get $get): bool
    {
        $resultado = $this->resultadoEn($casillero);
        $elegido = $get('item_id');

        return $resultado !== null && is_numeric($elegido) && $resultado['id'] === (int) $elegido;
    }

    private function cuantosMasHay(): int
    {
        if ($this->busquedaEscrita === null) {
            return 0;
        }

        $this->buscarEnElCatalogo($this->busquedaEscrita);

        return $this->restantesDelBuscador[mb_strtolower($this->busquedaEscrita)] ?? 0;
    }

    /**
     * Lo de adentro de una tarjeta: el dibujo, el nombre, el renglón chico
     * y la marca de elegida (la muestra el CSS). `$detalle` llega ya
     * escapado; el nombre se escapa acá.
     */
    private static function tarjeta(string $icono, string $nombre, string $detalle): HtmlString
    {
        return new HtmlString(
            '<span class="sihla-resultado-icono">'.svg($icono, 'sihla-resultado-svg')->toHtml().'</span>'
            .'<span class="sihla-resultado-texto">'
            .'<span class="sihla-resultado-nombre">'.e($nombre).'</span>'
            .($detalle !== '' ? '<span class="sihla-resultado-detalle">'.$detalle.'</span>' : '')
            .'</span>'
            .'<span class="sihla-resultado-marca">'.svg('heroicon-s-check-circle', 'sihla-resultado-svg')->toHtml().'</span>'
        );
    }

    /**
     * Cómo se puede cotizar el producto: suelto, en su unidad, y cada
     * envase cargado en la ficha. Con una sola forma no hay pregunta.
     *
     * ⚠️ Las claves de los envases son su id: PHP las guarda como
     * enteros aunque se escriban como texto.
     *
     * @return array<int|string, string>
     */
    private function formasDe(?Item $item): array
    {
        if (! $item instanceof Item) {
            return [];
        }

        $envases = ItemPresentacion::query()
            ->where('item_id', $item->id)
            ->orderByDesc('es_predeterminada')
            ->orderBy('nombre')
            ->pluck('nombre', 'id')
            ->all();

        if ($envases === []) {
            return [];
        }

        $formas = [
            self::SUELTA => $item->unidad_dispensacion_id === null ? 'UNIDAD' : $item->unidadDispensacion->nombre,
        ];

        foreach ($envases as $id => $nombre) {
            $formas[(string) $id] = (string) $nombre;
        }

        return $formas;
    }

    /**
     * El envase elegido, o nulo para la unidad suelta. Solo un envase de
     * ESTE producto: el valor llega del cliente.
     */
    private function presentacionDeLaForma(Item $item, mixed $forma): ?ItemPresentacion
    {
        if (! is_numeric($forma)) {
            return null;
        }

        $presentacion = ItemPresentacion::query()
            ->where('item_id', $item->id)
            ->find((int) $forma);

        return $presentacion instanceof ItemPresentacion ? $presentacion : null;
    }

    /**
     * Arriba del buscador: cuántos renglones van y cuánto suman, para no
     * tener que cerrar el modal a mirar la tabla.
     */
    private function loQueVa(): HtmlString
    {
        $presupuesto = $this->presupuesto();

        $texto = $presupuesto->lineas === 0
            ? 'Todavía no tiene renglones.'
            : 'Van <strong>'.$presupuesto->lineas.'</strong> '.($presupuesto->lineas === 1 ? 'renglón' : 'renglones')
                .' · <strong>'.e(self::lempiras($presupuesto->total)).'</strong>';

        return new HtmlString('<span style="font-size:.8125rem;opacity:.75">'.$texto.'</span>');
    }

    /**
     * Lo elegido cuando no hay tarjetas: «LAB-025 · GLUCOSA».
     */
    private function loElegido(Get $get): HtmlString
    {
        $item = $this->itemDe($get('item_id'));

        if (! $item instanceof Item) {
            return new HtmlString('');
        }

        return new HtmlString(
            '<div style="display:flex;align-items:center;gap:.5rem;font-size:.9rem">'
            .'<span style="font-family:ui-monospace,monospace;font-size:.78rem;opacity:.6">'.e($item->codigo).'</span>'
            .'<strong>'.e($item->nombre).'</strong>'
            .'<span style="font-size:.78rem;opacity:.6">'.e($item->tipo->etiquetaCorta()).'</span>'
            .'</div>'
        );
    }

    /**
     * ¿Se topa en la existencia? Solo lo que sale del estante con
     * existencia de verdad: con stock infinito no hay existencia que
     * contar (13-oct-2026), y topar ahí no dejaba cotizar ningún
     * medicamento.
     */
    private static function seTopaEnLaExistencia(Item $item): bool
    {
        return $item->mueveInventario() && ! $item->tieneStockInfinito();
    }

    /**
     * Cuánto suma lo que se va a agregar, antes de agregarlo: el precio
     * del pagador por la forma elegida, por la cantidad.
     *
     * ⚠️ Estilos en línea: el CSS del panel viene precompilado (§9.A7).
     */
    private function resumenDelRenglon(Get $get): HtmlString
    {
        $item = $this->itemDe($get('item_id'));

        if (! $item instanceof Item) {
            return new HtmlString('');
        }

        $presupuesto = $this->presupuesto();
        $presentacion = $this->presentacionDeLaForma($item, $get('forma'));
        $cantidad = Decimal::de($this->comoCantidad($get('cantidad')));
        $precios = app(ResolutorDePrecio::class);
        $partes = [];

        if (count($this->formasDe($item)) > 1 && ! array_key_exists((string) $get('forma'), $this->formasDe($item))) {
            $partes[] = '<span style="opacity:.7">Elegí cómo se cotiza para ver el precio</span>';
        } elseif ($precios->hayPrecio($item, $presupuesto->convenio, now(), $presupuesto->sede, $presentacion)) {
            $unitario = $precios->para($item, $presupuesto->convenio, now(), $presupuesto->sede, $presentacion)
                ->precio
                ->cantidad();

            $partes[] = e(self::lempiras($unitario->redondeado(2))).' × '.e(self::cantidadLegible($cantidad->redondeado(4)))
                .' = <strong>'.e(self::lempiras($unitario->por($cantidad)->redondeado(2))).'</strong>';
        } else {
            $partes[] = '<span style="color:#d97706">Sin precio para '.e($presupuesto->convenio->nombre)
                .': entra en L 0.00 y hay que ponérselo en la tabla.</span>';
        }

        if (self::seTopaEnLaExistencia($item)) {
            $hay = $this->cuantoHayDe($item);

            $partes[] = $hay->esCero()
                ? '<span style="color:#dc2626">Sin existencia: no se puede presupuestar hasta que farmacia lo tenga</span>'
                : 'Hay <strong>'.e(self::cantidadLegible($hay->redondeado(4))).'</strong>';
        }

        return new HtmlString(
            '<div style="display:flex;flex-wrap:wrap;align-items:center;gap:.35rem 1.1rem;min-height:2.5rem;padding:.55rem .85rem;'
            .'border-radius:.6rem;font-size:.875rem;background:rgb(127 127 127 / .08)">'
            .implode('<span style="opacity:.3">|</span>', $partes)
            .'</div>'
        );
    }

    private function agregarAMano(): Action
    {
        return Action::make('agregar_a_mano')
            ->label('A mano')
            ->icon(Heroicon::OutlinedPencil)
            ->color('gray')
            ->tooltip('Lo que no tiene precio de tarifario')
            ->visible(fn (): bool => $this->esBorrador())
            ->modalDescription(
                'Para lo que no tiene precio de tarifario: el honorario que el cirujano acordó, algo que no está en el catálogo.'
            )
            ->schema([
                CampoMayusculas::make('texto')
                    ->label('Concepto')
                    ->required()
                    ->maxLength(200)
                    ->helperText('Como va a salir impreso: HONORARIOS CIRUJANO DR. X.'),

                TextInput::make('precio_unitario')
                    ->label('Precio')
                    ->numeric()
                    ->minValue(0)
                    ->required()
                    ->prefix('L'),

                TextInput::make('cantidad')
                    ->label('Cantidad')
                    ->numeric()
                    ->minValue(0.0001)
                    ->default(1)
                    ->required(),
            ])
            ->action(function (array $data): void {
                $presupuesto = $this->presupuesto();

                abort_unless(Gate::allows('update', $presupuesto), 403);

                if (! $this->esBorrador()) {
                    $this->avisarQueYaNoEsBorrador();

                    return;
                }

                $cotizador = app(CotizadorDePresupuesto::class);

                $cotizador->agregarLineaManual(
                    presupuesto: $presupuesto,
                    texto: is_string($data['texto'] ?? null) ? $data['texto'] : 'CONCEPTO',
                    cantidad: $this->comoCantidad($data['cantidad'] ?? null),
                    precioUnitario: $this->comoCantidad($data['precio_unitario'] ?? null, '0.0000'),
                    orden: $this->siguienteOrden(),
                );

                $cotizador->recalcular($presupuesto);
                $this->sincronizarConLaCuenta();
            });
    }

    private function agregarHolgura(): Action
    {
        return Action::make('agregar_holgura')
            ->label('Holgura')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('gray')
            ->tooltip('El colchón, como renglón visible')
            ->visible(fn (): bool => $this->esBorrador())
            ->modalHeading('Agregar holgura')
            ->modalDescription(
                'El colchón, como renglón visible y con el nombre que se le explique a la familia. Repartirlo dentro de los precios dejaría un papel donde cada renglón miente un poco.'
            )
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Agregar')
            ->schema([
                Grid::make(['default' => 1, 'sm' => 3])->schema([
                    CampoMayusculas::make('texto')
                        ->label('Nombre')
                        ->default(CotizadorDePresupuesto::HOLGURA_POR_DEFECTO)
                        ->required()
                        ->minLength(2)
                        ->maxLength(200)
                        ->columnSpan(['default' => 1, 'sm' => 2])
                        ->helperText('Como sale en el papel: IMPREVISTOS, MARGEN POR COMPLICACIONES.'),

                    TextInput::make('monto')
                        ->label('Monto')
                        ->numeric()
                        ->minValue(0.01)
                        ->required()
                        ->prefix('L'),
                ]),
            ])
            ->action(function (array $data): void {
                $presupuesto = $this->presupuesto();

                abort_unless(Gate::allows('update', $presupuesto), 403);

                if (! $this->esBorrador()) {
                    $this->avisarQueYaNoEsBorrador();

                    return;
                }

                $cotizador = app(CotizadorDePresupuesto::class);

                $cotizador->agregarHolgura(
                    presupuesto: $presupuesto,
                    monto: $this->comoCantidad($data['monto'] ?? null, '0.00'),
                    orden: $this->siguienteOrden() + 1000,
                    texto: is_string($data['texto'] ?? null) ? $data['texto'] : null,
                );

                $cotizador->recalcular($presupuesto);
                $this->sincronizarConLaCuenta();
            });
    }

    /**
     * La cantidad, escrita en la tabla misma.
     *
     * 🔴 En lo que sale del estante, topada en la existencia: la misma
     * regla que al agregar del catálogo (decisión de Mauricio,
     * 26-ago-2026). Si no alcanza, la casilla se pone en rojo y dice
     * cuánto hay; no se guarda.
     *
     * La holgura no tiene cantidad que cambiar: es un monto, va una vez.
     */
    private function cantidadEnLaTabla(): TextInputColumn
    {
        return TextInputColumn::make('cantidad')
            ->label('Cant.')
            ->visible(fn (): bool => $this->esBorrador())
            ->state(fn (PresupuestoLinea $record): string => self::cantidadLegible($record->cantidad))
            ->inputMode('decimal')
            ->width('6.5rem')
            ->extraInputAttributes(['style' => 'text-align: right'])
            ->disabled(fn (PresupuestoLinea $record): bool => $record->origen === OrigenLineaPresupuesto::Holgura)
            ->tooltip(fn (PresupuestoLinea $record): ?string => $record->origen === OrigenLineaPresupuesto::Holgura
                ? 'La holgura es un monto: va una vez'
                : null)
            ->rules(fn (PresupuestoLinea $record): array => [
                'required',
                'numeric',
                'gt:0',
                $this->alcanzaLaExistencia($record),
            ])
            ->validationAttribute('cantidad')
            ->updateStateUsing(function (PresupuestoLinea $record, mixed $state): mixed {
                $this->ajustarDesdeLaTabla($record, cantidad: $this->comoCantidad($state));

                return $state;
            });
    }

    /**
     * El precio, escrito en la tabla misma.
     *
     * 🔴 Medicamentos y materiales NO: van con el precio de lista
     * (`PresupuestoLinea::precioEsDeLista()`). Tampoco la holgura que
     * completa el monto acordado, que se calcula sola. Las dos casillas
     * quedan apagadas y dicen por qué al pasar el mouse — y el cotizador
     * lo rechaza igual si alguien llama a la acción por fuera.
     *
     * Pisar el precio de un renglón del tarifario lo deja como «precio
     * acordado a mano»: el reporte de presupuestado contra real deja de
     * culpar a la cotización por una diferencia que puso una persona.
     */
    private function precioEnLaTabla(): TextInputColumn
    {
        return TextInputColumn::make('precio_unitario')
            ->label('P. unit.')
            ->visible(fn (): bool => $this->esBorrador())
            ->state(fn (PresupuestoLinea $record): string => Decimal::de($record->precio_unitario)->redondeado(2))
            ->prefix('L')
            ->inputMode('decimal')
            ->width('9.5rem')
            ->extraInputAttributes(['style' => 'text-align: right'])
            ->disabled(fn (PresupuestoLinea $record): bool => $record->precioEsDeLista() || $record->completa_el_monto)
            ->tooltip(fn (PresupuestoLinea $record): ?string => match (true) {
                $record->precioEsDeLista() => 'Medicamento o material: va con el precio de lista',
                $record->completa_el_monto => 'Se calcula sola para llegar a lo que se le cobra',
                default                    => null,
            })
            ->rules(['required', 'numeric', 'gte:0'])
            ->validationAttribute('precio')
            ->updateStateUsing(function (PresupuestoLinea $record, mixed $state): mixed {
                $this->ajustarDesdeLaTabla($record, precio: $this->comoCantidad($state, '0.0000'));

                return $state;
            });
    }

    /**
     * El nombre, solo en lo que escribió una persona: la holgura —también
     * la que puso la plantilla y la que completa el monto— y lo agregado
     * a mano. Un renglón del catálogo dice lo que dice su ítem.
     */
    private function cambiarNombre(): Action
    {
        return Action::make('cambiar_nombre')
            ->label('Cambiar nombre')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->iconButton()
            ->tooltip('Cambiar el nombre con que sale en el papel')
            ->visible(fn (PresupuestoLinea $record): bool => $this->esBorrador() && $record->seLePuedeCambiarElNombre())
            ->modalHeading('Cambiar el nombre')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Guardar')
            ->fillForm(fn (PresupuestoLinea $record): array => ['texto' => $record->texto])
            ->schema([
                CampoMayusculas::make('texto')
                    ->label('Nombre')
                    ->required()
                    ->minLength(2)
                    ->maxLength(200)
                    ->helperText('Como sale en el papel: IMPREVISTOS, MARGEN POR COMPLICACIONES.'),
            ])
            ->action(function (PresupuestoLinea $record, array $data): void {
                abort_unless(Gate::allows('update', $this->presupuesto()), 403);

                if (! $this->esBorrador()) {
                    $this->avisarQueYaNoEsBorrador();

                    return;
                }

                app(CotizadorDePresupuesto::class)->ajustarLinea(
                    linea: $record,
                    cantidad: $record->cantidad,
                    texto: is_string($data['texto'] ?? null) ? $data['texto'] : null,
                );

                $this->sincronizarConLaCuenta();
            });
    }

    private function quitar(): Action
    {
        return Action::make('quitar')
            ->label('Quitar')
            ->icon(Heroicon::OutlinedTrash)
            ->iconButton()
            ->tooltip('Quitar el renglón')
            ->color('danger')
            /*
             * La holgura que completa el monto no se quita: volvería a
             * aparecer en el acto, porque falta lo que falta. Se va sola
             * cuando los renglones llegan al monto, y deja de completar
             * —y se puede quitar— si se borra el monto acordado.
             */
            ->visible(fn (PresupuestoLinea $record): bool => $this->esBorrador() && ! $record->completa_el_monto)
            ->requiresConfirmation()
            ->modalHeading('Quitar el renglón')
            ->modalDescription('Se borra del presupuesto. Todavía está en borrador, así que no lo vio nadie.')
            ->action(function (PresupuestoLinea $record): void {
                abort_unless(Gate::allows('update', $this->presupuesto()), 403);

                if (! $this->esBorrador()) {
                    $this->avisarQueYaNoEsBorrador();

                    return;
                }

                app(CotizadorDePresupuesto::class)->quitarLinea($record);

                $this->sincronizarConLaCuenta();
            });
    }

    // ── Interno ───────────────────────────────────────────────────────

    /**
     * Lo que va debajo del concepto: si completa el monto acordado, si no
     * lo cubre el seguro, si es opcional y su nota.
     */
    private function debajoDelConcepto(PresupuestoLinea $linea): ?string
    {
        $partes = [];

        $acordado = $this->presupuesto()->monto_acordado;

        if ($linea->completa_el_monto && $acordado !== null) {
            $partes[] = 'Completa los '.self::lempiras($acordado).' que se le cobran · se ajusta sola';
        }

        if ($this->proyeccion()->noLoCubreElSeguro($linea->id)) {
            $partes[] = 'No lo cubre el seguro';
        }

        if ($linea->opcional === true) {
            $partes[] = 'Opcional · suma igual al total';
        }

        if (is_string($linea->nota) && trim($linea->nota) !== '') {
            $partes[] = $linea->nota;
        }

        return $partes === [] ? null : implode(' · ', $partes);
    }

    private static function lempiras(mixed $monto): string
    {
        return is_numeric($monto) ? 'L '.number_format((float) $monto, 2) : '—';
    }

    /**
     * «3» y no «3.0000»; «2.5» y no «2.5000».
     */
    private static function cantidadLegible(string $cantidad): string
    {
        return str_contains($cantidad, '.') ? rtrim(rtrim($cantidad, '0'), '.') : $cantidad;
    }

    /**
     * La regla de existencia de la casilla de cantidad: en lo que sale del
     * estante, no más de lo que hay en los almacenes de este usuario.
     */
    private function alcanzaLaExistencia(PresupuestoLinea $linea): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($linea): void {
            $item = $linea->item;

            if (! $item instanceof Item || ! self::seTopaEnLaExistencia($item) || ! is_numeric($value)) {
                return;
            }

            $hay = $this->cuantoHayDe($item);

            if ($hay->menorQue(Decimal::de($this->comoCantidad($value)))) {
                $fail("Hay {$hay->redondeado(2)} en existencia: no se puede presupuestar más que eso.");
            }
        };
    }

    /**
     * Lo que se escribe en la tabla entra por la misma puerta que todo:
     * el cotizador, que recalcula, ajusta la holgura que completa el monto
     * y rechaza el precio de lo que va con precio de lista.
     *
     * @param numeric-string|null $cantidad
     * @param numeric-string|null $precio
     */
    private function ajustarDesdeLaTabla(PresupuestoLinea $linea, ?string $cantidad = null, ?string $precio = null): void
    {
        abort_unless(Gate::allows('update', $this->presupuesto()), 403);

        if (! $this->esBorrador()) {
            $this->avisarQueYaNoEsBorrador();

            return;
        }

        try {
            app(CotizadorDePresupuesto::class)->ajustarLinea(
                linea: $linea,
                cantidad: $cantidad ?? $linea->cantidad,
                precioUnitario: $precio,
            );
        } catch (PresupuestoException $e) {
            Notification::make()
                ->danger()
                ->title('No se cambió')
                ->body($e->getMessage())
                ->persistent()
                ->send();

            return;
        }

        $this->sincronizarConLaCuenta();
    }

    /**
     * Cuando la página cambia lo que se le cobra, la holgura que completa
     * cambió: se vuelve a dibujar la tabla para que diga el monto nuevo.
     */
    #[On('lo-que-se-cobra-cambio')]
    public function alCambiarLoQueSeCobra(): void
    {
        $this->presupuesto()->refresh();
    }

    /**
     * La página cambió la edad de la cotización: la columna de la ley se
     * vuelve a calcular con la nueva (21-dic-2026).
     */
    #[On('edad-de-la-cotizacion-cambio')]
    public function alCambiarLaEdad(): void
    {
        $this->presupuesto()->refresh();
        $this->proyeccionHecha = null;
    }

    /**
     * Lo que la cotización adelanta, hecho UNA vez por pintada: cada
     * renglón le pregunta por su ley. Se vuelve a hacer si el presupuesto
     * cambió —se agregó o se quitó un renglón en esta misma petición—.
     */
    private function proyeccion(): ProyeccionDeLaCotizacion
    {
        $presupuesto = $this->presupuesto();
        $huella = $presupuesto->total.'|'.$presupuesto->lineas.'|'.($presupuesto->rango_edad->value ?? '');

        if ($this->proyeccionHecha === null || $this->proyeccionHecha['huella'] !== $huella) {
            $this->proyeccionHecha = [
                'huella'     => $huella,
                'proyeccion' => app(ProyectorDeLaCotizacion::class)->de($presupuesto, now()),
            ];
        }

        return $this->proyeccionHecha['proyeccion'];
    }

    /**
     * «− 39.00» y «30 %» debajo, o nada si el renglón no lleva ley.
     */
    private function leyDelRenglon(PresupuestoLinea $linea, string $que): ?string
    {
        $ley = $this->proyeccion()->delRenglon($linea->id);

        if ($ley === null) {
            return null;
        }

        return $que === 'fraccion'
            ? $ley['fraccion']->comoPorcentaje()
            : '− '.self::lempiras($ley['monto']->redondeado(2));
    }

    /**
     * El ítem detrás de un código escaneado.
     *
     * Primero por código de barras de la PRESENTACIÓN —es lo que trae el
     * envase— y después por el del producto o su código interno
     * (`Item::porCodigo()`).
     */
    private function itemPorCodigo(mixed $codigo): ?Item
    {
        if (! is_string($codigo) || trim($codigo) === '') {
            return null;
        }

        $presentacion = $this->presentacionPorCodigo($codigo);

        if ($presentacion instanceof ItemPresentacion && $presentacion->item instanceof Item) {
            return $presentacion->item;
        }

        return Item::porCodigo($codigo);
    }

    /**
     * La presentación cuyo código de barras coincide: el envase que se
     * acaba de escanear.
     */
    private function presentacionPorCodigo(mixed $codigo): ?ItemPresentacion
    {
        if (! is_string($codigo) || trim($codigo) === '') {
            return null;
        }

        return ItemPresentacion::query()
            ->with('item')
            ->where('codigo_barras', trim($codigo))
            ->first();
    }

    /**
     * Cuánto hay del ítem en los almacenes que este usuario puede operar.
     */
    private function cuantoHayDe(Item $item): Decimal
    {
        $consultor = app(ConsultorDeExistencias::class);
        $total = Decimal::cero();

        foreach (AlmacenesDelUsuario::elegibles()->get() as $almacen) {
            $total = $total->sumar($consultor->totalEn($item, $almacen));
        }

        return $total;
    }

    /**
     * ¿Alcanza la existencia para cotizar esta cantidad?
     *
     * @param numeric-string $cantidad
     */
    private function hayParaCotizar(Item $item, string $cantidad): bool
    {
        if (! self::seTopaEnLaExistencia($item)) {
            return true;
        }

        $hay = $this->cuantoHayDe($item);

        if (! $hay->menorQue(Decimal::de($cantidad))) {
            return true;
        }

        Notification::make()
            ->danger()
            ->title('No hay esa cantidad en existencia')
            ->body(
                "Se piden {$cantidad} de {$item->nombre} y hay {$hay->redondeado(2)}. "
                .'Cotizá hasta lo que hay, o pedile a farmacia que lo reciba primero.'
            )
            ->persistent()
            ->send();

        return false;
    }

    private function itemDe(mixed $id): ?Item
    {
        return is_numeric($id) ? Item::query()->find((int) $id) : null;
    }

    private function presupuesto(): Presupuesto
    {
        $duenio = $this->getOwnerRecord();

        if (! $duenio instanceof Presupuesto) {
            abort(500, 'El panel de renglones se montó sobre algo que no es un presupuesto.');
        }

        return $duenio;
    }

    /**
     * Los renglones se tocan en borrador Y con el paquete ya agregado a
     * la cuenta: mientras el paciente está internado la cirugía se
     * complica, la familia pide otra habitación, y eso pasa TODOS los
     * días (ADR-0009).
     */
    private function esBorrador(): bool
    {
        return $this->presupuesto()->estado->esEditable();
    }

    /**
     * 🔴 EL MONTO DE LA CUENTA SIGUE AL PRESUPUESTO, EN EL ACTO.
     *
     * Cada cinco horas el hospital le dice a la familia cuánto va, y con
     * ese número deciden si siguen, piden el alta o piden traslado. Un
     * total desactualizado no es un detalle de pantalla: es una decisión
     * tomada sobre una cifra que no era.
     *
     * ⚠️ Resincronizar es anular y volver a asentar —un cargo no se
     * edita, §9.0.3—. El Service no hace nada si el monto no cambió.
     */
    private function sincronizarConLaCuenta(): void
    {
        /*
         * El resumen de la página —total, tope, consumo— vive en otro
         * componente: se le avisa para que relea el presupuesto.
         */
        $this->dispatch('renglones-del-presupuesto-cambiaron');

        $presupuesto = $this->presupuesto()->refresh();

        if ($presupuesto->estado !== EstadoPresupuesto::Agregado) {
            return;
        }

        try {
            app(AgregadorDePresupuestoALaCuenta::class)->sincronizar($presupuesto);
        } catch (Throwable $e) {
            Notification::make()
                ->danger()
                ->title('El renglón se guardó, pero la cuenta no se pudo actualizar')
                ->body($e->getMessage())
                ->persistent()
                ->send();
        }
    }

    private function avisarQueYaNoEsBorrador(): void
    {
        Notification::make()
            ->danger()
            ->title('Este presupuesto ya fue emitido')
            ->body('Sus renglones no se tocan. Para cambiarlo, usá «Revisar»: crea uno nuevo y deja este como sustituido.')
            ->send();
    }

    private function siguienteOrden(): int
    {
        $ultimo = $this->presupuesto()->detalle()->where('completa_el_monto', false)->max('orden');

        return (is_numeric($ultimo) ? (int) $ultimo : 0) + 10;
    }

    /**
     * ⚠️ Un `<input type="number">` viaja por Livewire como NÚMERO de
     * JavaScript y llega a PHP como **float**. Devolver '0' ante lo que
     * no se entiende es el bug que ya costó dos rondas en recepciones y
     * compras (§ conversores de formulario).
     *
     * @param numeric-string $porDefecto
     *
     * @return numeric-string
     */
    private function comoCantidad(mixed $valor, string $porDefecto = '1.0000'): string
    {
        $texto = match (true) {
            is_int($valor)    => (string) $valor,
            is_float($valor)  => number_format($valor, 4, '.', ''),
            is_string($valor) => trim($valor),
            default           => '',
        };

        /*
         * UNA sola salida, y validada. `number_format()` devuelve `string`
         * a secas, así que sin este `is_numeric()` final nada garantiza
         * que lo que sale sea un número — y lo que hay del otro lado es
         * `Decimal::de()`, que revienta con lo que no entiende.
         */
        return is_numeric($texto) ? $texto : $porDefecto;
    }
}
