{{--
    El cierre del POS, al cerrar el turno (Mauricio, 8-dic-2026: «que
    marque con cuánto cierra el POS, en cada turno»).

    A la izquierda se escribe el TOTAL del papel del cierre del lote del
    POS. A la derecha, lo cobrado con tarjeta en el turno —con cuántos
    cobros, que en el papel del banco es «Cantidad trx»— y, al escribir,
    si cuadra. Obligatorio siempre: si no hubo tarjeta, cero.

    La cuenta de acá es solo para mostrar. La de verdad la hace
    `AbridorDeTurnoDeCaja::cerrar()` con bcmath; los centavos se sacan del
    texto, como en el conteo de la gaveta, para que lo que se ve sea lo
    que se guarda.
--}}
@php
    $statePath = $getStatePath();
    $hayTurno = isset($tarjeta);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @if ($hayTurno)
        <div
            class="tc"
            x-data="{
                estado: $wire.{{ $applyStateBindingModifiers("\$entangle('{$statePath}')") }},
                tarjeta: @js($tarjeta),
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
                pos() {
                    return this.centavos(this.texto())
                },
                malo() {
                    return this.texto() !== '' && this.pos() === null
                },
                diferencia() {
                    const pos = this.pos()

                    return pos === null ? null : pos - this.centavos(this.tarjeta)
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
            <div class="tc-cuadre">
                <div class="tc-caja">
                    <label class="tc-titulo" for="tc-pos">Cierre del POS</label>

                    <div class="tc-contado tc-pos" x-bind:class="{ 'tc-contado-malo': malo() }">
                        <span class="tc-contado-prefijo">L</span>
                        <input
                            id="tc-pos"
                            type="text"
                            inputmode="decimal"
                            autocomplete="off"
                            placeholder="0.00"
                            x-model="estado"
                        />
                    </div>

                    <span class="tc-chico tc-tenue" x-show="! malo()">
                        El TOTAL del papel del cierre del POS. Si no hubo ventas con tarjeta, 0.
                    </span>
                    <span class="tc-chico" style="color: var(--tc-mal);" x-show="malo()" x-cloak>
                        Solo números: 6140.84 o 6140,84.
                    </span>
                </div>

                <div class="tc-caja">
                    <div class="tc-pos-sistema">
                        <span class="tc-chico tc-tenue">Cobrado con tarjeta en el turno</span>
                        <strong class="tc-pos-monto tc-numero">L {{ number_format((float) $tarjeta, 2) }}</strong>
                        <span class="tc-chico tc-tenue">
                            {{ $cobros }} {{ $cobros === 1 ? 'cobro' : 'cobros' }} con tarjeta · en el papel es «Cantidad trx»
                        </span>
                    </div>

                    <template x-if="pos() !== null">
                        <div
                            class="tc-veredicto"
                            x-bind:class="{
                                'tc-veredicto-bien': diferencia() === 0,
                                'tc-veredicto-mal': diferencia() < 0,
                                'tc-veredicto-ojo': diferencia() > 0,
                            }"
                        >
                            <span x-text="diferencia() === 0 ? 'El POS cuadra' : (diferencia() < 0 ? 'El POS tiene menos' : 'El POS tiene más')"></span>
                            <span class="tc-numero" x-show="diferencia() !== 0" x-text="lempiras(diferencia())"></span>
                        </div>
                    </template>

                    <span class="tc-chico tc-tenue" x-show="pos() !== null && diferencia() !== 0 && ! sonCentavos()" x-cloak>
                        Escribí abajo qué pasó: un cobro registrado en otra forma de pago, una tarjeta que no pasó… Sin eso no se cierra.
                    </span>
                </div>
            </div>
        </div>
    @endif
</x-dynamic-component>
