<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RubroDeDescuento;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\FacturaException;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\ResultadoDeCorreccion;
use App\Filament\Resources\Facturas\FacturaResource;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\FacturaBorrador;
use App\Models\User;
use App\Services\AplicadorDeDescuentoDeFarmacia;
use App\Services\AplicadorDeDescuentoDeLaCuenta;
use App\Services\EmisorDeBorrador;
use App\Support\FormularioDeCorreccion;
use App\Support\NumeroDeFormulario;
use App\Support\PlazoDeBorradores;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Marcelorodrigo\FilamentBarcodeScannerField\Forms\Components\BarcodeInput;

/**
 * El borrador de factura, con la forma del modal de la cuenta (ADR-0010).
 *
 * Descuentos y buscador arriba, renglones con − y +, totales abajo. Lo tecleado vive
 * acá hasta «Guardar»: ni la cuenta ni la factura se enteran, y guardar
 * pisa lo anterior sin dejar historial.
 *
 * Los números NO se calculan en esta clase: cada cambio le pregunta a
 * `EmisorDeBorrador::calcular()`, que hace el camino entero de emitir y lo
 * deshace. Lo que se ve es lo que va a salir.
 *
 * 🔴 Sus métodos públicos se llaman desde el navegador (§9.M30): por eso
 * `hydrate()` revisa el permiso en CADA petición, y no solo al abrir.
 */
