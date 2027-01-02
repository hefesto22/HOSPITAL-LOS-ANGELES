{{--
    El modal de facturar (Mauricio, 1-ene-2027).

    A la izquierda el papel, como va a salir: ahí mismo se cambia el
    cliente, la póliza, la nota y si la cirugía va detallada. A la derecha
    solo lo que hay que tocar para cobrar.

      · Efectivo, tarjeta, transferencia o mixto, a un toque. En el mixto se
        escribe una parte y la otra se calcula sola.
      · La transferencia pide banco y número de referencia. Si esa
        referencia ya se usó, avisa y deja seguir.
      · El botón dice qué falta y lleva el cursor ahí.
      · 🔴 Después de «Cobrar y emitir» sale «No facturés hasta recibir el
        pago»: la tarjeta a veces no pasa, y una factura emitida ya gastó su
        número. Si no pasó, se cambia la forma de pago sin haber emitido.

    Los números los calcula la página (`CuentasAbiertas`), en vivo con lo
    que autorizó el seguro. Lo del cobro —formas, montos, vuelto— vive en el
    navegador y viaja al emitir; el servidor lo vuelve a exigir al centavo.

    ⚠️ El `x-data` no lleva nada que cambie mientras se escribe: si cambia,
    Alpine lo arma de nuevo y se pierde lo elegido. Lo que falta cobrar
    entra por el renglón con llave de abajo.
    ⚠️ Recién salida la confirmación, el botón espera medio segundo: un
    doble clic en «Cobrar y emitir» la aceptaría sin haberla leído.
    ⚠️ El `Enter` no manda el formulario: se saltaría la confirmación.
    ⚠️ Estilos propios: el CSS del panel viene precompilado (§9.A7).
--}}
<div
    class="fct"
    x-data="{
        ruta: {{ \Illuminate\Support\Js::from($ruta) }},
        fijos: {{ \Illuminate\Support\Js::from($bancosFijos) }},
        conSeguro: {{ \Illuminate\Support\Js::from($seguro !== null) }},
        exigeDocumento: {{ \Illuminate\Support\Js::from($exigeDocumento) }},
        propuestoConDocumento: {{ \Illuminate\Support\Js::from($cliente['documento'] !== null) }},
        falta: 0,
        paso: 'cobro',
        modo: 'efectivo',
        mezcla: ['efectivo', 'tarjeta'],
        montos: {},
        banco: '',
        referencia: '',
        recibe: '',
        vistos: {},
        entrega: false,
        enviando: false,
        leyendo: false,

        dato(campo) { return this.$wire.get(this.ruta + '.' + campo) },
        poner(campo, valor, vivo = false) { return this.$wire.set(this.ruta + '.' + campo, valor, vivo) },
        centavos(valor) { const n = parseFloat(String(valor ?? '').replace(/,/g, '')); return isFinite(n) ? Math.round(n * 100) : 0 },
        lempiras(centavos) { return 'L ' + (centavos / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) },

        formas() { return this.modo === 'mixto' ? this.mezcla : [this.modo] },
        tiene(forma) { return this.falta > 0 && this.formas().includes(forma) },
        puesto() { return this.formas().find((forma) => String(this.montos[forma] ?? '').trim() !== '') },

        parte(forma) {
            const formas = this.formas();
            if (formas.length === 1) return this.falta;
            if (formas.length === 2) {
                const puesto = this.puesto();
                if (! puesto) return 0;
                return forma === puesto ? this.centavos(this.montos[puesto]) : this.falta - this.centavos(this.montos[puesto]);
            }
            return forma === 'efectivo'
                ? this.falta - this.centavos(this.montos.tarjeta) - this.centavos(this.montos.transferencia)
                : this.centavos(this.montos[forma]);
        },
        valor(forma) {
            if (String(this.montos[forma] ?? '') !== '') return this.montos[forma];
            const parte = this.puesto() ? this.parte(forma) : 0;
            return parte > 0 && (this.formas().length === 2 || forma === 'efectivo') ? (parte / 100).toFixed(2) : '';
        },
        escribir(forma, valor) {
            this.montos = this.formas().length === 2 ? { [forma]: valor } : { ...this.montos, [forma]: valor };
            this.recibe = '';
        },
        elegir(modo) { this.modo = modo; this.montos = {}; this.recibe = '' },
        mezclar(formas) { this.modo = 'mixto'; this.mezcla = formas; this.montos = {}; this.recibe = '' },
        mezclado(formas) { return this.modo === 'mixto' && formas.length === this.mezcla.length && formas.every((forma) => this.mezcla.includes(forma)) },

        elegirBanco(banco) { this.banco = banco; this.avisar(); this.ir('referencia') },
        avisar() { if (this.banco && this.referencia.trim()) this.poner('medios', this.medios(), true) },

        billetes() {
            const efectivo = this.parte('efectivo');
            if (efectivo <= 0) return [];
            return [...new Set([10000, 50000, 100000].map((billete) => Math.ceil(efectivo / billete) * billete))]
                .filter((monto) => monto > efectivo).slice(0, 3);
        },
        vuelto() { return this.centavos(this.recibe) - this.parte('efectivo') },
        otroMonto() { const r = this.centavos(this.recibe); return r && r !== this.parte('efectivo') && ! this.billetes().includes(r) ? this.recibe : '' },

        queFalta() {
            const vacio = (valor) => String(valor ?? '').trim() === '';
            if (this.conSeguro && vacio(this.dato(this.dato('forma_autorizacion') === 'monto' ? 'monto_autorizado' : 'cobertura_autorizada'))) {
                return ['Escribí cuánto cubre el seguro', 'cubre'];
            }
            if (this.dato('otro_cliente') && vacio(this.dato('cliente_nombre'))) return ['Falta el nombre del cliente', 'cliente'];
            if (this.exigeDocumento && (this.dato('otro_cliente') ? vacio(this.dato('cliente_documento')) : ! this.propuestoConDocumento)) {
                return ['Falta el RTN o la identidad del cliente', 'documento'];
            }
            if (this.falta <= 0) return null;
            const formas = this.formas();
            if (formas.length > 1 && ! this.puesto()) {
                const cual = formas.length === 2 ? formas[0] : 'tarjeta';
                return ['Escribí cuánto va en ' + cual, cual];
            }
            if (formas.some((forma) => this.parte(forma) <= 0)) return ['Revisá los montos: tienen que sumar ' + this.lempiras(this.falta), this.puesto()];
            if (this.tiene('transferencia') && ! this.banco) return ['Elegí el banco', 'banco'];
            if (this.tiene('transferencia') && vacio(this.referencia)) return ['Falta el número de referencia', 'referencia'];
            if (this.tiene('efectivo') && this.centavos(this.recibe) > 0 && this.vuelto() < 0) return ['Faltan ' + this.lempiras(-this.vuelto()) + ' en efectivo', 'recibe'];
            return null;
        },
        ir(campo) {
            if (campo === 'documento' && ! this.dato('otro_cliente')) this.poner('otro_cliente', true);
            const poner = () => this.$root.querySelector('[data-campo=' + campo + ']')?.focus();
            poner();
            this.$nextTick(poner);
        },

        medios() {
            if (this.falta <= 0) return [];
            return this.formas().map((forma) => ({
                forma: forma,
                monto: (this.parte(forma) / 100).toFixed(2),
                banco: forma === 'transferencia' ? this.banco : null,
                referencia: forma === 'transferencia' ? this.referencia : null,
            }));
        },

        cobrar() {
            const falta = this.queFalta();
            if (falta) { this.ir(falta[1]); return }
            if (this.falta > 0) {
                this.vistos = {};
                this.paso = 'confirmar';
                this.leyendo = true;
                setTimeout(() => this.leyendo = false, 600);
                return;
            }
            this.emitir();
        },
        listo() { return this.formas().length === 1 || this.formas().every((forma) => this.vistos[forma]) },
        noPaso() {
            if (this.tiene('tarjeta')) this.elegir('efectivo');
            this.paso = 'cobro';
        },
        async emitir() {
            if (this.enviando) return;
            this.enviando = true;
            try {
                this.poner('medios', this.medios());
                await this.$wire.callMountedAction();
            } finally {
                this.enviando = false;
                this.paso = 'cobro';
            }
        },
    }"
    x-on:keydown.enter="if ($event.target.tagName === 'INPUT') { $event.preventDefault(); $event.target.blur() }"
