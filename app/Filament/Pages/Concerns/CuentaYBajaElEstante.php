<?php

declare(strict_types=1);

namespace App\Filament\Pages\Concerns;

use App\Domain\Enums\MotivoDeAjuste;
use App\Domain\Enums\TipoDeAjuste;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Ajuste;
use App\Models\AjusteLinea;
use App\Models\Almacen;
use App\Models\Conteo;
use App\Models\ConteoLinea;
use App\Models\Existencia;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Lote;
use App\Models\Unidad;
use App\Services\ContadorDesdeExistencias;
use App\Services\CorrectorDesdeExistencias;
use App\Services\DescargadorDeExistencias;
use App\Services\DeshacedorDeBaja;
use App\Services\HistorialDelProducto;
use App\Support\AlmacenesDelUsuario;
use App\Support\ProductosDelRol;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * ─────────────────────────────────────────────────────────────────────
 * «CONTAR», «SUBIR» Y «BAJAR», EN LA FILA DEL PRODUCTO (21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «que desde aquí se pueda contar, y ajustes y bajas desde aquí,
 * más fácil: así se maneja desde Existencias, en cada producto».
 *
 *   · Contar: lote por lote, a ciegas. Entra al conteo físico abierto del
 *     almacén (`ContadorDesdeExistencias`); la diferencia se asienta al
 *     cerrarlo, y lo cierra otra persona. En el estante del laboratorio
 *     no: ahí guardar YA corrige, y no le pide a nadie (23-dic-2026,
 *     `CorrectorDesdeExistencias`).
 *   · Subir: de qué lote, cuánto y por qué, cuando hay más de lo que dice
 *     el sistema. Lo que llega del proveedor sigue entrando por Recibir.
 *   · Bajar: de qué lote, cuánto y por qué. Un ajuste de un renglón
 *     (`DescargadorDeExistencias`), en su reporte según el motivo.
 *
 * Solo los estantes que la persona opera y solo lo que maneja su área: el
 * laboratorista ve sus lotes del laboratorio y nada más.
 */
trait CuentaYBajaElEstante
{
    /** Cuántos lotes agotados se ofrecen al subir: los últimos que se movieron. */
    private const LOTES_EN_CERO = 10;

    /**
     * Las existencias con saldo de cada producto en los estantes que esta
     * persona opera: el kit abierto primero, después el que vence antes.
     *
     * @var array<int, array<int, Existencia>>
     */
    private array $existenciasDelEstante = [];

    /**
     * Los últimos lotes en cero de cada producto, para «Subir».
     *
     * @var array<int, array<int, Existencia>>
     */
    private array $existenciasEnCero = [];

    // ── Contar ────────────────────────────────────────────────────────

    private function contarAction(): Action
    {
        return Action::make('contar')
            ->label('Contar')
            ->icon(Heroicon::OutlinedClipboardDocumentList)
            ->color('gray')
            ->link()
            ->modalIcon(Heroicon::OutlinedClipboardDocumentList)
            ->modalHeading(fn (Item $record): string => 'Contar · '.$record->nombre)
            ->modalDescription(fn (Item $record): string => $this->seCorrigeAlContar($record)
                ? 'Contá lo que hay en el estante, lote por lote. Al guardar, la existencia queda en lo que contaste.'
                : 'Contá lo que hay en el estante, lote por lote. Si sabés por qué no cuadraría, decilo: lo lee '
                    .'quien cierra el conteo y aprueba la diferencia.')
            ->modalWidth('4xl')
            ->modalSubmitActionLabel('Guardar el conteo')
            ->visible(fn (Item $record): bool => Gate::allows('create', Conteo::class)
                && ! $record->tieneStockInfinito()
                && ProductosDelRol::puedeManejar($record)
                && $this->existenciasDelEstante($record) !== [])
            ->fillForm(fn (Item $record): array => [
                'lotes' => array_values(array_map(
                    static fn (Existencia $fila): array => [
                        'existencia_id' => $fila->id,
                        'lote'          => self::comoSeLeeLaFila($fila),
                        'cantidad'      => null,
                        'por_que'       => null,
                        'nota'          => null,
                        'envio'         => (string) Str::uuid(),
                    ],
                    $this->existenciasDelEstante($record),
                )),
            ])
            ->schema(fn (Item $record): array => [
                /*
                 * Una tarjeta por lote: arriba el lote —número, vencimiento,
                 * si está abierto, en qué estante—, que no se edita; abajo
                 * cuántas hay y, si se sabe, por qué no cuadraría
                 * (Mauricio: «un motivo para cuadrarlo: era error, se tenía
                 * que bajar de otro, cosas así»).
                 */
                Repeater::make('lotes')
                    ->hiddenLabel()
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->itemLabel(fn (array $state): ?string => is_string($state['lote'] ?? null) ? $state['lote'] : null)
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 3])->schema([
                            TextInput::make('cantidad')
                                ->label('Cuántas hay')
                                ->required()
                                ->numeric()
                                ->inputMode('decimal')
                                ->step('any')
                                ->minValue(0)
                                ->placeholder('0')
                                ->suffix(self::unidadDelEstante($record))
                                ->live(onBlur: true)
                                ->helperText(fn (Get $get): ?string => $this->comoVaElConteo(
                                    $record,
                                    $get('existencia_id'),
                                    $get('cantidad'),
                                )),

                            Select::make('por_que')
                                ->label('Si no cuadra, ¿por qué?')
                                ->options(self::porQueNoCuadra())
                                ->placeholder('Si lo sabés')
                                ->native(false),

                            CampoMayusculas::make('nota')
                                ->label('Nota')
                                ->placeholder('SE BAJÓ DEL OTRO LOTE')
                                ->maxLength(150),
                        ]),

                        Hidden::make('lote')->dehydrated(false),
                        Hidden::make('existencia_id'),
                        Hidden::make('envio'),
                    ]),
            ])
            ->action(function (array $data, Item $record, Action $action): void {
                if (! $this->guardarElConteo($record, $data)) {
                    $action->halt();
                }
            });
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function guardarElConteo(Item $producto, array $data): bool
    {
        $mias = $this->existenciasDelEstante($producto);
        $filas = is_array($data['lotes'] ?? null) ? $data['lotes'] : [];

        /** @var array<int, list<array{lote: Lote|null, cantidad: Decimal, envio: string|null, notas: string|null}>> $porAlmacen */
        $porAlmacen = [];

        foreach ($filas as $fila) {
            if (! is_array($fila) || ! is_numeric($fila['existencia_id'] ?? null) || ! is_numeric($fila['cantidad'] ?? null)) {
                continue;
            }

            $existencia = $mias[(int) $fila['existencia_id']] ?? null;

            if (! $existencia instanceof Existencia) {
                continue;
            }

            $porAlmacen[$existencia->almacen_id][] = [
                'lote'     => $existencia->lote_id === null ? null : $existencia->lote,
                'cantidad' => Decimal::de((string) $fila['cantidad']),
                'envio'    => is_string($fila['envio'] ?? null) ? $fila['envio'] : null,
                'notas'    => self::notaDelConteo($fila['por_que'] ?? null, $fila['nota'] ?? null),
            ];
        }

        if ($porAlmacen === []) {
            Notification::make()->danger()->title('Anotá cuántas hay en cada lote.')->send();

            return false;
        }

        $lineas = [];
        $corregidas = [];

        try {
            foreach ($porAlmacen as $almacenId => $lecturas) {
                $almacen = Almacen::query()->find($almacenId);

                if ($almacen instanceof Almacen && $almacen->seControlaSolo() && ! $producto->es_controlado) {
                    $corregidas = [
                        ...$corregidas,
                        ...app(CorrectorDesdeExistencias::class)->dejarEnLoContado($producto, $almacen, $lecturas),
                    ];
                } elseif ($almacen instanceof Almacen) {
                    $lineas = [...$lineas, ...app(ContadorDesdeExistencias::class)->contar($producto, $almacen, $lecturas)];
                }
            }
        } catch (SihlaException $e) {
            Notification::make()->danger()->title('No se guardó el conteo')->body($e->getMessage())->persistent()->send();

            return false;
        }

        $this->existenciasDelEstante = [];
        $this->existenciasEnCero = [];

        if ($corregidas !== []) {
            $this->olvidarLoLeido();
            $this->avisarLoCorregido($producto, $corregidas);
        }

        if ($lineas === []) {
            return true;
        }

        $detalle = array_map(fn (ConteoLinea $linea): string => self::comoQuedoLaLinea($linea, $producto), $lineas);
        $recontar = array_filter($lineas, static fn (ConteoLinea $linea): bool => (bool) $linea->exige_recuento);

        Notification::make()
            ->title($recontar === [] ? 'Conteo guardado' : 'Volvé a contar: la diferencia es grande')
            ->body(implode(' · ', $detalle)
                .($recontar === []
                    ? ' Lo que no cuadra se corrige al cerrar el conteo físico.'
                    : ' Contá otra vez los lotes marcados: la segunda lectura reemplaza a la primera.'))
            ->color($recontar === [] ? 'success' : 'warning')
            ->persistent()
            ->send();

        return true;
    }

    /**
     * @param list<array{lote: string, habia: Decimal, contado: Decimal}> $corregidas
     */
    private function avisarLoCorregido(Item $producto, array $corregidas): void
    {
        $unidad = self::unidadDelEstante($producto);
        $detalle = [];
        $cambio = false;

        foreach ($corregidas as $fila) {
            $diferencia = $fila['contado']->restar($fila['habia']);
            $cambio = $cambio || ! $diferencia->esCero();

            $detalle[] = $diferencia->esCero()
                ? "{$fila['lote']}: coincide"
                : "{$fila['lote']}: había ".self::numero($fila['habia']).', quedó en '.self::numero($fila['contado'])." {$unidad}";
        }

        Notification::make()
            ->success()
            ->title($cambio ? 'Existencia corregida' : 'Todo coincide')
            ->body($producto->nombre.' · '.implode(' · ', $detalle))
            ->send();
    }

    /**
     * ¿Guardar el conteo de este producto ya corrige? Sí, si todo lo que
     * se está contando es del estante que se controla solo.
     */
    private function seCorrigeAlContar(Item $producto): bool
    {
        if ($producto->es_controlado) {
            return false;
        }

        foreach ($this->existenciasDelEstante($producto) as $fila) {
            if (! $fila->almacen->seControlaSolo()) {
                return false;
            }
        }

        return true;
    }

    /**
     * «El sistema dice 21: sobran 2», al escribir. Solo donde guardar ya
     * corrige: ahí es lo que atrapa un número mal tecleado. En los demás
     * estantes se cuenta a ciegas y no se dice nada.
     */
    private function comoVaElConteo(Item $producto, mixed $existenciaId, mixed $cantidad): ?string
    {
        $fila = is_numeric($existenciaId) ? ($this->existenciasDelEstante($producto)[(int) $existenciaId] ?? null) : null;

        if (! $fila instanceof Existencia || ! is_numeric($cantidad) || $producto->es_controlado || ! $fila->almacen->seControlaSolo()) {
            return null;
        }

        $diferencia = Decimal::de((string) $cantidad)->restar($fila->cantidadDecimal());

        return 'El sistema dice '.self::numero($fila->cantidadDecimal()).': '.match (true) {
            $diferencia->esCero()     => 'coincide.',
            $diferencia->esNegativo() => 'faltan '.self::numero($diferencia->por('-1')).'.',
            default                   => 'sobran '.self::numero($diferencia).'.',
        };
    }

    private static function numero(Decimal $cantidad): string
    {
        return ItemPresentacion::sinCerosDeMas($cantidad->redondeado(2));
    }

    /**
     * Por qué podría no cuadrar un lote, para quien cierra el conteo.
     *
     * @return array<string, string>
     */
    private static function porQueNoCuadra(): array
    {
        return [
            'otro_lote'     => 'Se bajó o se cobró de otro lote',
            'sin_registrar' => 'Se usó y no se registró',
            'de_mas'        => 'Se registró de más',
            'danado'        => 'Se dañó o se perdió',
            'recepcion'     => 'Error al recibir o al cargar',
            'otro'          => 'Otra razón',
        ];
    }

    /**
     * «SE BAJÓ O SE COBRÓ DE OTRO LOTE · LO SACARON DEL LOTE 2»: el
     * motivo elegido y la nota, en la nota de la línea del conteo.
     */
    private static function notaDelConteo(mixed $porQue, mixed $nota): ?string
    {
        $partes = [];
        $motivos = self::porQueNoCuadra();

        if (is_string($porQue) && array_key_exists($porQue, $motivos)) {
            $partes[] = mb_strtoupper($motivos[$porQue]);
        }

        if (is_string($nota) && trim($nota) !== '') {
            $partes[] = mb_strtoupper(trim($nota));
        }

        return $partes === [] ? null : implode(' · ', $partes);
    }

    /**
     * «L-123: coincide», «L-123: faltan 3 UND», «L-123: sobran 2 UND».
     */
    private static function comoQuedoLaLinea(ConteoLinea $linea, Item $producto): string
    {
        $numero = $linea->lote_id === null ? null : Lote::query()->whereKey($linea->lote_id)->value('numero');
        $lote = is_string($numero) ? $numero : 'Sin lote';
        $diferencia = Decimal::de($linea->cantidad_contada ?? '0')->restar($linea->cantidad_sistema ?? '0');
        $unidad = self::unidadDelEstante($producto);
        $cuanto = ItemPresentacion::sinCerosDeMas($diferencia->esNegativo()
            ? $diferencia->por('-1')->redondeado(2)
            : $diferencia->redondeado(2));

        return match (true) {
            $diferencia->esCero()     => "{$lote}: coincide",
            $diferencia->esNegativo() => "{$lote}: faltan {$cuanto} {$unidad}",
            default                   => "{$lote}: sobran {$cuanto} {$unidad}",
        };
    }

    // ── Subir (23-dic-2026) ───────────────────────────────────────────

    private function subirAction(): Action
    {
        return Action::make('subir')
            ->label('Subir')
            ->icon(Heroicon::OutlinedPlusCircle)
            ->color('success')
            ->link()
            ->modalIcon(Heroicon::OutlinedPlusCircle)
            ->modalHeading(fn (Item $record): string => 'Subir · '.$record->nombre)
            ->modalDescription('Cuando en el estante hay más de lo que dice el sistema. Lo que llega del proveedor entra por Recibir mercadería.')
            ->modalWidth('xl')
            ->modalSubmitActionLabel('Subir al inventario')
            ->visible(fn (Item $record): bool => Gate::allows('create', Ajuste::class)
                && ! $record->tieneStockInfinito()
                && ! $record->es_controlado
                && ProductosDelRol::puedeManejar($record)
                && ($this->existenciasDelEstante($record) !== [] || $this->existenciasEnCero($record) !== []))
            ->fillForm(fn (Item $record): array => [
                'clave'         => (string) Str::uuid(),
                'existencia_id' => array_key_first($this->existenciasParaSubir($record)),
                'cantidad'      => '1',
                'por_que'       => null,
                'nota'          => null,
            ])
            ->schema(fn (Item $record): array => [
                Hidden::make('clave'),

                Select::make('existencia_id')
                    ->label('¿En qué lote?')
                    ->options(fn (): array => array_map(
                        static fn (Existencia $fila): string => self::comoSeLeeLaFila($fila, conCantidad: true),
                        $this->existenciasParaSubir($record),
                    ))
                    ->required()
                    ->native(false)
                    ->live(),

                TextInput::make('cantidad')
                    ->label('¿Cuántas se suman?')
                    ->required()
                    ->numeric()
                    ->inputMode('decimal')
                    ->step('any')
                    ->minValue(0.0001)
                    ->suffix(self::unidadDelEstante($record))
                    ->live(onBlur: true)
                    ->helperText(function (Get $get) use ($record): ?string {
                        $fila = $this->existenciaElegidaParaSubir($record, $get('existencia_id'));
                        $cuantas = $get('cantidad');

                        if (! $fila instanceof Existencia || ! is_numeric($cuantas)) {
                            return null;
                        }

                        $hay = $fila->cantidadDecimal();

                        return 'En ese lote hay '.self::numero($hay).': van a quedar '
                            .self::numero($hay->sumar(Decimal::de((string) $cuantas))).' '.self::unidadDelEstante($record).'.';
                    }),

                Select::make('por_que')
                    ->label('¿Por qué?')
                    ->options(self::porQueSeSube())
                    ->required()
                    ->native(false)
                    ->live(),

                CampoMayusculas::make('nota')
                    ->label('Nota')
                    ->maxLength(150)
                    ->placeholder('OPCIONAL')
                    ->required(fn (Get $get): bool => $get('por_que') === 'otro'),
            ])
            ->action(function (array $data, Item $record, Action $action): void {
                if (! $this->guardarLaSubida($record, $data)) {
                    $action->halt();
                }
            });
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function guardarLaSubida(Item $producto, array $data): bool
    {
        $existencia = $this->existenciaElegidaParaSubir($producto, $data['existencia_id'] ?? null);
        $porQue = is_string($data['por_que'] ?? null) ? (self::porQueSeSube()[$data['por_que']] ?? null) : null;

        if (! $existencia instanceof Existencia || $porQue === null || ! is_numeric($data['cantidad'] ?? null)) {
            Notification::make()->danger()->title('Elegí el lote, cuántas y por qué.')->send();

            return false;
        }

        $cantidad = Decimal::de((string) $data['cantidad']);
        $nota = is_string($data['nota'] ?? null) ? trim($data['nota']) : '';

        try {
            app(CorrectorDesdeExistencias::class)->subir(
                $existencia,
                $cantidad,
                mb_strtoupper($nota === '' ? $porQue : $porQue.' · '.$nota),
                is_string($data['clave'] ?? null) ? $data['clave'] : null,
            );
        } catch (SihlaException $e) {
            Notification::make()->danger()->title('No se subió')->body($e->getMessage())->persistent()->send();

            return false;
        }

        $this->existenciasDelEstante = [];
        $this->existenciasEnCero = [];
        $this->olvidarLoLeido();

        Notification::make()
            ->success()
            ->title('Subido: '.self::numero($cantidad).' '.self::unidadDelEstante($producto))
            ->body($producto->nombre.' · '.$porQue.'. Queda en Ajustes y bajas con tu nombre.')
            ->send();

        return true;
    }

    /**
     * @return array<string, string>
     */
    private static function porQueSeSube(): array
    {
        return [
            'aparecio'      => 'Había más en el estante',
            'bajado_de_mas' => 'Se bajó o se cobró de más',
            'mal_recibido'  => 'Se recibió o se cargó de menos',
            'otro'          => 'Otra razón',
        ];
    }

    /**
     * Los lotes que tienen algo y, después, los últimos que quedaron en
     * cero: el sistema dice que se acabó y en el estante todavía hay.
     *
     * @return array<int, Existencia>
     */
    private function existenciasParaSubir(Item $producto): array
    {
        return $this->existenciasDelEstante($producto) + $this->existenciasEnCero($producto);
    }

    /**
     * @return array<int, Existencia>
     */
    private function existenciasEnCero(Item $producto): array
    {
        $id = (int) $producto->id;

        if (array_key_exists($id, $this->existenciasEnCero)) {
            return $this->existenciasEnCero[$id];
        }

        $filas = [];

        $existencias = Existencia::query()
            ->with(['lote', 'almacen'])
            ->where('item_id', $id)
            ->whereIn('almacen_id', $this->estantesQueOpera())
            ->where('cantidad', 0)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit(self::LOTES_EN_CERO)
            ->get();

        foreach ($existencias as $existencia) {
            $filas[(int) $existencia->id] = $existencia;
        }

        return $this->existenciasEnCero[$id] = $filas;
    }

    private function existenciaElegidaParaSubir(Item $producto, mixed $id): ?Existencia
    {
        return is_numeric($id) ? ($this->existenciasParaSubir($producto)[(int) $id] ?? null) : null;
    }

    // ── Bajar ─────────────────────────────────────────────────────────

    private function bajarAction(): Action
    {
        return Action::make('bajar')
            ->label('Bajar')
            ->icon(Heroicon::OutlinedMinusCircle)
            ->color('danger')
            ->link()
            ->modalIcon(Heroicon::OutlinedMinusCircle)
            ->modalHeading(fn (Item $record): string => 'Bajar · '.$record->nombre)
            ->modalDescription('Lo que sale del estante sin venderse: lo que se usó, se rompió, se dañó o se venció.')
            ->modalWidth('xl')
            ->modalSubmitActionLabel('Bajar del inventario')
            ->visible(fn (Item $record): bool => Gate::allows('create', Ajuste::class)
                && ! $record->tieneStockInfinito()
                && ! $record->es_controlado
                && ProductosDelRol::puedeManejar($record)
                && $this->existenciasDelEstante($record) !== [])
            ->fillForm(function (Item $record): array {
                $sugerida = $this->existenciaSugeridaParaBajar($record);

                return [
                    'clave'         => (string) Str::uuid(),
                    'existencia_id' => $sugerida?->id,
                    'motivo'        => $sugerida instanceof Existencia && self::esDelLaboratorio($sugerida)
                        ? MotivoDeAjuste::UsoEnElLaboratorio->value
                        : null,
                    'cantidad' => '1',
                ];
            })
            ->schema(fn (Item $record): array => [
                Hidden::make('clave'),

                Select::make('existencia_id')
                    ->label('¿De qué lote?')
                    ->options(fn (): array => array_map(
                        static fn (Existencia $fila): string => self::comoSeLeeLaFila($fila, conCantidad: true),
                        $this->existenciasDelEstante($record),
                    ))
                    ->required()
                    ->native(false)
                    ->live(),

                Select::make('motivo')
                    ->label('¿Por qué?')
                    ->options(fn (Get $get): array => self::motivosParaBajar(
                        $this->existenciaElegidaParaBajar($record, $get('existencia_id')),
                    ))
                    ->required()
                    ->native(false)
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Get $get, Set $set) use ($record): void {
                        $fila = $this->existenciaElegidaParaBajar($record, $get('existencia_id'));

                        if ($state === MotivoDeAjuste::Vencido->value && $fila instanceof Existencia) {
                            $set('cantidad', ItemPresentacion::sinCerosDeMas($fila->cantidadDecimal()->redondeado(4)));
                        }
                    }),

                TextInput::make('cantidad')
                    ->label('¿Cuántas?')
                    ->required()
                    ->numeric()
                    ->inputMode('decimal')
                    ->step('any')
                    ->minValue(0.0001)
                    ->suffix(self::unidadDelEstante($record))
                    ->helperText(function (Get $get) use ($record): ?string {
                        $fila = $this->existenciaElegidaParaBajar($record, $get('existencia_id'));

                        return $fila instanceof Existencia
                            ? 'En ese lote hay '.ItemPresentacion::sinCerosDeMas($fila->cantidadDecimal()->redondeado(2))
                                .' '.self::unidadDelEstante($record).'.'
                            : null;
                    }),

                CampoMayusculas::make('nota')
                    ->label('¿Qué pasó?')
                    ->maxLength(200)
                    ->placeholder('SE CAYÓ AL PISO, VINO GOLPEADO, SE REPITIÓ LA PRUEBA…')
                    ->required(function (Get $get): bool {
                        $motivo = is_string($get('motivo')) ? MotivoDeAjuste::tryFrom($get('motivo')) : null;

                        return $motivo instanceof MotivoDeAjuste && $motivo->pideExplicacion();
                    }),
            ])
            ->action(function (array $data, Item $record, Action $action): void {
                if (! $this->guardarLaBaja($record, $data)) {
                    $action->halt();
                }
            });
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function guardarLaBaja(Item $producto, array $data): bool
    {
        $existencia = $this->existenciaElegidaParaBajar($producto, $data['existencia_id'] ?? null);
        $motivo = is_string($data['motivo'] ?? null) ? MotivoDeAjuste::tryFrom($data['motivo']) : null;

        if (! $existencia instanceof Existencia || ! $motivo instanceof MotivoDeAjuste || ! is_numeric($data['cantidad'] ?? null)) {
            Notification::make()->danger()->title('Elegí el lote, el motivo y cuántas.')->send();

            return false;
        }

        $cantidad = Decimal::de((string) $data['cantidad']);

        try {
            app(DescargadorDeExistencias::class)->bajar(
                $existencia,
                $motivo,
                $cantidad,
                is_string($data['nota'] ?? null) ? $data['nota'] : null,
                is_string($data['clave'] ?? null) ? $data['clave'] : null,
            );
        } catch (SihlaException $e) {
            Notification::make()->danger()->title('No se bajó')->body($e->getMessage())->persistent()->send();

            return false;
        }

        $this->existenciasDelEstante = [];
        $this->existenciasEnCero = [];
        $this->olvidarLoLeido();

        Notification::make()
            ->success()
            ->title('Bajado: '.ItemPresentacion::sinCerosDeMas($cantidad->redondeado(2)).' '.self::unidadDelEstante($producto))
            ->body($producto->nombre.' · '.$motivo->etiqueta().'. Queda en Ajustes y bajas con tu nombre.')
            ->send();

        return true;
    }

    /**
     * Los motivos de baja, por tipo. El consumo del turno solo en el
     * estante del laboratorio.
     *
     * @return array<string, array<string, string>>
     */
    private static function motivosParaBajar(?Existencia $fila): array
    {
        $tipos = [TipoDeAjuste::Merma, TipoDeAjuste::Vencimiento, TipoDeAjuste::Correccion];

        if ($fila instanceof Existencia && self::esDelLaboratorio($fila)) {
            array_unshift($tipos, TipoDeAjuste::ConsumoDelTurno);
        }

        $grupos = [];

        foreach ($tipos as $tipo) {
            foreach ($tipo->motivos() as $motivo) {
                if ($motivo->admiteSalida()) {
                    $grupos[$tipo->etiqueta()][$motivo->value] = $motivo->etiqueta();
                }
            }
        }

        return $grupos;
    }

    private function existenciaSugeridaParaBajar(Item $producto): ?Existencia
    {
        $hoy = now()->toDateString();

        foreach ($this->existenciasDelEstante($producto) as $fila) {
            $lote = $fila->lote_id === null ? null : $fila->lote;
            $vence = $lote instanceof Lote ? $lote->fecha_vencimiento?->toDateString() : null;

            if ($vence === null || $vence >= $hoy) {
                return $fila;
            }
        }

        $todas = $this->existenciasDelEstante($producto);

        return $todas === [] ? null : $todas[array_key_first($todas)];
    }

    private function existenciaElegidaParaBajar(Item $producto, mixed $id): ?Existencia
    {
        return is_numeric($id) ? ($this->existenciasDelEstante($producto)[(int) $id] ?? null) : null;
    }

    // ── Historial y deshacer una baja ─────────────────────────────────

    /**
     * Lo último que pasó con el producto, con quién y cuándo, y
     * «Deshacer» en la baja que se puede deshacer (21-dic-2026).
     */
    private function historialAction(): Action
    {
        return Action::make('historial')
            ->label('Historial')
            ->icon(Heroicon::OutlinedClock)
            ->color('gray')
            ->link()
            ->modalIcon(Heroicon::OutlinedClock)
            ->modalHeading(fn (Item $record): string => 'Historial · '.$record->nombre)
            ->modalDescription('Lo último que pasó con este producto en tus estantes: qué, quién, cuándo y cuánto quedó.')
            ->modalWidth('5xl')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->visible(fn (Item $record): bool => ! $record->tieneStockInfinito()
                && ProductosDelRol::puedeManejar($record))
            /*
             * «Deshacer» se monta ENCIMA de este modal: Filament la busca
             * entre las acciones del modal padre (§9.M43).
             */
            ->registerModalActions([
                $this->deshacerBajaAction(),
            ])
            ->modalContent(fn (Item $record): View => view('filament.pages.partials.historial-del-producto', [
                'movimientos' => app(HistorialDelProducto::class)->movimientos($record, $this->estantesQueOpera()),
                'contado'     => app(HistorialDelProducto::class)->contadoSinCerrar($record, $this->estantesQueOpera()),
            ]));
    }

    public function deshacerBajaAction(): Action
    {
        return Action::make('deshacerBaja')
            ->modalHeading('Deshacer una baja')
            ->modalDescription(
                'Vuelve al estante lo que se bajó por error, con un movimiento de corrección. La baja queda en '
                .'el historial, y la corrección dice a cuál deshace y por qué.'
            )
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Deshacer')
            ->fillForm(function (array $arguments): array {
                $linea = self::lineaDeLaBaja($arguments);

                return [
                    'clave'    => (string) Str::uuid(),
                    'cantidad' => $linea instanceof AjusteLinea
                        ? ItemPresentacion::sinCerosDeMas(Decimal::de($linea->cantidad)->por('-1')->redondeado(4))
                        : null,
                ];
            })
            ->schema([
                Hidden::make('clave'),

                TextInput::make('cantidad')
                    ->label('¿Cuántas vuelven al estante?')
                    ->helperText('Si se bajaron 2 y era 1, poné 1.')
                    ->required()
                    ->numeric()
                    ->inputMode('decimal')
                    ->step('any')
                    ->minValue(0.0001),

                CampoMayusculas::make('por_que')
                    ->label('¿Qué pasó?')
                    ->placeholder('ERA 1, NO 2 / ERA OTRO PRODUCTO')
                    ->required()
                    ->minLength(10)
                    ->maxLength(200),
            ])
            ->action(function (array $data, array $arguments, Action $action): void {
                $linea = self::lineaDeLaBaja($arguments);

                if (! $linea instanceof AjusteLinea || ! is_numeric($data['cantidad'] ?? null)) {
                    Notification::make()->danger()->title('No se encontró esa baja.')->send();
                    $action->halt();

                    return;
                }

                try {
                    app(DeshacedorDeBaja::class)->deshacer(
                        $linea,
                        Decimal::de((string) $data['cantidad']),
                        is_string($data['por_que'] ?? null) ? $data['por_que'] : '',
                        is_string($data['clave'] ?? null) ? $data['clave'] : null,
                    );
                } catch (SihlaException $e) {
                    Notification::make()->danger()->title('No se deshizo')->body($e->getMessage())->persistent()->send();
                    $action->halt();

                    return;
                }

                $this->existenciasDelEstante = [];
                $this->existenciasEnCero = [];
                $this->olvidarLoLeido();

                Notification::make()
                    ->success()
                    ->title('Baja deshecha')
                    ->body('Volvió al estante. En el historial quedan la baja y su corrección.')
                    ->send();
            });
    }

    /**
     * @param array<array-key, mixed> $arguments
     */
    private static function lineaDeLaBaja(array $arguments): ?AjusteLinea
    {
        $id = $arguments['linea'] ?? null;

        return is_numeric($id) ? AjusteLinea::query()->find((int) $id) : null;
    }

    /**
     * @return list<int>
     */
    private function estantesQueOpera(): array
    {
        return array_values(AlmacenesDelUsuario::elegibles()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    // ── Lo que comparten ──────────────────────────────────────────────

    /**
     * @return array<int, Existencia>
     */
    private function existenciasDelEstante(Item $producto): array
    {
        $id = (int) $producto->id;

        if (array_key_exists($id, $this->existenciasDelEstante)) {
            return $this->existenciasDelEstante[$id];
        }

        $almacenes = AlmacenesDelUsuario::elegibles()->pluck('id')->all();
        $filas = [];

        if ($almacenes !== []) {
            $existencias = Existencia::query()
                ->with(['lote', 'almacen'])
                ->leftJoin('lotes', 'existencias.lote_id', '=', 'lotes.id')
                ->where('existencias.item_id', $id)
                ->whereIn('existencias.almacen_id', $almacenes)
                ->conSaldo()
                ->orderByRaw('lotes.fecha_apertura asc nulls last')
                ->orderByRaw('lotes.fecha_vencimiento asc nulls last')
                ->orderBy('existencias.id')
                ->select('existencias.*')
                ->get();

            foreach ($existencias as $existencia) {
                $filas[(int) $existencia->id] = $existencia;
            }
        }

        return $this->existenciasDelEstante[$id] = $filas;
    }

    /**
     * «L-123 · vence 30/06/2027 · abierto · LABORATORIO», y con la cantidad
     * para el «Bajar». Contar va a ciegas: no la lleva.
     */
    private static function comoSeLeeLaFila(Existencia $fila, bool $conCantidad = false): string
    {
        $lote = $fila->lote_id === null ? null : $fila->lote;
        $partes = [$lote instanceof Lote ? $lote->numero : 'Sin lote'];

        if ($lote instanceof Lote && $lote->fecha_vencimiento !== null) {
            $partes[] = 'vence '.$lote->fecha_vencimiento->format('d/m/Y');
        }

        if ($lote instanceof Lote && $lote->fecha_apertura !== null) {
            $partes[] = 'abierto';
        }

        $partes[] = $fila->almacen->nombre;

        if ($conCantidad) {
            $partes[] = 'hay '.ItemPresentacion::sinCerosDeMas($fila->cantidadDecimal()->redondeado(2));
        }

        return implode(' · ', $partes);
    }

    private static function esDelLaboratorio(Existencia $fila): bool
    {
        return $fila->almacen->esDelLaboratorio();
    }

    private static function unidadDelEstante(Item $producto): string
    {
        $unidad = $producto->unidadDispensacion;

        return $unidad instanceof Unidad ? $unidad->codigo : 'UND';
    }
}
