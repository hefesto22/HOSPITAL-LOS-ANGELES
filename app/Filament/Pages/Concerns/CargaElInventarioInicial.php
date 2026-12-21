<?php

declare(strict_types=1);

namespace App\Filament\Pages\Concerns;

use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LoteContado;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Ajuste;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\MovimientoKardex;
use App\Models\Unidad;
use App\Services\CargadorDeInventarioInicial;
use App\Support\AlmacenesDelUsuario;
use App\Support\ProductosDelRol;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * ─────────────────────────────────────────────────────────────────────
 * «INVENTARIO INICIAL», EN LA FILA DEL PRODUCTO (21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «debe haber dónde registremos el stock inicial, ya que no se
 * ingresará desde mercadería». El botón aparece en Existencias, en cada
 * producto que todavía no lleva existencia en un estante que la persona
 * opera —está en stock infinito, o nunca le entró nada ahí—, y pide lo
 * que hay lote por lote. Lo asienta `CargadorDeInventarioInicial`, que
 * vuelve a revisar todo al guardar.
 *
 * Es un trait de la página `Existencias`: usa lo que la página ya leyó
 * para pintar (`lugaresDe()`, `tieneAlgoQuePuedaMover()`), así que el
 * botón no cuesta una consulta por renglón.
 */
trait CargaElInventarioInicial
{
    /**
     * Los productos de la página a los que alguna vez les entró algo en
     * los estantes que esta persona opera. Una consulta por pintada.
     *
     * @var list<int>|null
     */
    private ?array $conEntradasDeLaPagina = null;

    /**
     * @var array<int, string>|null
     */
    private ?array $almacenesParaElInicial = null;

    private function inventarioInicialAction(): Action
    {
        return Action::make('inventarioInicial')
            ->label('Inventario inicial')
            ->icon(Heroicon::OutlinedClipboardDocumentCheck)
            ->color('success')
            ->link()
            ->modalIcon(Heroicon::OutlinedClipboardDocumentCheck)
            ->modalHeading(fn (Item $record): string => 'Inventario inicial · '.$record->nombre)
            ->modalDescription(fn (Item $record): string => $record->tieneStockInfinito()
                ? 'Lo que hay hoy en el estante, lote por lote. Al guardar, el producto deja el stock infinito: '
                    .'desde ahí cada salida descuenta de aquí, y en cero no se puede cargar a una cuenta.'
                : 'Lo que hay hoy en el estante, lote por lote. Se carga una sola vez: lo que llegue después entra '
                    .'por Recibir mercadería, y si algo no cuadra se corrige con un conteo físico.')
            ->modalWidth('4xl')
            ->modalSubmitActionLabel('Guardar el inventario inicial')
            ->visible(fn (Item $record): bool => $this->puedeCargarElInicial($record))
            ->fillForm(fn (): array => [
                'clave'      => (string) Str::uuid(),
                'almacen_id' => $this->almacenSugeridoParaElInicial(),
                'lotes'      => [['numero' => null, 'vence' => null, 'apertura' => null, 'cantidad' => null]],
            ])
            ->schema(fn (Item $record): array => [
                Hidden::make('clave'),

                Select::make('almacen_id')
                    ->label('¿En qué almacén está?')
                    ->options(fn (): array => $this->almacenesParaElInicial())
                    ->required()
                    ->native(false)
                    ->visible(fn (): bool => count($this->almacenesParaElInicial()) > 1),

                Placeholder::make('como_se_cuenta')
                    ->hiddenLabel()
                    ->content(fn (): string => self::comoSeCuentaElInicial($record)),

                Repeater::make('lotes')
                    ->hiddenLabel()
                    ->addActionLabel('Otro lote')
                    ->reorderable(false)
                    ->minItems(1)
                    ->table([
                        TableColumn::make('Lote')->width('28%')->markAsRequired((bool) $record->requiere_lote),
                        TableColumn::make('Vence el')->width('24%'),
                        TableColumn::make('Se abrió el')->width('24%'),
                        TableColumn::make('Cuántas hay')->width('24%')->markAsRequired(),
                    ])
                    ->schema([
                        TextInput::make('numero')
                            ->hiddenLabel()
                            ->maxLength(60)
                            ->placeholder('Impreso en la caja')
                            ->required((bool) $record->requiere_lote)
                            ->extraInputAttributes(['style' => 'text-transform: uppercase']),

                        DatePicker::make('vence')
                            ->hiddenLabel(),

                        DatePicker::make('apertura')
                            ->hiddenLabel()
                            ->maxDate(now()),

                        TextInput::make('cantidad')
                            ->hiddenLabel()
                            ->required()
                            ->numeric()
                            ->inputMode('decimal')
                            ->step('any')
                            ->minValue(0.0001)
                            ->suffix(self::unidadDelInicial($record)),
                    ]),

                CampoMayusculas::make('nota')
                    ->label('Nota (opcional)')
                    ->maxLength(200)
                    ->placeholder('CONTEO DEL ESTANTE AL ARRANCAR'),
            ])
            ->action(function (array $data, Item $record, Action $action): void {
                if (! $this->cargarElInicial($record, $data)) {
                    $action->halt();
                }
            });
    }

    /**
     * ¿Se dibuja el botón en este renglón?
     */
    private function puedeCargarElInicial(Item $producto): bool
    {
        if (! Gate::allows('create', Ajuste::class)
            || ! $producto->mueveInventario()
            || $producto->es_controlado
            || ! ProductosDelRol::puedeManejar($producto)
            || $this->almacenesParaElInicial() === []) {
            return false;
        }

        if ($producto->tieneStockInfinito()) {
            return CargadorDeInventarioInicial::puedeQuitarleElInfinito($producto);
        }

        return ! $this->tieneAlgoQuePuedaMover($producto)
            && ! in_array((int) $producto->id, $this->conEntradasDeLaPagina(), true);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function cargarElInicial(Item $producto, array $data): bool
    {
        $opciones = $this->almacenesParaElInicial();
        $almacenId = is_numeric($data['almacen_id'] ?? null) ? (int) $data['almacen_id'] : array_key_first($opciones);
        $almacen = $almacenId !== null && array_key_exists($almacenId, $opciones)
            ? Almacen::query()->find($almacenId)
            : null;

        if (! $almacen instanceof Almacen) {
            Notification::make()->danger()->title('Elegí el almacén donde está el producto.')->send();

            return false;
        }

        $nota = is_string($data['nota'] ?? null) ? $data['nota'] : null;
        $clave = is_string($data['clave'] ?? null) ? $data['clave'] : null;
        $filas = is_array($data['lotes'] ?? null) ? $data['lotes'] : [];

        try {
            $contados = [];

            foreach ($filas as $fila) {
                if (! is_array($fila) || ! is_numeric($fila['cantidad'] ?? null)) {
                    continue;
                }

                $contados[] = new LoteContado(
                    item: $producto,
                    numero: is_string($fila['numero'] ?? null) ? $fila['numero'] : null,
                    cantidad: Decimal::de((string) $fila['cantidad']),
                    vencimiento: self::fechaDelInicial($fila['vence'] ?? null),
                    apertura: self::fechaDelInicial($fila['apertura'] ?? null),
                );
            }

            $ajuste = app(CargadorDeInventarioInicial::class)->cargar($producto, $almacen, $contados, $nota, $clave);
        } catch (SihlaException $e) {
            Notification::make()->danger()->title('No se cargó')->body($e->getMessage())->persistent()->send();

            return false;
        }

        $total = Decimal::cero();

        foreach ($contados as $contado) {
            $total = $total->sumar($contado->cantidad);
        }

        $this->olvidarLoLeido();
        $this->conEntradasDeLaPagina = null;

        Notification::make()
            ->success()
            ->title('Inventario inicial cargado')
            ->body(ItemPresentacion::sinCerosDeMas($total->redondeado(2)).' '.self::unidadDelInicial($producto)
                .' de '.$producto->nombre.' en '.$almacen->nombre.' · ajuste #'.$ajuste->id
                .'. Desde ahora cada salida descuenta de aquí.')
            ->send();

        return true;
    }

    /**
     * Los almacenes donde esta persona puede cargar: los que opera. El
     * laboratorista, solo el suyo.
     *
     * @return array<int, string>
     */
    private function almacenesParaElInicial(): array
    {
        if ($this->almacenesParaElInicial === null) {
            $this->almacenesParaElInicial = AlmacenesDelUsuario::elegibles()
                ->orderBy('nombre')
                ->pluck('nombre', 'id')
                ->mapWithKeys(fn (mixed $nombre, mixed $id): array => [(int) $id => (string) $nombre])
                ->all();
        }

        return $this->almacenesParaElInicial;
    }

    /**
     * El almacén que el modal trae elegido: el de arriba si se puede, si
     * no el primero.
     */
    private function almacenSugeridoParaElInicial(): ?int
    {
        $opciones = $this->almacenesParaElInicial();
        $arriba = $this->almacenElegido();

        return $arriba !== null && array_key_exists($arriba, $opciones) ? $arriba : array_key_first($opciones);
    }

    /**
     * @return list<int>
     */
    private function conEntradasDeLaPagina(): array
    {
        if ($this->conEntradasDeLaPagina !== null) {
            return $this->conEntradasDeLaPagina;
        }

        $registros = $this->getTableRecords();
        $lista = $registros instanceof Collection ? $registros->all() : $registros->items();
        $ids = [];

        foreach ($lista as $registro) {
            if ($registro instanceof Item && ! $registro->tieneStockInfinito()) {
                $ids[] = (int) $registro->id;
            }
        }

        $almacenes = array_keys($this->almacenesParaElInicial());

        if ($ids === [] || $almacenes === []) {
            return $this->conEntradasDeLaPagina = [];
        }

        return $this->conEntradasDeLaPagina = array_values(MovimientoKardex::query()
            ->whereIn('item_id', $ids)
            ->whereIn('almacen_id', $almacenes)
            ->where('cantidad', '>', 0)
            ->distinct()
            ->pluck('item_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * «Contá en UND: una CAJA X 50 son 50.» Sin eso, quien cuenta dos
     * cajas escribe 2 y en el estante hay 100.
     */
    private static function comoSeCuentaElInicial(Item $producto): string
    {
        $unidad = self::unidadDelInicial($producto);
        $envases = ItemPresentacion::query()
            ->where('item_id', $producto->id)
            ->vigentesEn(now())
            ->orderByDesc('unidades_por_presentacion')
            ->get();

        $partes = [];

        foreach ($envases as $envase) {
            $partes[] = 'una '.$envase->nombre.' son '
                .ItemPresentacion::sinCerosDeMas((string) $envase->unidades_por_presentacion).' '.$unidad;
        }

        return 'Contá en '.$unidad.($partes === [] ? '.' : ': '.implode('; ', $partes).'.')
            .' Si hay cajas abiertas, sumá las sueltas al total del lote.';
    }

    private static function unidadDelInicial(Item $producto): string
    {
        $unidad = $producto->unidadDispensacion;

        return $unidad instanceof Unidad ? $unidad->codigo : 'UND';
    }

    private static function fechaDelInicial(mixed $valor): ?CarbonImmutable
    {
        return is_string($valor) && $valor !== '' ? CarbonImmutable::parse($valor) : null;
    }
}
