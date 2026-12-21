{{--
    Historial de un producto en Existencias (21-dic-2026): lo último que
    pasó con él en los estantes de quien mira, y lo contado que espera el
    cierre del conteo. «Deshacer» se monta encima de este modal: la acción
    está registrada en la acción padre (Existencias, «historial»).
--}}
<div class="hp">
    @if ($contado !== [])
        <div class="hp-bloque">
            <p class="hp-titulo">Contado, esperando que se cierre el conteo</p>
            <ul class="hp-lista">
                @foreach ($contado as $fila)
                    <li class="hp-fila">
                        <span class="hp-signo hp-signo-conteo">≈</span>
                        <div class="hp-cuerpo">
                            <p class="hp-que">Contó {{ $fila['contado'] }}@if ($fila['lote']) · lote {{ $fila['lote'] }}@endif</p>
                            @if ($fila['notas'])
                                <p class="hp-detalle">{{ $fila['notas'] }}</p>
                            @endif
                            <p class="hp-gente">{{ $fila['cuando'] }} · {{ $fila['quien'] }} · el sistema decía {{ $fila['sistema'] }} · conteo #{{ $fila['conteo'] }}</p>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="hp-bloque">
        <p class="hp-titulo">Movimientos</p>

        @if ($movimientos === [])
            <p class="hp-vacio">Todavía no hay movimientos de este producto en tus estantes.</p>
        @else
            <ul class="hp-lista">
                @foreach ($movimientos as $m)
                    <li class="hp-fila">
                        <span @class(['hp-signo', 'hp-signo-entra' => $m['entra'], 'hp-signo-sale' => ! $m['entra']])>{{ $m['entra'] ? '+' : '−' }}</span>
                        <div class="hp-cuerpo">
                            <p class="hp-que">
                                {{ $m['que'] }} · <strong>{{ $m['cantidad'] }}</strong>
                                @if ($m['lote']) · lote {{ $m['lote'] }}@endif
                                @if ($m['deshecha']) <span class="hp-marca">deshecha</span>@endif
                            </p>
                            @if ($m['detalle'] !== '')
                                <p class="hp-detalle">{{ $m['detalle'] }}</p>
                            @endif
                            <p class="hp-gente">{{ $m['cuando'] }} · {{ $m['quien'] }} · {{ $m['almacen'] }} · quedaron {{ $m['saldo'] }}</p>
                        </div>
                        @if ($m['deshacer'] && $m['linea'] !== null)
                            <button
                                type="button"
                                class="hp-boton"
                                wire:click="mountAction('deshacerBaja', { linea: {{ $m['linea'] }} })"
                                wire:loading.attr="disabled"
                            >Deshacer</button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <style>
        .hp { display: flex; flex-direction: column; gap: 1.25rem; }
        .hp-titulo { font-size: .8125rem; font-weight: 600; color: rgb(113 113 122); margin-bottom: .5rem; }
        .hp-lista { display: flex; flex-direction: column; }
        .hp-fila {
            display: flex; align-items: flex-start; gap: .75rem; padding: .625rem 0;
            border-top: 1px solid rgb(9 9 11 / .06);
        }
        .dark .hp-fila { border-top-color: rgb(255 255 255 / .06); }
        .hp-signo {
            display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0;
            width: 1.75rem; height: 1.75rem; border-radius: 999px; font-weight: 700;
            background: rgb(244 244 245); color: rgb(82 82 91);
        }
        .hp-signo-entra { background: rgb(220 252 231); color: rgb(21 128 61); }
        .hp-signo-sale { background: rgb(254 226 226); color: rgb(185 28 28); }
        .hp-signo-conteo { background: rgb(254 243 199); color: rgb(146 64 14); }
        .dark .hp-signo { background: rgb(255 255 255 / .06); color: rgb(212 212 216); }
        .dark .hp-signo-entra { background: rgb(74 222 128 / .12); color: rgb(134 239 172); }
        .dark .hp-signo-sale { background: rgb(248 113 113 / .12); color: rgb(252 165 165); }
        .dark .hp-signo-conteo { background: rgb(251 191 36 / .12); color: rgb(253 230 138); }
        .hp-cuerpo { flex: 1; min-width: 0; }
        .hp-que { font-size: .875rem; font-weight: 500; }
        .hp-detalle { font-size: .8125rem; color: rgb(82 82 91); margin-top: .125rem; }
        .dark .hp-detalle { color: rgb(212 212 216); }
        .hp-gente { font-size: .75rem; color: rgb(113 113 122); margin-top: .125rem; }
        .hp-marca {
            display: inline-block; margin-left: .375rem; padding: .05rem .45rem; border-radius: 999px;
            font-size: .6875rem; font-weight: 600; background: rgb(244 244 245); color: rgb(82 82 91);
        }
        .hp-vacio { font-size: .875rem; color: rgb(113 113 122); }
        .hp-boton {
            flex-shrink: 0; padding: .3rem .7rem; border-radius: .5rem; font-size: .8125rem; font-weight: 600;
            color: rgb(185 28 28); box-shadow: inset 0 0 0 1px rgb(185 28 28 / .35);
        }
        .hp-boton:hover { background: rgb(254 226 226); }
        .dark .hp-boton { color: rgb(252 165 165); box-shadow: inset 0 0 0 1px rgb(252 165 165 / .35); }
        .dark .hp-boton:hover { background: rgb(248 113 113 / .12); }
    </style>
</div>
