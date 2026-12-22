{{--
    Las correcciones de una factura emitida (ADR-0010): quién, cuándo, por
    qué, y cada valor antes y después. La más nueva arriba.

    Las filas las arma `App\Support\CambiosDeLaFactura`. Estilos propios:
    el CSS del panel está precompilado (§9.A7).
--}}
<div class="sihla-correcciones">
    @foreach ($correcciones as $correccion)
        <section>
            <header>
                <strong>Corrección {{ $correccion['version'] }}</strong>
                <span>{{ $correccion['quien'] }} · {{ $correccion['cuando'] }}</span>
            </header>

            <p>{{ $correccion['motivo'] }}</p>

            <table>
                <thead>
                    <tr><th>Qué cambió</th><th>Antes</th><th>Ahora</th></tr>
                </thead>
                <tbody>
                    @foreach ($correccion['cambios'] as $cambio)
                        <tr>
                            <td>{{ $cambio['que'] }}</td>
                            <td class="sihla-antes">{{ $cambio['antes'] }}</td>
                            <td class="sihla-ahora">{{ $cambio['ahora'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
    @endforeach
</div>

<style>
    .sihla-correcciones {
        --linea: rgb(9 9 11 / .08);
        --tenue: rgb(113 113 122);

        display: flex; flex-direction: column; gap: 1.75rem; font-size: .8125rem;
    }
    .dark .sihla-correcciones { --linea: rgb(255 255 255 / .1); --tenue: rgb(161 161 170); }
    .sihla-correcciones header { display: flex; flex-wrap: wrap; gap: .25rem .75rem; align-items: baseline; }
    .sihla-correcciones header strong { font-size: .9375rem; }
    .sihla-correcciones header span, .sihla-correcciones th { color: var(--tenue); }
    .sihla-correcciones p { margin: .35rem 0 .75rem; white-space: pre-line; }
    .sihla-correcciones table { width: 100%; border-collapse: collapse; }
    .sihla-correcciones th { padding: .4rem .75rem .4rem 0; text-align: left; font-size: .75rem; font-weight: 500; }
    .sihla-correcciones td {
        padding: .5rem .75rem .5rem 0; vertical-align: top; white-space: pre-line;
        border-top: 1px solid var(--linea); font-variant-numeric: tabular-nums;
    }
    .sihla-antes { color: var(--tenue); }
    .sihla-ahora { font-weight: 600; }
</style>
