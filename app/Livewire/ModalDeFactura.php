<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\RubroDeDescuento;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\ResultadoDeCorreccion;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\User;
use App\Services\AplicadorDeDescuentoDeFarmacia;
use App\Services\AplicadorDeDescuentoDeLaCuenta;
use App\Services\CalculadoraDeCobertura;
use App\Services\EditorDeFactura;
use App\Support\FormularioDeCorreccion;
use App\Support\NumeroDeFormulario;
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
 * Editar una factura de seguro, con la forma del modal de la cuenta
 * (ADR-0010).
 *
 * Descuentos y buscador arriba, renglones con − y +, totales abajo. Lo
 * tecleado vive acá hasta «Guardar»; al guardar cambia la MISMA factura,
 * con su número, su CAI y su fecha.
 *
 * Los números NO se calculan en esta clase: cada cambio le pregunta a
 * `EditorDeFactura::calcular()`, que hace el camino entero de guardar y lo
 * deshace. Lo que se ve es lo que va a quedar.
 *
 * 🔴 Sus métodos públicos se llaman desde el navegador (§9.M30): por eso
 * `hydrate()` revisa el permiso en CADA petición, y no solo al abrir.
 */
class ModalDeFactura extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    #[Locked]
    public int $facturaId = 0;

    /**
     * Los cargos que había al abrir. Si al guardar hay otros,
     * alguien más la editó y no se le pisa a ciegas.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $cargosVistos = [];

    /** Hay algo cambiado sin guardar. */
    #[Locked]
    public bool $sucio = false;

    /**
     * Lo último que dijo el motor, listo para mostrar.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $calculo = [];

    /** @var array<string, mixed> */
    public array $datos = [];

    /**
     * Lo que pone el seguro, como se ve y se escribe. Siempre trae el
     * número de verdad: con uno de fondo no había nada que borrar
     * (Mauricio, 24-dic-2026). A `datos.cubre_el_seguro` pasa solo lo que
     * se escribe a mano; mientras nadie lo toque, lo calcula el motor.
     */
    public mixed $seguro = null;

    /** @var array<string, mixed> */
    public array $buscador = ['escaneo' => null];

    /**
     * Con qué paga el paciente. En efectivo, como al emitir desde la cuenta.
     *
     * @var array<string, mixed>
     */
    public array $cierre = ['cobrar_con' => FormaDePago::Efectivo->value, 'banco' => null];

    public function mount(int $factura): void
    {
        $registro = Factura::query()->with(['cuenta', 'convenio'])->findOrFail($factura);

        Gate::authorize('editar', $registro);

        $this->facturaId = $registro->id;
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

        if ($item === null || $item->tipo === TipoItem::Paquete) {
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

        $nuevos[] = FormularioDeCorreccion::filaNueva($item, $this->factura()->sede_id);
        $this->datos['nuevos'] = $nuevos;
        $this->cambio();
    }

    /**
     * Quién paga ese renglón. Nace según el convenio —lo que el seguro no
     * cubre, del paciente— y acá se cambia (Mauricio, 23-dic-2026).
     *
     * Pasarlo al seguro sube lo que pone el seguro, también si había
     * autorizado solo una parte o si el monto se escribió a mano.
     */
    public function quienLoPaga(string $lista, int $posicion, bool $elSeguro): void
    {
        $antes = in_array($lista, ['renglones', 'nuevos'], true) ? $this->loCalculadoDe($lista, $posicion) : [];

        if ($antes === [] || ($antes['nocubre'] ?? false) !== $elSeguro) {
            return;
        }

        $ponia = $this->loQuePoneElSeguro();
        $this->escribir($lista, $posicion, 'lo_cubre', $elSeguro);
        $this->cambio();

        /* Ida y vuelta deja el mismo número: lo que sube al pasarlo es lo que baja al devolverlo. */
        $total = NumeroDeFormulario::aDecimal($this->loCalculadoDe($lista, $posicion)['total'] ?? null) ?? Decimal::cero();
        $debePoner = $elSeguro ? $ponia->sumar($total) : $ponia->restar($total);
        $escrito = ($this->datos['cubre_el_seguro'] ?? null) !== null;

        if ($escrito || ($elSeguro && $debePoner->mayorQue($this->loQuePoneElSeguro()))) {
            $this->datos['cubre_el_seguro'] = $debePoner->esNegativo() ? '0.00' : $debePoner->redondeado(2);
            $this->cambio();
        }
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

    /**
     * Lo que se escribe manda. Si es más de lo que el seguro cubría, los
     * renglones que hagan falta pasan a «Seguro», de arriba para abajo,
     * hasta donde alcance (Mauricio, 23-dic-2026: «se puede editar a que
     * lo pague todo el seguro»). Vacío, vuelve a lo calculado.
     */
    public function updatedSeguro(): void
    {
        /* «1,822.20», como se lee en la pantalla: acá la coma es de miles. */
        $conMiles = is_string($this->seguro) && preg_match('/^\s*\d{1,3}(,\d{3})+(\.\d*)?\s*$/', $this->seguro) === 1;
        $escrito = NumeroDeFormulario::aDecimal($conMiles ? str_replace(',', '', $this->seguro) : $this->seguro);

        $this->datos['cubre_el_seguro'] = $escrito instanceof Decimal && ! $escrito->esNegativo()
            ? $escrito->redondeado(2)
            : null;

        $this->cambio();

        if ($escrito instanceof Decimal && ($this->calculo['recortado'] ?? false) === true) {
            $this->pasarAlSeguro($escrito->restar($this->loQuePoneElSeguro()));
        }
    }

    private function pasarAlSeguro(Decimal $faltan): void
    {
        foreach (['renglones', 'nuevos'] as $lista) {
            foreach (array_keys($this->filas($lista)) as $posicion) {
                $calculado = $this->loCalculadoDe($lista, $posicion);

                if (! $faltan->mayorQue('0') || ($calculado['nocubre'] ?? false) !== true) {
                    continue;
                }

                $this->escribir($lista, $posicion, 'lo_cubre', true);
                $faltan = $faltan->restar(NumeroDeFormulario::aDecimal($calculado['total'] ?? null) ?? Decimal::cero());
            }
        }

        $this->cambio();
    }

    private function loQuePoneElSeguro(): Decimal
    {
        return NumeroDeFormulario::aDecimal($this->calculo['seguro'] ?? null) ?? Decimal::cero();
    }

    /**
     * @return array<string, mixed>
     */
    private function loCalculadoDe(string $lista, int $posicion): array
    {
        $cargo = $this->filas($lista)[$posicion]['cargo_id'] ?? null;
        $clave = $lista === 'nuevos' ? 'n'.$posicion : 'c'.(is_numeric($cargo) ? (int) $cargo : '');
        $renglones = $this->calculo['renglones'] ?? null;
        $suyo = is_array($renglones) ? ($renglones[$clave] ?? null) : null;

        return is_array($suyo) ? $suyo : [];
    }

    // ── Guardar ───────────────────────────────────────────────────────

    /**
     * Cambia la factura y cierra. Si al paciente le queda algo por pagar,
     * el botón ya lo dijo y acá se cobra (§9.M14).
     */
    public function guardar(): void
    {
        $saldo = $this->calculo['saldo'] ?? null;

        try {
            $resultado = app(EditorDeFactura::class)->editar(
                factura: $this->factura(),
                datos: $this->conLosCargos(),
                quien: $this->quien(),
                cobrarCon: FormaDePago::tryFrom(self::texto($this->cierre['cobrar_con'] ?? null)),
                banco: self::texto($this->cierre['banco'] ?? null) ?: null,
                loQueSeDijo: is_string($saldo) && is_numeric($saldo) ? Decimal::de($saldo) : null,
            );
        } catch (SihlaException $e) {
            Notification::make()->danger()->title('No se guardó')->body($e->getMessage())->persistent()->send();
            $this->recalcular();

            return;
        }

        $this->avisarQueQuedo($resultado);
        $this->dispatch('factura-guardada');
    }

    // ── La vista ──────────────────────────────────────────────────────

    public function render(): View
    {
        $factura = $this->factura();
        $convenio = $factura->cuenta->convenio;
        $escrito = self::texto($this->buscador['escaneo'] ?? null);
        $encontrados = FormularioDeCorreccion::encontrar($escrito);

        return view('livewire.modal-de-factura', [
            'factura'     => $factura,
            'escrito'     => $escrito,
            'encontrados' => $encontrados,
            'noCubre'     => $convenio === null ? [] : app(CalculadoraDeCobertura::class)->cualesNoCubre(
                $convenio,
                array_column($encontrados, 'id'),
                $factura->emitida_en,
                $factura->sede_id,
            ),
            'hayMas'        => count($encontrados) >= FormularioDeCorreccion::cuantosSeVen(),
            'paquetes'      => FormularioDeCorreccion::paquetes($factura),
            'opciones'      => $this->opcionesDeLosNuevos($factura),
            'losDescuentos' => $this->losDescuentos($factura->cuenta),
            'delSeguro'     => $convenio?->tipo->facturaANombreDelSeguro() === true,
            'pagador'       => $convenio?->tipo->pagaUnTercero() === true ? $convenio->nombre : null,
            'documentos'    => self::documentos(),
            'formasDePago'  => FormaDePago::cases(),
            'bancos'        => FormularioDeCorreccion::bancos(),
            'cifra'         => self::cifra(...),
        ]);
    }

    /**
     * Lo que pide la sección «Descuentos» de la cuenta, que es la que se
     * muestra: lo escrito sale del formulario y lo «aplicado», del motor.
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
            'deLey'     => is_array($this->calculo['de_ley'] ?? null) ? $this->calculo['de_ley'] : [],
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
    private function opcionesDeLosNuevos(Factura $factura): array
    {
        $opciones = [];
        $medicos = null;

        foreach ($this->filas('nuevos') as $posicion => $fila) {
            $item = FormularioDeCorreccion::item($fila['item_id'] ?? null);

            $opciones[$posicion] = [
                'formas'   => FormularioDeCorreccion::formas($item),
                'estantes' => FormularioDeCorreccion::estantes($item, $factura->sede_id),
                'medicos'  => FormularioDeCorreccion::pideMedico($item) ? $medicos ??= FormularioDeCorreccion::medicos() : [],
                'falta'    => FormularioDeCorreccion::loQueLeFalta($factura, $fila),
            ];
        }

        return $opciones;
    }

    // ── Por dentro ────────────────────────────────────────────────────

    private function cambio(): void
    {
        $this->sucio = true;
        $this->recalcular();
    }

    /**
     * Le pregunta al motor cómo va a salir. Un renglón nuevo al que le
     * falta elegir algo no suma todavía, y se dice cuál es.
     */
    private function recalcular(): void
    {
        $this->calculo = [];
        $factura = $this->factura();
        $datos = $this->conLosCargos();
        $posiciones = [];
        $listos = [];
        $aviso = null;

        foreach ($this->filas('nuevos') as $posicion => $fila) {
            $falta = FormularioDeCorreccion::loQueLeFalta($factura, $fila);

            if ($falta === null) {
                $posiciones[] = $posicion;
                $listos[] = $fila;
            } else {
                $aviso ??= self::texto($fila['descripcion'] ?? null).': '.$falta.'. Todavía no suma.';
            }
        }

        $datos['nuevos'] = $listos;

        try {
            $resultado = app(EditorDeFactura::class)->calcular($factura, $datos, $this->quien());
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
            'recortado'  => NumeroDeFormulario::aDecimal($this->datos['cubre_el_seguro'] ?? null)?->mayorQue($resultado->aCargoDelSeguro) === true,
            'saldo'      => $resultado->saldoDelPaciente->redondeado(2),
            'no_cubre'   => ($resultado->noLoCubre ?? $cero)->redondeado(2),
            'ya_pago'    => ($resultado->yaPago ?? $cero)->redondeado(2),
            'cobrar'     => $resultado->faltaCobrar(),
            'devolver'   => $resultado->hayQueDevolver()?->redondeado(2),
            'renglones'  => $renglones,
            'aplicados'  => $resultado->descuentos,
            'de_ley'     => $resultado->deLey,
            'maximos'    => $resultado->maximos,
        ];

        $this->seguro = $this->calculo['seguro'];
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

    private function escribir(string $lista, int $posicion, string $campo, string|bool $valor): void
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

    private function factura(): Factura
    {
        return Factura::query()->with(['cuenta.convenio', 'convenio'])->findOrFail($this->facturaId);
    }

    private function quien(): User
    {
        $usuario = auth()->user();

        abort_unless($usuario instanceof User, 403);

        return $usuario;
    }

    private function avisarQueQuedo(ResultadoDeCorreccion $resultado): void
    {
        $sobra = $resultado->hayQueDevolver();

        Notification::make()
            ->success()
            ->title('Factura '.$resultado->factura?->numero.' guardada')
            ->body('Total: L '.self::cifra($resultado->total->redondeado(2)).'.'.($sobra === null
                ? ''
                : ' Al paciente le quedan L '.self::cifra($sobra->redondeado(2)).' a favor: hay que devolvérselos.'))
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