>
    {{-- Cuando cambia lo que autorizó el seguro, cambia lo que se cobra: la llave nueva vuelve a crear este renglón y lo avisa. --}}
    <span hidden wire:key="fct-falta-{{ $faltaCentavos }}" x-init="falta = {{ $faltaCentavos }}"></span>

    @if ($errors->any())
        <p class="fct-error" role="alert">{{ $errors->first() }}</p>
    @endif

    <div class="fct-cuerpo">
        {{-- ── El papel ──────────────────────────────────────────────── --}}
        <section class="fct-papel" aria-label="Así sale la factura">
            <header class="fct-membrete">
                @if ($logo)
                    <img src="{{ $logo }}" alt="{{ $hospital }}">
                @else
                    <strong>{{ $hospital }}</strong>
                @endif
                <span>Factura</span>
            </header>

            <div class="fct-cliente" x-show="! dato('otro_cliente')">
                <div>
                    <small>Cliente</small>
                    <strong>{{ $cliente['nombre'] }}</strong>
                    @if ($cliente['documento'])
                        <span class="fct-num">{{ $cliente['documento'] }}</span>
                    @endif
                    @if ($cliente['falta'])
                        <span class="fct-rojo">{{ $cliente['falta'] }}</span>
                    @endif
                </div>
                @if ($puedeCambiarCliente)
                    <button type="button" class="fct-pildora" x-on:click="poner('otro_cliente', true); ir('cliente')">A nombre de alguien</button>
                @endif
            </div>

            @if ($puedeCambiarCliente)
                <div class="fct-otro" x-show="dato('otro_cliente')" x-cloak>
                    <div class="fct-entre">
                        <small>Cliente</small>
                        <button type="button" class="fct-enlace" x-on:click="poner('otro_cliente', false)">Dejarlo como estaba</button>
                    </div>
                    <input type="text" data-campo="cliente" class="fct-hoja fct-may" maxlength="200" wire:model="{{ $ruta }}.cliente_nombre" placeholder="NOMBRE O EMPRESA" aria-label="Nombre del cliente">
                    <div class="fct-dos">
                        <select class="fct-hoja" wire:model="{{ $ruta }}.cliente_documento_tipo" aria-label="Documento">
                            <option value="">Documento</option>
                            @foreach ($tiposDeDocumento as $valor => $nombre)
                                <option value="{{ $valor }}">{{ $nombre }}</option>
                            @endforeach
                        </select>
                        <input type="text" data-campo="documento" class="fct-hoja fct-num" maxlength="20" wire:model="{{ $ruta }}.cliente_documento" placeholder="Número" aria-label="Número del documento">
                    </div>
                    <input type="text" class="fct-hoja fct-may" maxlength="250" wire:model="{{ $ruta }}.cliente_direccion" placeholder="DIRECCIÓN (OPCIONAL)" aria-label="Dirección">
                </div>
            @endif

            <div>
                <small>Paciente</small>
                <span>{{ $paciente }}</span>
                @if ($llevaPoliza)
                    <div class="fct-dos">
                        <select class="fct-hoja" wire:model="{{ $ruta }}.poliza_tipo" aria-label="Póliza o número de serie">
                            @foreach ($numerosDelSeguro as $valor => $nombre)
                                <option value="{{ $valor }}">{{ $nombre }}</option>
                            @endforeach
                        </select>
                        <input type="text" class="fct-hoja fct-may" maxlength="40" wire:model="{{ $ruta }}.poliza" placeholder="La cuenta no lo trae" aria-label="Número de póliza o de serie">
                    </div>
                @endif
            </div>

            <div class="fct-renglones">
                @forelse ($renglones as $renglon)
                    <div @class(['fct-renglon', 'fct-titulo' => $renglon['titulo']])>
                        <span class="fct-cant">{{ $renglon['titulo'] ? '' : $renglon['cantidad'] }}</span>
                        <span>
                            {{ $renglon['texto'] }}
                            @if ($renglon['noCubre'])
                                <em>No lo cubre el seguro</em>
                            @endif
                        </span>
                        <span class="fct-num">{{ $renglon['titulo'] ? '' : $renglon['importe'] }}</span>
                    </div>
                @empty
                    <p>La cuenta no tiene renglones que facturar.</p>
                @endforelse
            </div>

            @if ($tienePaquete)
                <button type="button" class="fct-enlace fct-izquierda" wire:click="$set('{{ $ruta }}.desglosar_paquetes', {{ $detallada ? 'false' : 'true' }})">
                    {{ $detallada ? 'Dejar la cirugía en un renglón' : 'Detallar la cirugía' }}
                </button>
            @endif

            <footer class="fct-suma">
                @foreach ($totales as $linea)
                    <div class="fct-entre"><span>{{ $linea['etiqueta'] }}</span><span class="fct-num">{{ $linea['valor'] }}</span></div>
                @endforeach
                <div class="fct-entre fct-total"><span>Total</span><strong class="fct-num">{{ $total }}</strong></div>
                @if ($comentario)
                    <p class="fct-num">{{ $comentario }}</p>
                @endif
                <input type="text" class="fct-hoja fct-may fct-nota" maxlength="300" wire:model="{{ $ruta }}.nota" placeholder="AGREGAR UNA NOTA A LA FACTURA" aria-label="Nota en la factura">
            </footer>
        </section>

        {{-- ── El cobro ──────────────────────────────────────────────── --}}
        <section class="fct-cobro" x-show="paso === 'cobro'" aria-label="Cobro">
            <div class="fct-corre">
                @if ($seguro !== null)
                    <div class="fct-reparto">
                        <div>
                            <label class="fct-azul" for="fct-cubre">{{ $seguro }} cubre</label>
                            <div class="fct-cubre">
                                @if ($porMonto)
                                    <input id="fct-cubre" type="text" inputmode="decimal" data-campo="cubre" class="fct-campo fct-num" wire:key="fct-monto" wire:model.live.debounce.500ms="{{ $ruta }}.monto_autorizado" autocomplete="off" @if ($porDecidir) autofocus @endif>
                                @else
                                    <input id="fct-cubre" type="text" inputmode="decimal" data-campo="cubre" class="fct-campo fct-num" wire:key="fct-porcentaje" wire:model.live.debounce.500ms="{{ $ruta }}.cobertura_autorizada" autocomplete="off" @if ($porDecidir) autofocus @endif>
                                @endif
                                <button type="button" aria-label="En porcentaje" aria-pressed="{{ $porMonto ? 'false' : 'true' }}" @class(['fct-unidad', 'fct-unidad-si' => ! $porMonto]) wire:click="$set('{{ $ruta }}.forma_autorizacion', 'porcentaje')">%</button>
                                <button type="button" aria-label="En lempiras" aria-pressed="{{ $porMonto ? 'true' : 'false' }}" @class(['fct-unidad', 'fct-unidad-si' => $porMonto]) x-on:click="if (! dato('monto_autorizado')) poner('monto_autorizado', {{ \Illuminate\Support\Js::from($delSeguroSinFormato) }}); poner('forma_autorizacion', 'monto', true)">L</button>
                            </div>
                            <small>{{ $notaDelSeguro }}</small>
                        </div>
                        <div>
                            <span class="fct-ambar">El paciente paga hoy</span>
                            <strong class="fct-grande fct-num">{{ $faltaTexto }}</strong>
                            <small>{{ $notaDelPaciente }}</small>
                            @if ($puedePagarTodo)
                                <button type="button" class="fct-enlace fct-izquierda" x-on:click="poner('cobertura_autorizada', '100'); poner('forma_autorizacion', 'porcentaje', true)">Lo paga todo el seguro</button>
                            @endif
                        </div>
                    </div>
                    @unless ($porDecidir)
                        <div class="fct-barra" aria-hidden="true"><i style="width: {{ $anchoDelSeguro }}%"></i><b></b></div>
                    @endunless
                @else
                    <div class="fct-particular">
                        <span>El paciente paga hoy</span>
                        <strong class="fct-grande fct-num">{{ $faltaTexto }}</strong>
                        @if ($notaDelPaciente)
                            <small>{{ $notaDelPaciente }}</small>
                        @endif
                    </div>
                @endif

                @if ($abonado)
                    <details class="fct-abonos">
                        <summary>Ya abonó {{ $abonado }}</summary>
                        {{ $recibos }}
                    </details>
                @endif

                <div class="fct-formas" x-show="falta > 0" @if ($faltaCentavos <= 0) x-cloak @endif>
                    <h3>¿Cómo paga?</h3>
                    <div class="fct-modos">
                        <button type="button" class="fct-modo" @unless ($porDecidir) autofocus @endunless x-bind:aria-pressed="modo === 'efectivo'" x-on:click="elegir('efectivo')"><x-filament::icon icon="heroicon-o-banknotes" />Efectivo</button>
                        <button type="button" class="fct-modo" x-bind:aria-pressed="modo === 'tarjeta'" x-on:click="elegir('tarjeta')"><x-filament::icon icon="heroicon-o-credit-card" />Tarjeta</button>
                        <button type="button" class="fct-modo" x-bind:aria-pressed="modo === 'transferencia'" x-on:click="elegir('transferencia')"><x-filament::icon icon="heroicon-o-building-library" />Transferencia</button>
                        <button type="button" class="fct-modo" x-bind:aria-pressed="modo === 'mixto'" x-on:click="mezclar(['efectivo', 'tarjeta'])"><x-filament::icon icon="heroicon-o-square-2-stack" />Mixto</button>
                    </div>

                    <div class="fct-fila" x-show="modo === 'mixto'" x-cloak role="group" aria-label="Qué formas se combinan">
                        <button type="button" class="fct-ficha" x-bind:aria-pressed="mezclado(['efectivo', 'tarjeta'])" x-on:click="mezclar(['efectivo', 'tarjeta'])">Efectivo y tarjeta</button>
                        <button type="button" class="fct-ficha" x-bind:aria-pressed="mezclado(['efectivo', 'transferencia'])" x-on:click="mezclar(['efectivo', 'transferencia'])">Efectivo y transferencia</button>
                        <button type="button" class="fct-ficha" x-bind:aria-pressed="mezclado(['tarjeta', 'transferencia'])" x-on:click="mezclar(['tarjeta', 'transferencia'])">Tarjeta y transferencia</button>
                        <button type="button" class="fct-ficha" x-bind:aria-pressed="mezclado(['efectivo', 'tarjeta', 'transferencia'])" x-on:click="mezclar(['efectivo', 'tarjeta', 'transferencia'])">Las tres</button>
                    </div>

                    <div class="fct-fila" x-show="modo === 'mixto'" x-cloak>
                        @foreach (['efectivo' => 'En efectivo', 'tarjeta' => 'Con tarjeta', 'transferencia' => 'Por transferencia'] as $forma => $nombre)
                            <label class="fct-parte" x-show="tiene('{{ $forma }}')">
                                {{ $nombre }}
                                <span><i>L</i><input type="text" inputmode="decimal" data-campo="{{ $forma }}" class="fct-num" placeholder="0.00" autocomplete="off" x-bind:value="valor('{{ $forma }}')" x-on:input="escribir('{{ $forma }}', $event.target.value)"></span>
                            </label>
                        @endforeach
                    </div>

                    <div class="fct-transferencia" x-show="tiene('transferencia')" x-cloak>
                        <div class="fct-fila" role="group" aria-label="A qué banco">
                            <template x-for="(corto, entero) in fijos" x-bind:key="entero">
                                <button type="button" class="fct-ficha" x-bind:data-campo="entero === Object.keys(fijos)[0] ? 'banco' : null" x-bind:aria-pressed="banco === entero" x-on:click="elegirBanco(entero)" x-text="corto"></button>
                            </template>
                            @if ($otrosBancos !== [])
                                <select class="fct-ficha" aria-label="Otro banco" x-bind:class="banco && ! (banco in fijos) && 'fct-ficha-si'" x-on:change="elegirBanco($event.target.value)" x-effect="if (! banco || banco in fijos) $el.value = ''">
                                    <option value="">Otro</option>
                                    @foreach ($otrosBancos as $banco)
                                        <option value="{{ $banco }}">{{ $banco }}</option>
                                    @endforeach
                                </select>
                            @endif
                        </div>
                        <input type="text" data-campo="referencia" class="fct-campo fct-may fct-num" maxlength="40" placeholder="N.º de referencia del comprobante" aria-label="Número de referencia" autocomplete="off" x-model="referencia" x-on:change="avisar()">
                        @if ($yaUsada)
                            <small class="fct-ambar" role="status">{{ $yaUsada }}</small>
                        @endif
                    </div>

                    <p x-show="modo === 'tarjeta'" x-cloak>Pasá <strong class="fct-num" x-text="lempiras(falta)"></strong> por el POS. No hay nada más que anotar.</p>

                    <div class="fct-efectivo" x-show="tiene('efectivo')">
                        <h3 x-text="modo === 'mixto' && parte('efectivo') > 0 ? '¿Con cuánto paga los ' + lempiras(parte('efectivo')) + '?' : '¿Con cuánto paga?'">¿Con cuánto paga?</h3>
                        <div class="fct-entre">
                            <div class="fct-fila">
                                <button type="button" class="fct-ficha fct-num" x-bind:aria-pressed="centavos(recibe) > 0 && vuelto() === 0" x-on:click="recibe = (parte('efectivo') / 100).toFixed(2)">Exacto</button>
                                <template x-for="monto in billetes()" x-bind:key="monto">
                                    <button type="button" class="fct-ficha fct-num" x-bind:aria-pressed="centavos(recibe) === monto" x-on:click="recibe = String(monto / 100)" x-text="(monto / 100).toLocaleString('en-US')"></button>
                                </template>
                                <input type="text" inputmode="decimal" data-campo="recibe" class="fct-ficha fct-num" placeholder="Otro" aria-label="Otro monto recibido" autocomplete="off" x-bind:value="otroMonto()" x-on:change="recibe = $event.target.value">
                            </div>
                            <div class="fct-vuelto">
                                <small x-text="centavos(recibe) > 0 && vuelto() < 0 ? 'Faltan' : 'Vuelto'">Vuelto</small>
                                <strong class="fct-num" x-bind:class="centavos(recibe) > 0 && (vuelto() < 0 ? 'fct-rojo' : 'fct-verde')" x-text="lempiras(centavos(recibe) > 0 ? Math.abs(vuelto()) : 0)">L 0.00</strong>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="fct-pie">
                <input type="text" class="fct-campo fct-may" maxlength="120" x-show="entrega && falta > 0" x-cloak wire:model="{{ $ruta }}.entregado_por_factura" placeholder="NOMBRE DE QUIEN ENTREGA EL DINERO" aria-label="Quién entrega el dinero">
                <button type="button" class="fct-boton" x-bind:class="queFalta() && 'fct-boton-falta'" x-bind:disabled="enviando" x-on:click="cobrar()" wire:loading.attr="disabled" wire:target="{{ $ruta }}.cobertura_autorizada, {{ $ruta }}.monto_autorizado, {{ $ruta }}.forma_autorizacion"
                    x-text="enviando ? 'Emitiendo…' : (queFalta()?.[0] ?? (falta > 0 ? 'Cobrar ' + lempiras(falta) + ' y emitir' : 'Emitir la factura'))"
                >{{ $faltaCentavos > 0 ? 'Cobrar '.$faltaTexto.' y emitir' : 'Emitir la factura' }}</button>
                <div class="fct-entre">
                    <small>Consume un número del SAR</small>
                    <button type="button" class="fct-enlace" x-show="falta > 0" x-on:click="entrega = ! entrega; if (! entrega) poner('entregado_por_factura', null)" x-text="entrega ? 'Lo entrega el paciente' : 'Lo entrega otra persona'">Lo entrega otra persona</button>
                </div>
            </div>
        </section>

        {{-- ── 🔴 Después de «Cobrar y emitir», antes de gastar el número ── --}}
        <section class="fct-cobro" x-show="paso === 'confirmar'" x-cloak role="alertdialog" aria-label="Confirmar el pago">
            <div class="fct-corre">
                <div>
                    <h2>No facturés hasta recibir el pago</h2>
                    <p x-text="formas().length > 1 ? 'Marcá cada parte cuando ya la tengás.' : 'Todavía se puede cambiar la forma de pago.'"></p>
                </div>
                @foreach ([
                    'efectivo'      => ['¿Ya recibiste el efectivo?', 'Recibí el efectivo'],
                    'tarjeta'       => ['¿El POS aprobó la tarjeta?', 'El POS aprobó la tarjeta'],
                    'transferencia' => ['¿Viste el comprobante de la transferencia?', 'Vi el comprobante de la transferencia'],
                ] as $forma => [$pregunta, $hecho])
                    <button type="button" class="fct-prueba" x-show="tiene('{{ $forma }}')" x-bind:aria-pressed="formas().length > 1 && !! vistos['{{ $forma }}']" x-on:click="vistos = { ...vistos, ['{{ $forma }}']: ! vistos['{{ $forma }}'] }">
                        <i aria-hidden="true" x-show="formas().length > 1"><x-filament::icon icon="heroicon-m-check" /></i>
                        <span>
                            <strong x-text="formas().length > 1 ? {{ \Illuminate\Support\Js::from($hecho) }} : {{ \Illuminate\Support\Js::from($pregunta) }}"></strong>
                            @if ($forma === 'efectivo')
                                <small class="fct-num" x-text="centavos(recibe) > 0 && vuelto() > 0 ? 'Paga con ' + lempiras(centavos(recibe)) + ', vuelto ' + lempiras(vuelto()) : 'Contalo antes de seguir'"></small>
                            @elseif ($forma === 'tarjeta')
                                <small>Fijate que el voucher diga aprobado</small>
                            @else
                                <small class="fct-num" x-text="banco + ', referencia ' + referencia.toUpperCase()"></small>
                            @endif
                        </span>
                        <b class="fct-num" x-text="lempiras(parte('{{ $forma }}'))"></b>
                    </button>
                @endforeach
            </div>
            <div class="fct-pie">
                <button type="button" class="fct-boton" x-bind:disabled="enviando || leyendo || ! listo()" x-on:click="emitir()"
                    x-text="enviando ? 'Emitiendo…' : (! listo() ? 'Marcá lo que ya recibiste' : (modo === 'tarjeta' ? 'Sí, aprobada. Emitir la factura' : 'Ya recibí ' + lempiras(falta) + ', emitir la factura'))"></button>
                <button type="button" class="fct-segundo" x-bind:disabled="enviando" x-on:click="noPaso()" x-text="tiene('tarjeta') ? 'La tarjeta no pasó, cambiar la forma de pago' : 'Todavía no, volver'"></button>
            </div>
        </section>
    </div>

    <style>
        .fct {
            --tx: #18181b; --sv: #52525b; --ln: #d4d4d8; --fondo: #ffffff; --si: #fffbeb; --si-ln: #d97706;
            --ambar: #b45309; --azul: #1d4ed8; --verde: #15803d; --rojo: #b91c1c; --visto: #f0fdf4;
            color: var(--tx); font-size: .875rem; line-height: 1.4;
        }
        .dark .fct {
            --tx: #fafafa; --sv: #d4d4d8; --ln: #52525b; --fondo: #27272a; --si: #3a2a0c; --si-ln: #f59e0b;
            --ambar: #fcd34d; --azul: #93c5fd; --verde: #4ade80; --rojo: #f87171; --visto: #0f2a1a;
        }
        .fct [x-cloak] { display: none !important; }
        .fct small { display: block; font-size: .8rem; color: var(--sv); }
        .fct h2 { font-size: 1.6rem; line-height: 1.2; font-weight: 700; }
        .fct h3 { font-weight: 600; }
        .fct button { cursor: pointer; }
        .fct button:focus-visible, .fct input:focus-visible, .fct select:focus-visible, .fct summary:focus-visible, .fct-parte span:focus-within { outline: 2px solid #f59e0b; outline-offset: 2px; }
        .fct .fct-parte input:focus { outline: none; box-shadow: none; }
        .fct-num { font-variant-numeric: tabular-nums; }
        .fct-may { text-transform: uppercase; }
        .fct-may::placeholder { text-transform: none; }
        .fct-entre { display: flex; justify-content: space-between; align-items: center; gap: .75rem; }
        .fct-rojo { color: var(--rojo) !important; }
        .fct-verde { color: var(--verde) !important; }
        .fct small.fct-ambar, .fct-ambar { color: var(--ambar); font-weight: 600; }
        .fct-azul { display: block; color: var(--azul); font-weight: 600; }
        .fct-error { margin-bottom: .75rem; color: var(--rojo); font-weight: 600; }

        .fct-cuerpo {
            display: grid; grid-template-columns: 25.25rem minmax(0, 1fr); grid-template-rows: minmax(0, 1fr); gap: 1.75rem;
            height: min(39.75rem, calc(100dvh - 9rem));
        }

        /* ── El papel: blanco siempre, como sale de la impresora ── */
        .fct-papel {
            display: flex; flex-direction: column; gap: .65rem; min-height: 0; padding: 1.1rem 1.25rem; overflow-y: auto;
            border: 1px solid #d4d4d8; border-radius: .4rem; background: #ffffff; color: #1e293b; font-size: .8125rem;
        }
        .fct-papel small { font-size: .8125rem; color: #64748b; }
        .fct-papel strong { display: block; color: #0f172a; }
        .fct-papel .fct-rojo { display: block; color: #b91c1c !important; font-weight: 600; }
        .fct-membrete { display: flex; justify-content: space-between; align-items: center; gap: 1rem; padding-bottom: .6rem; border-bottom: 2px solid #0c4a6e; }
        .fct-membrete img { max-width: 8rem; max-height: 2rem; object-fit: contain; }
        .fct-membrete span { color: #0c4a6e; font-size: .95rem; font-weight: 700; }
        .fct-cliente { display: flex; justify-content: space-between; align-items: flex-start; gap: .75rem; }
        .fct-cliente strong { font-size: .875rem; }
        .fct-pildora { flex: none; min-height: 2rem; padding: 0 .75rem; border: 1px solid #94a3b8; border-radius: 999px; background: #ffffff; color: #0c4a6e; font-weight: 600; white-space: nowrap; }
        .fct-pildora:hover { background: #f1f5f9; }
        .fct-otro { display: flex; flex-direction: column; gap: .4rem; }
        .fct-dos { display: grid; grid-template-columns: 8rem minmax(0, 1fr); gap: .4rem; }
        span + .fct-dos { margin-top: .35rem; }
        .fct-hoja { width: 100%; min-width: 0; height: 2.25rem; padding: 0 .6rem; border: 1px solid #94a3b8; border-radius: .4rem; background-color: #f8fafc; color: #0f172a; font-size: .8125rem; }
        .fct-hoja::placeholder { color: #64748b; }
        .fct-renglones { flex: 1 0 5rem; min-height: 5rem; overflow-y: auto; overscroll-behavior: contain; }
        .fct-renglon { display: grid; grid-template-columns: 1.75rem minmax(0, 1fr) auto; gap: .5rem; align-items: baseline; padding: .35rem 0; border-bottom: 1px solid #e2e8f0; overflow-wrap: anywhere; }
        .fct-renglon em { display: block; color: #b45309; font-size: .75rem; font-style: normal; font-weight: 600; }
        .fct-cant { color: #64748b; font-variant-numeric: tabular-nums; }
        .fct-titulo { font-weight: 700; color: #0c4a6e; }
        .fct-enlace { padding: .2rem 0; background: none; font-weight: 600; text-decoration: underline; text-underline-offset: 2px; color: var(--sv); font-size: .8125rem; }
        .fct-papel .fct-enlace { color: #0c4a6e; }
        .fct-izquierda { align-self: flex-start; }
        .fct-suma { display: flex; flex-direction: column; gap: .3rem; padding-top: .55rem; border-top: 2px solid #0c4a6e; }
        .fct-suma p { font-size: .75rem; color: #334155; }
        .fct-total { color: #0c4a6e; font-weight: 700; }
        .fct-total strong { color: #0c4a6e; font-size: 1.125rem; }
        .fct-nota { margin-top: .25rem; border-style: dashed; background-color: #ffffff; }

        /* ── El cobro ── */
        .fct-cobro { display: flex; flex-direction: column; gap: .8rem; min-height: 0; }
        .fct-corre { display: flex; flex-direction: column; gap: .7rem; flex: 1; min-height: 0; margin: -3px; padding: 3px; overflow-y: auto; }
        .fct-grande { display: block; font-size: 2.35rem; line-height: 1.15; font-weight: 700; letter-spacing: -.02em; }
        .fct-particular > span { color: var(--sv); font-size: .95rem; }
        .fct-reparto { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1.25rem; }
        .fct-reparto > div { display: flex; flex-direction: column; gap: .3rem; }
        .fct-reparto .fct-grande { font-size: 2.1rem; }
        .fct-cubre { display: flex; gap: .5rem; }
        .fct-campo { width: 100%; min-width: 0; height: 2.75rem; flex-shrink: 0; padding: 0 .85rem; border: 1px solid var(--ln); border-radius: .5rem; background: var(--fondo); color: var(--tx); font-size: 1.05rem; font-weight: 600; }
        .fct-cubre .fct-campo { flex: 1 1 0; width: auto; font-size: 1.25rem; font-weight: 700; border-color: #3b82f6; }
        .fct-campo::placeholder, .fct-ficha::placeholder, .fct-parte input::placeholder { color: #71717a; font-weight: 500; }
        .dark .fct-campo::placeholder, .dark .fct-ficha::placeholder, .dark .fct-parte input::placeholder { color: #a1a1aa; }
        .fct-unidad { flex: none; width: 2.75rem; height: 2.75rem; border: 1px solid var(--ln); border-radius: .5rem; background: var(--fondo); font-weight: 600; }
        .fct-unidad-si { border-color: #1d4ed8; background: #1d4ed8; color: #ffffff; }
        .fct-barra { display: flex; gap: 3px; height: 6px; flex-shrink: 0; }
        .fct-barra i { border-radius: 3px; background: #3b82f6; }
        .fct-barra b { flex: 1; border-radius: 3px; background: #f59e0b; }
        .fct-abonos summary { cursor: pointer; color: var(--verde); font-weight: 600; }

        .fct-formas { display: flex; flex-direction: column; gap: .6rem; }
        .fct-modos { display: grid; grid-template-columns: 1fr 1fr 1.3fr 1fr; gap: .5rem; }
        .fct-modo { display: flex; align-items: center; justify-content: center; gap: .5rem; height: 3rem; padding: 0 .35rem; border: 2px solid var(--ln); border-radius: .625rem; background: var(--fondo); color: var(--sv); font-size: .95rem; font-weight: 600; }
        .fct-modo svg { width: 1.35rem; height: 1.35rem; flex: none; }
        .fct-modo:hover, .fct-ficha:hover { border-color: var(--si-ln); }
        .fct-modo[aria-pressed="true"], .fct-ficha[aria-pressed="true"], .fct-ficha-si { border-color: var(--si-ln); background-color: var(--si); color: var(--tx); }
        .fct-fila { display: flex; gap: .5rem; flex: 1; min-width: 0; }
        .fct-ficha { flex: 1 1 auto; min-width: 0; height: 2.65rem; padding: 0 .5rem; border: 1px solid var(--ln); border-radius: .5rem; background-color: var(--fondo); color: var(--tx); font-size: .85rem; font-weight: 500; white-space: nowrap; }
        select.fct-ficha { flex: 1 1 6rem; padding-right: 1.75rem; }
        input.fct-ficha { flex: 1 1 4rem; width: 4rem; font-weight: 600; }
        .fct-ficha option { color: #18181b; background: #ffffff; }
        .fct-parte { flex: 1; min-width: 0; font-size: .8125rem; font-weight: 500; color: var(--sv); }
        .fct-parte span { display: flex; align-items: center; height: 2.75rem; margin-top: .2rem; border: 1px solid var(--ln); border-radius: .5rem; background: var(--fondo); }
        .fct-parte i { padding-left: .75rem; font-style: normal; font-size: 1rem; }
        .fct-parte input { width: 100%; min-width: 0; height: 2.5rem; padding: 0 .6rem 0 .5rem; border: 0; border-radius: .5rem; background: transparent; color: var(--tx); font-size: 1.05rem; font-weight: 700; box-shadow: none; }
        .fct-transferencia { display: flex; flex-direction: column; gap: .5rem; }
        .fct-efectivo { display: flex; flex-direction: column; gap: .3rem; }
        .fct-vuelto { flex: none; min-width: 8.5rem; text-align: right; }
        .fct-vuelto strong { display: block; font-size: 1.5rem; line-height: 1.2; color: var(--sv); }

        .fct-pie { display: flex; flex-direction: column; gap: .4rem; flex-shrink: 0; }
        .fct-boton { min-height: 3.4rem; padding: 0 1rem; border: 2px solid #b45309; border-radius: .625rem; background: #b45309; color: #ffffff; font-size: 1.05rem; font-weight: 700; }
        .fct-boton:hover { background: #92400e; }
        .fct-boton-falta, .fct-boton-falta:hover { border-color: var(--si-ln); background: var(--fondo); color: var(--ambar); }
        .fct-boton:disabled { border-color: var(--ln); background: var(--fondo); color: var(--sv); cursor: default; }
        .fct-segundo { min-height: 2.9rem; border: 1px solid var(--ln); border-radius: .625rem; background: transparent; font-weight: 600; }

        .fct-prueba { display: flex; align-items: center; gap: .85rem; min-height: 4.2rem; flex-shrink: 0; padding: .6rem 1rem; border: 2px solid var(--ln); border-radius: .625rem; background: var(--fondo); text-align: left; }
        .fct-prueba span { flex: 1; }
        .fct-prueba strong { display: block; font-size: 1rem; }
        .fct-prueba b { font-size: 1.1rem; }
        .fct-prueba i { display: flex; align-items: center; justify-content: center; flex: none; width: 1.6rem; height: 1.6rem; border: 2px solid var(--ln); border-radius: .45rem; color: transparent; }
        .fct-prueba i svg { width: 1.1rem; height: 1.1rem; }
        .fct-prueba[aria-pressed="true"] { border-color: #22c55e; background: var(--visto); }
        .fct-prueba[aria-pressed="true"] i { border-color: #22c55e; background: #22c55e; color: #052e16; }

        @media (max-width: 64rem) {
            .fct-cuerpo { grid-template-columns: minmax(0, 1fr); grid-template-rows: none; height: auto; }
            .fct-renglones { max-height: 14rem; }
            .fct-corre { overflow: visible; }
        }
        @media (max-width: 36rem) {
            .fct-modos { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .fct-reparto { grid-template-columns: minmax(0, 1fr); gap: .75rem; }
            .fct-fila { flex-wrap: wrap; }
            .fct-efectivo .fct-entre { flex-direction: column; align-items: stretch; }
        }
    </style>
</div>