class ModalDeBorrador extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    #[Locked]
    public int $borradorId = 0;

    /**
     * Los cargos que había al abrir. Si al guardar o emitir hay otros,
     * alguien tocó la cuenta y no se factura a ciegas.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $cargosVistos = [];

    /** Hay algo cambiado sin guardar. */
    #[Locked]
    public bool $sucio = false;

    /** Ya se guardó y se está confirmando la emisión. */
    #[Locked]
    public bool $emitiendo = false;

    /**
     * Lo último que dijo el motor, listo para mostrar.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $calculo = [];

    /** @var array<string, mixed> */
    public array $datos = [];

    /** @var array<string, mixed> */
    public array $buscador = ['escaneo' => null];

    /** @var array<string, mixed> */
    public array $cierre = ['motivo' => 'SE CORRIGE CON UNA FACTURA NUEVA', 'cobrar_con' => null, 'banco' => null];

    public function mount(int $borrador): void
    {
        $registro = FacturaBorrador::query()->findOrFail($borrador);

        Gate::authorize('update', $registro);

        $this->borradorId = $registro->id;
        $this->datos = FormularioDeCorreccion::llenar($registro);

        $vistos = $this->datos['cargos_vistos'] ?? [];
        $this->cargosVistos = is_array($vistos) ? array_values(array_map('intval', $vistos)) : [];
        unset($this->datos['cargos_vistos']);

        $this->recalcular();
    }

    /**
     * El permiso, en cada petición. El plazo no se corta acá: lo dice el
     * servicio con palabras, para la pestaña que quedó abierta.
     */
    public function hydrate(): void
    {
        abort_unless($this->quien()->can('Editar:Factura'), 403);
    }

    public function formularioDelBuscador(Schema $schema): Schema
    {
        return $schema
            ->statePath('buscador')
            ->components([
                BarcodeInput::make('escaneo')
                    ->label('Escaneá el código o escribí el nombre')
                    ->live(debounce: 400)
                    ->autofocus()
                    ->placeholder('Pistola, cámara, o escribí dos letras del nombre')
                    ->extraInputAttributes([
                        'class' => 'sihla-mayusculas',
                        /* La pistola manda Enter: agrega si hay uno solo. */
                        'x-on:keydown.enter.prevent' => '$wire.entrar($event.target.value)',
                    ]),
            ]);
    }

    // ── Los renglones ─────────────────────────────────────────────────

    /** Enter en el buscador: con un solo resultado, entra. */
    public function entrar(string $texto): void
    {
        $this->buscador['escaneo'] = $texto;
        $encontrados = FormularioDeCorreccion::encontrar($texto);

        if (count($encontrados) === 1) {
            $this->agregar($encontrados[0]['id']);
        }
    }

    public function agregar(int $itemId): void
    {
        $item = FormularioDeCorreccion::item($itemId);
        $borrador = $this->borrador();

        if ($item === null || $borrador === null || $item->tipo === TipoItem::Paquete) {
            return;
        }

        $this->buscador['escaneo'] = null;
        $nuevos = $this->filas('nuevos');

        /* Escanear dos veces lo mismo son dos, no dos renglones. */
        foreach ($nuevos as $posicion => $fila) {
            if (($fila['item_id'] ?? null) === $itemId && $item->tipo !== TipoItem::Honorario) {
                $this->cambiarCantidad('nuevos', $posicion, 1);

                return;
            }
        }

        $nuevos[] = FormularioDeCorreccion::filaNueva($item, $borrador->sede_id);
        $this->datos['nuevos'] = $nuevos;
        $this->cambio();
    }

    public function sumarUno(string $lista, int $posicion): void
    {
        $this->cambiarCantidad($lista, $posicion, 1);
    }

    public function restarUno(string $lista, int $posicion): void
    {
        $this->cambiarCantidad($lista, $posicion, -1);
    }

    public function quitar(string $lista, int $posicion): void
    {
        if (! in_array($lista, ['renglones', 'nuevos'], true)) {
            return;
        }

        $filas = $this->filas($lista);
        unset($filas[$posicion]);

        $this->datos[$lista] = array_values($filas);
        $this->cambio();
    }

    /**
     * De % a L, o al revés, como en la cuenta: no convierte el número, lo
     * vacía y espera el nuevo.
     */
    public function cambiarModoDelDescuento(string $rubro, string $modo): void
    {
        $descuentos = is_array($this->datos['descuentos'] ?? null) ? $this->datos['descuentos'] : [];
        $suyo = $descuentos[$rubro] ?? null;

        if (RubroDeDescuento::tryFrom($rubro) === null
            || ! in_array($modo, ['porcentaje', 'monto'], true)
            || ! is_array($suyo)
            || ($suyo['modo'] ?? null) === $modo) {
            return;
        }

        $descuentos[$rubro] = [...$suyo, 'modo' => $modo, 'valor' => null];
        $this->datos['descuentos'] = $descuentos;
        $this->cambio();
    }

    public function updatedDatos(): void
    {
        $this->cambio();
    }

    // ── Guardar, emitir, descartar ────────────────────────────────────

    public function guardar(): void
    {
        $falta = $this->guardarLoTecleado();

        if ($falta === false) {
            return;
        }

        if ($falta === null) {
            Notification::make()->success()->title('Borrador guardado')
                ->body('Total: L '.self::cifra($this->calculo['total'] ?? null))->send();
        } else {
            Notification::make()->warning()->title('Guardado. Para emitirlo falta algo')->body($falta)->persistent()->send();
        }

        $this->dispatch('borrador-cerrado');
    }

    /** Guarda lo que se ve y pasa a confirmar: se emite lo que está en pantalla. */
    public function prepararLaEmision(): void
    {
        $falta = $this->guardarLoTecleado();

        if ($falta === false) {
            return;
        }

        if ($falta !== null) {
            $this->avisarQueNo('Todavía no se puede emitir', $falta);

            return;
        }

        $this->emitiendo = true;
    }

    public function volver(): void
    {
        $this->emitiendo = false;
    }

    public function emitir(): void
    {
        $borrador = $this->borrador();

        if (! $this->emitiendo || $borrador === null) {
            return;
        }

        $saldo = $this->calculo['saldo'] ?? null;

        try {
            $resultado = app(EmisorDeBorrador::class)->emitir(
                borrador: $borrador,
                quien: $this->autorizadoAEmitir($borrador),
                motivo: self::texto($this->cierre['motivo'] ?? null),
                cobrarCon: FormaDePago::tryFrom(self::texto($this->cierre['cobrar_con'] ?? null)),
                banco: self::texto($this->cierre['banco'] ?? null) ?: null,
                loQueSeDijo: is_string($saldo) && is_numeric($saldo) ? Decimal::de($saldo) : null,
            );
        } catch (SihlaException $e) {
            $this->avisarQueNo('No se emitió la factura', $e->getMessage());
            $this->recalcular();

            return;
        }

        $this->avisarQueSalio($resultado);

        /* Emitir abre el papel, como desde la cuenta (Mauricio, 11-oct-2026). */
        $this->redirect(FacturaResource::getUrl('index', [
            'tableAction'       => 'imprimir',
            'tableActionRecord' => $resultado->factura?->getKey(),
        ]));
    }

    public function descartar(): void
    {
        $borrador = $this->borrador();

        if ($borrador !== null) {
            Gate::authorize('delete', $borrador);

            app(EmisorDeBorrador::class)->descartar($borrador);
        }

        $this->dispatch('borrador-cerrado');
    }

    // ── La vista ──────────────────────────────────────────────────────

    public function render(): View
    {
        $borrador = $this->borrador();
        $factura = $this->anterior($borrador);
        $convenio = $borrador?->cuenta->convenio;
        $corregida = $borrador?->factura_id === null ? null : $borrador->factura;
        $original = $corregida instanceof Factura ? $corregida->fecha_original ?? $corregida->emitida_en : null;
        $escrito = self::texto($this->buscador['escaneo'] ?? null);
        $encontrados = FormularioDeCorreccion::encontrar($escrito);

        return view('livewire.modal-de-borrador', [
            'borrador'      => $borrador,
            'anterior'      => $factura,
            'escrito'       => $escrito,
            'encontrados'   => $encontrados,
            'hayMas'        => count($encontrados) >= FormularioDeCorreccion::cuantosSeVen(),
            'paquetes'      => $borrador === null ? [] : FormularioDeCorreccion::paquetes($borrador),
            'opciones'      => $borrador === null ? [] : $this->opcionesDeLosNuevos($borrador),
            'losDescuentos' => $borrador === null ? [] : $this->losDescuentos($borrador->cuenta),
            'delSeguro'     => $convenio?->tipo->facturaANombreDelSeguro() === true,
            'pagador'       => $convenio?->tipo->pagaUnTercero() === true ? $convenio->nombre : null,
            'documentos'    => self::documentos(),
            'hoy'           => now()->format('d/m/Y'),
            'original'      => $original?->format('d/m/Y · H:i'),
            'formasDePago'  => FormaDePago::paraSelector(),
            'bancos'        => FormularioDeCorreccion::bancos(),
            'cifra'         => self::cifra(...),
            'puedeEmitir'   => $borrador !== null && Gate::allows('emitir', $borrador),
        ]);
    }

    /**
     * Lo que pide la sección «Descuentos» de la cuenta, que es la que se
     * muestra: lo escrito sale del borrador y lo «aplicado», del motor.
     *
     * @return array<string, mixed>
     */
    private function losDescuentos(Cuenta $cuenta): array
    {
        $enFarmacia = app(AplicadorDeDescuentoDeFarmacia::class);
        $aplicados = is_array($this->calculo['aplicados'] ?? null) ? $this->calculo['aplicados'] : [];
        $maximos = is_array($this->calculo['maximos'] ?? null) ? $this->calculo['maximos'] : [];
        $puedeHonorarios = $this->quien()->can('DescontarHonorarios:Cuenta');

        $datos = [
            'cuenta'    => (clone $cuenta)->forceFill(['descuento_hospital' => $aplicados['farmacia'] ?? null]),
            'puede'     => true,
            'tope'      => $enFarmacia->tope($cuenta)->por('100')->redondeado(2),
            'ayuda'     => $enFarmacia->ayuda($cuenta),
            'descuento' => $this->delDescuento('farmacia', 'valor'),
            'motivo'    => $this->delDescuento('farmacia', 'motivo'),
            'atados'    => [],
        ];

        foreach (FormularioDeCorreccion::DESCUENTOS as $cual) {
            $datos['atados'][$cual] = "datos.descuentos.{$cual}.valor";
            $datos['atados']['motivo_'.$cual] = "datos.descuentos.{$cual}.motivo";
        }

        foreach (RubroDeDescuento::cases() as $rubro) {
            $datos[$rubro->value] = [
                ...app(AplicadorDeDescuentoDeLaCuenta::class)->ayudaDe($rubro),
                'valor'    => $this->delDescuento($rubro->value, 'valor'),
                'modo'     => $this->delDescuento($rubro->value, 'modo') ?? 'porcentaje',
                'motivo'   => $this->delDescuento($rubro->value, 'motivo'),
                'maximo'   => $maximos[$rubro->value] ?? null,
                'puede'    => $rubro !== RubroDeDescuento::Honorarios || $puedeHonorarios,
                'aplicado' => $aplicados[$rubro->value] ?? null,
            ];
        }

        return $datos;
    }

    private function delDescuento(string $cual, string $que): ?string
    {
        $descuentos = $this->datos['descuentos'] ?? null;
        $suyo = is_array($descuentos) ? ($descuentos[$cual] ?? null) : null;
        $valor = is_array($suyo) ? ($suyo[$que] ?? null) : null;

        return is_scalar($valor) ? (string) $valor : null;
    }

    /**
     * Lo que se elige en cada renglón nuevo, y lo que le falta.
     *
     * @return array<int, array{formas: array<string, string>, estantes: array<int, string>, medicos: array<int, string>, falta: string|null}>
     */
    private function opcionesDeLosNuevos(FacturaBorrador $borrador): array
    {
        $opciones = [];
        $medicos = null;

        foreach ($this->filas('nuevos') as $posicion => $fila) {
            $item = FormularioDeCorreccion::item($fila['item_id'] ?? null);

            $opciones[$posicion] = [
                'formas'   => FormularioDeCorreccion::formas($item),
                'estantes' => FormularioDeCorreccion::estantes($item, $borrador->sede_id),
                'medicos'  => FormularioDeCorreccion::pideMedico($item) ? $medicos ??= FormularioDeCorreccion::medicos() : [],
                'falta'    => FormularioDeCorreccion::loQueLeFalta($borrador, $fila),
            ];
        }

        return $opciones;
    }

    // ── Por dentro ────────────────────────────────────────────────────

    private function cambio(): void
    {
        $this->sucio = true;

        /* Lo que se confirmaba ya no es lo que está en pantalla. */
        $this->emitiendo = false;

        $this->recalcular();
    }

    /**
     * Le pregunta al motor cómo va a salir. Un renglón nuevo al que le
     * falta elegir algo no suma todavía, y se dice cuál es.
     */
    private function recalcular(): void
    {
        $this->calculo = [];
        $borrador = $this->borrador();

        if ($borrador === null) {
            return;
        }

        $datos = $this->conLosCargos();
        $posiciones = [];
        $listos = [];
        $aviso = null;

        foreach ($this->filas('nuevos') as $posicion => $fila) {
            $falta = FormularioDeCorreccion::loQueLeFalta($borrador, $fila);

            if ($falta === null) {
                $posiciones[] = $posicion;
                $listos[] = $fila;
            } else {
                $aviso ??= self::texto($fila['descripcion'] ?? null).': '.$falta.'. Todavía no suma.';
            }
        }

        $datos['nuevos'] = $listos;

        try {
            $resultado = app(EmisorDeBorrador::class)->calcular($borrador, $datos, $this->quien());
        } catch (SihlaException $e) {
            $this->calculo = ['aviso' => $e->getMessage()];

            return;
        }

        $renglones = [];

        foreach ($resultado->renglones as $llave => $renglon) {
            $clave = str_starts_with($llave, 'n') ? 'n'.$posiciones[(int) substr($llave, 1)] : $llave;

            $renglones[$clave] = [
                'cantidad'   => self::corta($renglon->cantidad),
                'precio'     => $renglon->precioUnitario,
                'descuento'  => $renglon->descuento->redondeado(2),
                'porcentaje' => $renglon->porcentajeDeDescuento(),
                'total'      => $renglon->total->redondeado(2),
                'nocubre'    => $renglon->noLoCubreElSeguro(),
                'regimen'    => $renglon->regimenQueSeDice(),
            ];
        }

        $sumas = $resultado->sumas;
        $cero = Decimal::cero();

        $this->calculo = [
            'aviso'      => $aviso ?? $resultado->falta,
            'bruto'      => ($sumas['bruto'] ?? $cero)->redondeado(2),
            'descuentos' => ($sumas['descuento_legal'] ?? $cero)->sumar($sumas['descuento_comercial'] ?? $cero)->redondeado(2),
            'exento'     => ($sumas['exento'] ?? $cero)->sumar($sumas['exonerado'] ?? $cero)->redondeado(2),
            'gravado'    => ($sumas['gravado'] ?? $cero)->redondeado(2),
            'isv'        => ($sumas['isv'] ?? $cero)->redondeado(2),
            'total'      => $resultado->total->redondeado(2),
            'seguro'     => $resultado->aCargoDelSeguro->redondeado(2),
            'saldo'      => $resultado->saldoDelPaciente->redondeado(2),
            'cobrar'     => $resultado->faltaCobrar(),
            'devolver'   => $resultado->hayQueDevolver()?->redondeado(2),
            'renglones'  => $renglones,
            'aplicados'  => $resultado->descuentos,
            'maximos'    => $resultado->maximos,
        ];
    }

    /**
     * @return string|false|null lo que falta para emitir; nulo si nada, falso si no se guardó
     */
    private function guardarLoTecleado(): string|false|null
    {
        try {
            $falta = app(EmisorDeBorrador::class)->guardar(
                $this->borrador() ?? throw FacturaException::eseBorradorYaNoEsta(),
                $this->conLosCargos(),
                $this->quien(),
            );
        } catch (SihlaException $e) {
            $this->avisarQueNo('No se guardó', $e->getMessage());

            return false;
        }

        $this->sucio = false;
        $this->recalcular();

        return $falta;
    }

    private function cambiarCantidad(string $lista, int $posicion, int $paso): void
    {
        if (! in_array($lista, ['renglones', 'nuevos'], true)) {
            return;
        }

        $actual = NumeroDeFormulario::aDecimal($this->filas($lista)[$posicion]['cantidad'] ?? null);

        if (! $actual instanceof Decimal) {
            return;
        }

        $queda = $actual->sumar((string) $paso);

        /* El último no se resta: para eso está la ✕. */
        if (! $queda->mayorQue('0')) {
            return;
        }

        $this->escribir($lista, $posicion, 'cantidad', self::corta($queda));
        $this->cambio();
    }

    private function escribir(string $lista, int $posicion, string $campo, string $valor): void
    {
        $filas = $this->filas($lista);

        if (isset($filas[$posicion])) {
            $filas[$posicion][$campo] = $valor;
            $this->datos[$lista] = $filas;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function filas(string $lista): array
    {
        $filas = $this->datos[$lista] ?? null;

        return is_array($filas) ? array_filter($filas, 'is_array') : [];
    }

    /**
     * Los cargos vistos salen de la página y no del formulario: el
     * navegador no los toca.
     *
     * @return array<string, mixed>
     */
    private function conLosCargos(): array
    {
        return [...$this->datos, 'cargos_vistos' => $this->cargosVistos];
    }

    private function borrador(): ?FacturaBorrador
    {
        return FacturaBorrador::query()->with(['cuenta.convenio', 'factura'])->find($this->borradorId);
    }

    private function anterior(?FacturaBorrador $borrador): ?Factura
    {
        $factura = $borrador?->factura_id === null ? null : $borrador->factura;

        return $factura instanceof Factura && $factura->estaViva() ? $factura : null;
    }

    private function autorizadoAEmitir(FacturaBorrador $borrador): User
    {
        PlazoDeBorradores::exigir();
        Gate::authorize('emitir', $borrador);

        return $this->quien();
    }

    private function quien(): User
    {
        $usuario = auth()->user();

        abort_unless($usuario instanceof User, 403);

        return $usuario;
    }

    private function avisarQueNo(string $titulo, string $porQue): void
    {
        Notification::make()->danger()->title($titulo)->body($porQue)->persistent()->send();
    }

    private function avisarQueSalio(ResultadoDeCorreccion $resultado): void
    {
        $sobra = $resultado->hayQueDevolver();

        Notification::make()
            ->success()
            ->title('Factura '.$resultado->factura?->numero)
            ->body('L '.self::cifra($resultado->total->redondeado(2)).'.'.($sobra === null
                ? ''
                : ' Al paciente le quedan L '.self::cifra($sobra->redondeado(2)).' a favor: hay que devolvérselos.'))
            ->persistent()
            ->send();
    }

    private static function cifra(mixed $monto): string
    {
        return is_numeric($monto) ? number_format((float) $monto, 2) : '—';
    }

    private static function texto(mixed $valor): string
    {
        return is_string($valor) ? trim($valor) : '';
    }

    private static function corta(Decimal $numero): string
    {
        return rtrim(rtrim($numero->redondeado(4), '0'), '.');
    }

    /**
     * @return array<string, string>
     */
    private static function documentos(): array
    {
        $tipos = [];

        foreach (ClienteDeFactura::tiposAceptados() as $tipo) {
            $tipos[$tipo->value] = $tipo->etiqueta();
        }

        return $tipos;
    }
}
