{{--
    Cerrar el turno: contar la gaveta (rediseño del 13-oct-2026).

    De arriba abajo:

      1. Qué turno es, quién lo abrió y desde cuándo. Si lo abrió otra
         persona —la administración abre, la cajera del turno cierra—, se
         dice que el arqueo queda a nombre de quien cierra: es quien firma
         lo que cuenta.
      2. A la izquierda, el total contado, grande, con el foco puesto. A
         la derecha, el cuadre: aparece RECIÉN cuando se escribe el
         número —contar primero, comparar después; si el esperado se ve
         antes, se teclea el esperado—. Dice «Cuadra», «Faltan L 10.00»
         o «Sobran L 5.00», y cuando no cuadra pide la explicación.
      3. El resumen del turno, arriba del conteo (Mauricio, 3-dic-2026:
         «con cuánto abrió, cuánto en transferencia, depósitos, para
         seguros y en efectivo»): el fondo, cada forma de pago con dónde
         se cuadra, y lo que quedó a cargo de los seguros. Lo que va a la
         gaveta se marca; lo demás no se cuenta. Debajo, lo cobrado y lo
         facturado en el turno.
      4. Lo que tiene que haber en la gaveta, a la vista desde el
         principio (Mauricio, 3-dic-2026: «que diga el total que debería
         reportar al cerrar la gaveta»). Antes salía recién después de
         escribir lo contado, para que no se copiara; Mauricio prefirió
         verlo. El cuadre de la derecha sigue diciendo si cuadra.

    La cuenta de acá es solo para mostrar. El arqueo de verdad lo hace el
    servidor con bcmath al cerrar (`AbridorDeTurnoDeCaja::cerrar`); por
    eso los centavos se sacan del texto y no de un `parseFloat`, para que
    lo que se ve sea lo mismo que se guarda.
--}}
@php
    $statePath = $getStatePath();
    $hayTurno = isset($esperado);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @if ($hayTurno)
        <div
            class="tc"
            x-data="{
                estado: $wire.{{ $applyStateBindingModifiers("\$entangle('{$statePath}')") }},
                fondo: @js($fondo),
                efectivo: @js($efectivo),
                esperado: @js($esperado),
                sinExplicacion: @js($sinExplicacion),
                texto() {
                    return this.estado === null || this.estado === undefined ? '' : String(this.estado).trim()
                },
                centavos(texto) {
                    const limpio = String(texto ?? '').trim().replace(',', '.')

                    if (! /^(?:\d+\.?\d*|\.\d+)$/.test(limpio)) {
                        return null
                    }

                    const [entero, fraccion = ''] = limpio.split('.')
                    const tres = (fraccion + '000').slice(0, 3)
                    let total = Number(entero || '0') * 100 + Number(tres.slice(0, 2))

                    if (Number(tres[2]) >= 5) {
                        total += 1
                    }

                    return total
                },
                contado() {
                    return this.centavos(this.texto())
                },
                escrito() {
                    return this.texto() !== ''
                },
                malo() {
                    return this.escrito() && this.contado() === null
                },
                diferencia() {
                    const contado = this.contado()

                    return contado === null ? null : contado - this.centavos(this.esperado)
                },
                sonCentavos() {
                    const diferencia = this.diferencia()

                    return diferencia !== null && diferencia !== 0 && Math.abs(diferencia) < this.centavos(this.sinExplicacion)
                },
                lempiras(centavos) {
                    const valor = Math.abs(centavos) / 100

                    return 'L ' + valor.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
                },
            }"
        >
            <div @class(['tc-franja', 'tc-franja-aviso' => $loAbrioOtro])>
                <x-filament::icon icon="heroicon-o-lock-open" class="tc-franja-icono" />
                <div>
                    <strong>{{ $nombre }}</strong> <span class="tc-tenue">· {{ $numero }}</span><br>
                    Lo abrió {{ $abrio }} {{ $desde }} <span class="tc-tenue">({{ $hace }})</span>
                    · {{ $recibos }} {{ $recibos === 1 ? 'recibo' : 'recibos' }}.
                    @if ($loAbrioOtro)
                        <br>El arqueo queda a nombre de quien lo cierra: <strong>{{ $quienCierra }}</strong>.
                    @endif
                </div>
            </div>

            <div class="tc-resumen">
                @foreach ($resumen as $linea)
                    <div @class(['tc-resumen-dato', 'tc-resumen-gaveta' => $linea['gaveta']]) title="{{ $linea['nota'] }}">
                        <span class="tc-resumen-etiqueta">{{ $linea['etiqueta'] }}</span>
                        <span class="tc-resumen-monto tc-numero">L {{ number_format((float) $linea['monto'], 2) }}</span>
                        <span class="tc-resumen-nota">{{ $linea['nota'] }}</span>
                    </div>
                @endforeach
            </div>

            <div class="tc-reportar">
                <div>
                    <span class="tc-reportar-titulo">Tiene que haber en la gaveta</span>
                    <span class="tc-chico tc-tenue">
                        Abrió con L {{ number_format((float) $fondo, 2) }} + efectivo L {{ number_format((float) $efectivo, 2) }}
                    </span>
                </div>
                <strong class="tc-reportar-monto tc-numero">L {{ number_format((float) $esperado, 2) }}</strong>
            </div>

            <div class="tc-resumen-pie">
                <span>Cobrado en el turno <strong class="tc-numero">L {{ number_format((float) $cobrado, 2) }}</strong></span>
                <span>{{ $facturas }} {{ $facturas === 1 ? 'factura' : 'facturas' }} por <strong class="tc-numero">L {{ number_format((float) $facturado, 2) }}</strong></span>
            </div>

            <div class="tc-cuadre">
                <div class="tc-caja">
                    <label class="tc-titulo" for="tc-contado">Efectivo contado en la gaveta</label>

                    <div class="tc-contado" x-bind:class="{ 'tc-contado-malo': malo() }">
                        <span class="tc-contado-prefijo">L</span>
                        <input
                            id="tc-contado"
                            x-ref="contado"
                            type="text"
                            inputmode="decimal"
                            autocomplete="off"
                            placeholder="0.00"
                            x-model="estado"
                            x-init="$nextTick(() => $refs.contado.focus())"
                        />
                    </div>

                    <span class="tc-chico tc-tenue" x-show="! malo()">
                        Billetes y monedas, todo junto. Con punto o coma para los centavos.
                    </span>
                    <span class="tc-chico" style="color: var(--tc-mal);" x-show="malo()" x-cloak>
                        Solo números: 1250.50 o 1250,50.
                    </span>
                </div>

                <div class="tc-caja">
                    <div class="tc-espera" x-show="contado() === null">
                        <x-filament::icon icon="heroicon-o-calculator" />
                        <span>Contá primero.<br>Cuando escribas el total, acá se ve si cuadra.</span>
                    </div>

                    <template x-if="contado() !== null">
                        <div style="display: flex; flex-direction: column; gap: .625rem;">
                            <dl class="tc-cinta">
                                <div class="tc-cinta-linea">
                                    <dt><span class="tc-cinta-signo"></span>Fondo con que se abrió</dt>
                                    <dd x-text="lempiras(centavos(fondo))"></dd>
                                </div>
                                <div class="tc-cinta-linea">
                                    <dt><span class="tc-cinta-signo">+</span>Efectivo recibido</dt>
                                    <dd x-text="lempiras(centavos(efectivo))"></dd>
                                </div>
                                <div class="tc-cinta-linea tc-cinta-total">
                                    <dt><span class="tc-cinta-signo">=</span>Tenía que haber</dt>
                                    <dd x-text="lempiras(centavos(esperado))"></dd>
                                </div>
                                <div class="tc-cinta-linea">
                                    <dt><span class="tc-cinta-signo"></span>Contaste</dt>
                                    <dd x-text="lempiras(contado())"></dd>
                                </div>
                            </dl>

                            <div
                                class="tc-veredicto"
                                x-bind:class="{
                                    'tc-veredicto-bien': diferencia() === 0,
                                    'tc-veredicto-mal': diferencia() < 0,
                                    'tc-veredicto-ojo': diferencia() > 0,
                                }"
                            >
                                <span x-text="diferencia() === 0 ? 'Cuadra exacto' : (diferencia() < 0 ? 'Faltan' : 'Sobran')"></span>
                                <span class="tc-numero" x-show="diferencia() !== 0" x-text="lempiras(diferencia())"></span>
                            </div>

                            <span class="tc-chico tc-tenue" x-show="diferencia() !== 0 && ! sonCentavos()">
                                Escribí abajo qué pasó con el efectivo: sin eso no se cierra.
                            </span>
                            <span class="tc-chico tc-tenue" x-show="sonCentavos()" x-cloak>
                                Son centavos: se puede cerrar sin explicación. Queda anotado en el arqueo.
                            </span>
                        </div>
                    </template>
                </div>
            </div>

        </div>
    @endif

    @include('filament.forms.partials.estilos-turno')
</x-dynamic-component>
