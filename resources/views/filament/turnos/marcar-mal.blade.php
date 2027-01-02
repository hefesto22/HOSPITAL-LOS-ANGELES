{{--
    «¿Qué está mal?»: lo que pasó en ese corte a la vista, los motivos más
    comunes a un toque y el texto que va a leer quien lo cerró.

    El botón es de esta vista y no del pie de Filament: dice a quién le
    avisa y se enciende al escribir, sin ir al servidor.
--}}
@php
    use App\Domain\ValueObjects\Decimal;

    $ruta = $getStatePath();
    $dinero = fn (?string $monto): string => 'L '.number_format((float) ($monto ?? 0), 2);
    $dice = function (?string $diferencia) use ($dinero): array {
        $monto = Decimal::de($diferencia ?? '0');

        return match (true) {
            $monto->esCero()     => ['Cuadró', 'ct-verde'],
            $monto->esNegativo() => ['Faltan '.$dinero(Decimal::cero()->restar($monto)->redondeado(2)), 'ct-rojo'],
            default              => ['Sobran '.$dinero($monto->redondeado(2)), 'ct-ambar'],
        };
    };
    [$gaveta, $tonoDeLaGaveta] = $dice($turno?->diferencia);
    [$pos, $tonoDelPos] = $dice($turno?->tarjeta_diferencia);
    $quien = trim(explode(' ', trim((string) $turno?->cerradoPor?->name))[0]);
    $quien = $quien === '' ? 'quien lo cerró' : $quien;
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @if ($turno)
        <div
            class="ct"
            x-data="{
                nota: $wire.{{ $applyStateBindingModifiers("\$entangle('{$ruta}')") }},
                enviando: false,
                texto() { return String(this.nota ?? '') },
                falta() { return this.texto().trim().length < 10 },
                tiene(motivo) { return this.texto().toUpperCase().includes(motivo) },
                poner(motivo) {
                    const antes = this.texto().trim();
                    this.nota = this.tiene(motivo)
                        ? antes.toUpperCase().replace(motivo + '.', '').replace(motivo, '').replace(/\s{2,}/g, ' ').trim()
                        : (antes === '' ? '' : antes.replace(/\.?$/, '. ')) + motivo + '. ';
                    this.$refs.nota.focus();
                },
                async avisar() {
                    if (this.falta() || this.enviando) return;
                    this.enviando = true;
                    try { await this.$wire.callMountedAction() } finally { this.enviando = false }
                },
            }"
            x-init="setTimeout(() => $refs.nota.focus(), 250)"
        >
            <div class="ct-dos">
                <div class="ct-dato">
                    <div><b>Gaveta</b><b class="{{ $tonoDeLaGaveta }}">{{ $gaveta }}</b></div>
                    <small>Tenía que haber {{ $dinero($turno->efectivo_esperado) }}<br>Contó {{ $dinero($turno->efectivo_contado) }}</small>
                </div>
                @if ($turno->tarjeta_pos !== null)
                    <div class="ct-dato">
                        <div><b>POS</b><b class="{{ $tonoDelPos }}">{{ $pos }}</b></div>
                        <small>Cobrado con tarjeta {{ $dinero($turno->tarjeta_esperada) }}<br>Escribió {{ $dinero($turno->tarjeta_pos) }}</small>
                    </div>
                @endif
            </div>

            @if (filled($turno->notas_cierre))
                <p class="ct-explico">Explicó: {{ $turno->notas_cierre }}</p>
            @endif

            <div class="ct-motivos" role="group" aria-label="Motivos más comunes">
                @foreach (['No cuadra el efectivo', 'No cuadra el POS', 'Falta explicar la diferencia', 'Falta el papel del POS'] as $motivo)
                    <button type="button" x-on:click="poner(@js(mb_strtoupper($motivo)))" x-bind:class="tiene(@js(mb_strtoupper($motivo))) && 'ct-si'" x-bind:aria-pressed="tiene(@js(mb_strtoupper($motivo)))">{{ $motivo }}</button>
                @endforeach
            </div>

            <textarea class="ct-campo" rows="3" maxlength="300" placeholder="Qué tiene que revisar" aria-label="Qué tiene que revisar" x-ref="nota" x-model="nota"></textarea>

            <div class="ct-pie">
                <button type="button" class="ct-cancelar" x-on:click="$wire.unmountAction()">Cancelar</button>
                <button type="button" class="ct-enviar ct-enviar-rojo" x-bind:disabled="falta() || enviando" x-on:click="avisar()"
                    x-text="enviando ? 'Avisando…' : (falta() ? 'Escribí qué está mal' : @js('Avisarle a '.$quien))">Avisarle a {{ $quien }}</button>
            </div>
        </div>
    @endif
</x-dynamic-component>
