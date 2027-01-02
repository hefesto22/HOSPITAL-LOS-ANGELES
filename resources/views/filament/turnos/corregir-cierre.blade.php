{{--
    Corregir el cierre: arriba lo que le pidieron; abajo la gaveta y el POS
    con lo que escribió, y mientras escribe ve si ya cuadra.

    La cuenta de acá es solo para mostrar. La de verdad la hace
    `RevisorDeCierres::corregir()` con bcmath; los centavos se sacan del
    texto, como al cerrar el turno.
--}}
@php
    $ruta = $getStatePath();
    $tope = config('sihla.caja.diferencia_sin_explicacion', '1.00');
    $revisor = trim(explode(' ', trim((string) $turno?->revisadoPor?->name))[0]);

    /* El cursor cae en lo que no cuadró: el POS si es él, la gaveta si no. */
    $primero = (float) ($turno?->diferencia ?? 0) === 0.0 && (float) ($turno?->tarjeta_diferencia ?? 0) !== 0.0 ? 'pos' : 'contado';

    $lados = $turno === null ? [] : array_filter([
        ['clave' => 'contado', 'titulo' => 'La gaveta', 'rotulo' => 'Tenía que haber', 'pide' => 'Se contó', 'esperado' => $turno->efectivo_esperado],
        $turno->tarjeta_esperada === null ? null
            : ['clave' => 'pos', 'titulo' => 'El POS', 'rotulo' => 'Cobrado con tarjeta', 'pide' => 'Total del papel del POS', 'esperado' => $turno->tarjeta_esperada],
    ]);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @if ($turno)
        <div
            class="ct"
            x-data="{
                antes: @js(['contado' => (string) $turno->efectivo_contado, 'pos' => $turno->tarjeta_pos, 'notas' => (string) $turno->notas_cierre]),
                ahora: @js(['contado' => (string) $turno->efectivo_contado, 'pos' => $turno->tarjeta_pos, 'notas' => (string) $turno->notas_cierre]),
                esperado: @js(array_column($lados, 'esperado', 'clave')),
                tope: @js((string) (is_numeric($tope) ? $tope : '1.00')),
                enviando: false,
                centavos(texto) {
                    const limpio = String(texto ?? '').trim().replace(/,(?=\d{3}(\D|$))/g, '').replace(',', '.');
                    if (! /^(?:\d+\.?\d*|\.\d+)$/.test(limpio)) return null;
                    const [entero, fraccion = ''] = limpio.split('.');
                    return Number(entero || '0') * 100 + Number((fraccion + '00').slice(0, 2));
                },
                diferencia(clave) {
                    const monto = this.centavos(this.ahora[clave]);
                    return monto === null ? null : monto - this.centavos(this.esperado[clave]);
                },
                lempiras(centavos) { return 'L ' + (Math.abs(centavos) / 100).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) },
                dice(clave) {
                    const d = this.diferencia(clave);
                    return d === null ? 'Escribí el monto' : d === 0 ? 'Cuadra' : (d < 0 ? 'Faltan ' : 'Sobran ') + this.lempiras(d);
                },
                tono(clave) {
                    const d = this.diferencia(clave);
                    return d === 0 ? 'ct-fondo-bien' : d !== null && d > 0 ? 'ct-fondo-ojo' : 'ct-fondo-mal';
                },
                falta() {
                    const claves = Object.keys(this.esperado);
                    if (claves.some((clave) => this.centavos(this.ahora[clave]) === null)) return 'Escribí los montos';
                    const igual = claves.every((clave) => this.centavos(this.ahora[clave]) === this.centavos(this.antes[clave]))
                        && this.ahora.notas.trim().toUpperCase() === this.antes.notas.trim().toUpperCase();
                    if (igual) return 'Todavía no cambiaste nada';
                    if (claves.some((clave) => Math.abs(this.diferencia(clave)) >= this.centavos(this.tope)) && this.ahora.notas.trim().length < 10) return 'Escribí qué pasó';
                    return null;
                },
                async guardar() {
                    if (this.falta() || this.enviando) return;
                    this.enviando = true;
                    try {
                        this.$wire.$set(@js($ruta), { ...this.ahora }, false);
                        await this.$wire.callMountedAction();
                    } finally { this.enviando = false }
                },
            }"
            {{-- El foco lo toma primero la ventana de Filament: se pide después. --}}
            x-init="setTimeout(() => { const campo = $root.querySelector('[data-lado={{ $primero }}]'); campo?.focus(); campo?.select() }, 250)"
        >
            <div class="ct-pidieron">
                <strong>{{ $turno->revision_nota }}</strong>
                <small>{{ $turno->revisadoPor->name ?? 'La administración' }}, {{ $turno->revisado_en?->format('d/m') }} a las {{ $turno->revisado_en?->format('H:i') }}</small>
            </div>

            <div class="ct-dos">
                @foreach ($lados as $lado)
                    <div class="ct-lado">
                        <strong>{{ $lado['titulo'] }}</strong>
                        <div class="ct-entre"><span>{{ $lado['rotulo'] }}</span><b class="ct-num">L {{ number_format((float) $lado['esperado'], 2) }}</b></div>
                        <label>
                            {{ $lado['pide'] }}
                            <span class="ct-monto"><i>L</i><input type="text" inputmode="decimal" autocomplete="off" data-lado="{{ $lado['clave'] }}" x-model="ahora.{{ $lado['clave'] }}" x-on:keydown.enter.prevent="guardar()"></span>
                        </label>
                        <div class="ct-dictamen ct-num" x-bind:class="tono(@js($lado['clave']))" x-text="dice(@js($lado['clave']))" role="status"></div>
                    </div>
                @endforeach
            </div>

            <label class="ct-pregunta">
                ¿Qué pasó?
                <textarea class="ct-campo" rows="2" maxlength="300" x-model="ahora.notas"></textarea>
            </label>

            <div class="ct-pie">
                <button type="button" class="ct-cancelar" x-on:click="$wire.unmountAction()">Cancelar</button>
                <button type="button" class="ct-enviar" x-bind:disabled="!! falta() || enviando" x-on:click="guardar()"
                    x-text="enviando ? 'Guardando…' : (falta() ?? @js($revisor === '' ? 'Guardar la corrección' : 'Guardar y avisarle a '.$revisor))">Guardar la corrección</button>
            </div>
        </div>
    @endif
</x-dynamic-component>
