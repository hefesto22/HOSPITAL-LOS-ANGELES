{{--
    El resumen del presupuesto, en una franja arriba de todo (12-oct-2026).

    Lo que se mira mientras se cotiza, en UNA fila: cuánto va y en qué
    estado está, contra qué tope de la plantilla —con la barra y el aviso
    si se pasa—, y, ya agregado a la cuenta, cuánto se consumió con el
    color del semáforo (ADR-0008: avisa, no bloquea).

    Las casillas se reparten el ancho y bajan de renglón solas en el
    celular; las líneas entre ellas son el fondo del contenedor asomando
    por el espacio de 1 px, así quedan bien también cuando se apilan. Por
    eso todas crecen: una que no creciera dejaría asomar el fondo gris al
    quedar sola en su renglón.

    La primera casilla dice también cuánto se le cobra a la familia, si
    se acordó, y cómo se llega: lo que ponen los renglones más la holgura
    que completa. El botón abre el formulario de la página
    (`EditPresupuesto::acordarMontoAction`).

    ⚠️ Estilos propios: el CSS del panel viene precompilado y las clases
    de Tailwind que el panel no usa no existen (§9.A7).
--}}
<div class="psr">
    <div class="psr-casilla psr-casilla-total">
        <div class="psr-cabeza">
            <span class="psr-rotulo">{{ $rotulo }}</span>
            @unless ($seguimiento)
                <span class="psr-estado" style="--c: {{ $colorEstado }}">{{ $estado }}</span>
            @endunless
        </div>
        <strong class="psr-grande">L {{ $total }}</strong>

        @if ($acuerdo && $acuerdo['pasa'])
            <span class="psr-aviso">Se acordó L {{ $acuerdo['monto'] }}: los renglones se pasan por L {{ $acuerdo['exceso'] }}</span>
        @elseif ($acuerdo && $acuerdo['falta'])
            <span class="psr-aviso">Se acordó L {{ $acuerdo['monto'] }}: faltan L {{ $acuerdo['falta'] }}</span>
        @elseif ($acuerdo && $acuerdo['complemento'])
            <span class="psr-nota">Renglones L {{ $acuerdo['renglones'] }} <span class="psr-entero">+ {{ $acuerdo['nombre'] }} L {{ $acuerdo['complemento'] }}</span></span>
        @elseif ($acuerdo)
            <span class="psr-nota">Los renglones llegan justo a lo acordado</span>
        @else
            <span class="psr-nota">{{ $renglones }} {{ $renglones === 1 ? 'renglón' : 'renglones' }}</span>
        @endif

        @if ($puedeAcordar)
            <button type="button" class="psr-boton" wire:click="mountAction('acordarMonto')">
                {{ $acuerdo ? 'Cambiar lo que se le cobra' : 'Fijar cuánto se le cobra' }}
            </button>
        @endif
    </div>

    {{--
        Lo que se va a pagar de verdad (Mauricio, 21-dic-2026): el total
        menos el descuento de ley de la tercera o cuarta edad, y con seguro
        cuánto pone él y cuánto el paciente. Sale de
        `ProyectorDeLaCotizacion`, la misma cuenta que va a hacer la cuenta.
    --}}
    @if ($aPagar)
        <div class="psr-casilla psr-casilla-total psr-casilla-pagar">
            <span class="psr-rotulo">{{ $aPagar['rotulo'] }}</span>
            <strong class="psr-grande">L {{ $aPagar['monto'] }}</strong>
            @if ($aPagar['ley'])
                <span class="psr-nota psr-ley">Descuento de ley ({{ $aPagar['edad'] }}) − L {{ $aPagar['ley'] }}</span>
            @endif
            @if ($aPagar['seguro'])
                <span class="psr-nota">{{ $aPagar['seguro'] }} cubre L {{ $aPagar['cubre'] }}</span>
            @endif
            @if ($aPagar['nota'])
                <span class="psr-nota">{{ $aPagar['nota'] }}</span>
            @endif
        </div>
    @endif

    {{--
        Vigente · Enviado · Anulado (Mauricio, 3-dic-2026). Cada botón abre
        la acción de la página que hace el cambio; el que está puesto y los
        de una anulada no hacen nada. Las acciones las arma
        `PresupuestoForm::seguimiento()`: acá no se decide nada.
    --}}
    @if ($seguimiento)
        <div class="psr-casilla psr-casilla-estado">
            <span class="psr-rotulo">Estado</span>
            <div class="psr-segmentos" role="group" aria-label="Estado de la cotización">
                @foreach ($seguimiento['opciones'] as $opcion)
                    <button
                        type="button"
                        @class(['psr-segmento', 'es-el-actual' => $opcion['actual']])
                        style="--c: {{ $opcion['color'] }}"
                        @if ($opcion['accion'])
                            wire:click="mountAction('{{ $opcion['accion'] }}')"
                        @else
                            disabled
                        @endif
                        @if ($opcion['actual'])
                            aria-pressed="true"
                        @endif
                    >{{ $opcion['etiqueta'] }}</button>
                @endforeach
            </div>
            @if ($seguimiento['nota'])
                <span class="psr-nota">{{ $seguimiento['nota'] }}</span>
            @endif
        </div>
    @endif

    {{--
        La edad (21-dic-2026): de quien no está registrado se elige con un
        clic y la cotización vuelve a hacer la cuenta; la del paciente sale
        de su ficha y solo se lee.
    --}}
    <div class="psr-casilla psr-casilla-estado">
        <span class="psr-rotulo">Edad</span>
        @if ($edad['opciones'])
            <div class="psr-segmentos" role="group" aria-label="Edad de quien pide la cotización">
                @foreach ($edad['opciones'] as $opcion)
                    <button
                        type="button"
                        @class(['psr-segmento', 'es-el-actual' => $opcion['actual']])
                        style="--c: {{ $opcion['actual'] && $opcion['valor'] !== 'normal' ? '#7c3aed' : '#52525b' }}"
                        @if ($opcion['accion'])
                            wire:click="mountAction('cambiarEdad', { rango: '{{ $opcion['valor'] }}' })"
                        @else
                            disabled
                        @endif
                        @if ($opcion['actual'])
                            aria-pressed="true"
                        @endif
                    >{{ $opcion['etiqueta'] }}</button>
                @endforeach
            </div>
        @else
            <strong class="psr-mediana">{{ $edad['etiqueta'] }}</strong>
        @endif
        @if ($edad['nota'])
            <span class="psr-nota">{{ $edad['nota'] }}</span>
        @endif
    </div>

    @if ($tope)
        <div class="psr-casilla psr-casilla-ancha">
            <div class="psr-cabeza">
                <span class="psr-rotulo" title="Tope de {{ $tope['plantilla'] }}">Tope de {{ $tope['plantilla'] }}</span>
                <span class="psr-cifra">L {{ $tope['tope'] }}</span>
            </div>
            <div class="psr-barra" style="--c: {{ $tope['excede'] ? '#dc2626' : '#0284c7' }}">
                <i style="width: {{ $tope['porcentaje'] }}%"></i>
            </div>
            @if ($tope['excede'])
                <span class="psr-aviso">Se pasa por L {{ $tope['exceso'] }} · se puede emitir igual</span>
            @else
                <span class="psr-nota">Va en el {{ $tope['porcentaje'] }} % del tope</span>
            @endif
        </div>
    @endif

    @if ($consumo)
        <div class="psr-casilla psr-casilla-ancha">
            <div class="psr-cabeza">
                <span class="psr-rotulo">Consumido en la cuenta</span>
                <span class="psr-cifra">L {{ $consumo['consumido'] }}</span>
            </div>
            <div class="psr-barra" style="--c: {{ $consumo['color'] }}">
                <i style="width: {{ $consumo['porcentaje'] }}%"></i>
            </div>
            <span class="psr-nota">
                {{ $consumo['porcentaje'] }} % de lo presupuestado
                @if ($consumo['cuenta'])
                    <span class="psr-entero">· {{ $consumo['cuenta'] }}</span>
                @endif
            </span>
        </div>
    @endif

    @if ($vence)
        <div class="psr-casilla psr-casilla-chica">
            <span class="psr-rotulo">Vale hasta</span>
            <strong class="psr-mediana">{{ $vence }}</strong>
        </div>
    @endif
</div>

<style>
    .psr {
        display: flex; flex-wrap: wrap; gap: 1px;
        border-radius: .75rem; overflow: hidden;
        background: rgb(228 228 231);
        box-shadow: 0 0 0 1px rgb(228 228 231), 0 1px 2px rgb(0 0 0 / .04);
    }
    .psr-casilla {
        flex: 1 1 11rem; min-width: 0;
        display: flex; flex-direction: column; justify-content: center; gap: .3rem;
        padding: .7rem 1rem; background: #fff;
    }
    .psr-casilla-total { flex: 1 1 13rem; }
    .psr-casilla-ancha { flex: 2 1 15rem; }
    .psr-casilla-chica { flex: 1 1 9rem; }
    .psr-casilla-estado { flex: 1 1 15rem; }

    /* Los tres botones pegados, como un interruptor de tres posiciones. */
    .psr-segmentos {
        display: inline-flex; align-self: flex-start; border-radius: .55rem; overflow: hidden;
        box-shadow: inset 0 0 0 1px rgb(212 212 216);
    }
    .psr-segmento {
        padding: .32rem .8rem; border: 0; cursor: pointer; font-family: inherit;
        font-size: .78rem; font-weight: 600; line-height: 1.2;
        color: rgb(82 82 91); background: transparent;
    }
    .psr-segmento + .psr-segmento { box-shadow: inset 1px 0 0 rgb(212 212 216); }
    .psr-segmento:hover:not(:disabled) { color: var(--c); background: color-mix(in srgb, var(--c) 8%, transparent); }
    .psr-segmento:disabled { cursor: default; }
    .psr-segmento:disabled:not(.es-el-actual) { opacity: .45; }
    .psr-segmento.es-el-actual { color: #fff; background: var(--c); }
    .psr-cabeza { display: flex; align-items: center; justify-content: space-between; gap: .6rem; }
    .psr-rotulo {
        font-size: .68rem; font-weight: 600; letter-spacing: .06em; text-transform: uppercase;
        color: rgb(113 113 122); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    }
    .psr-estado {
        flex: none; font-size: .72rem; font-weight: 600; padding: .1rem .55rem; border-radius: 999px;
        color: var(--c); background: color-mix(in srgb, var(--c) 12%, transparent);
        box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--c) 35%, transparent);
    }
    .psr-grande { font-size: 1.45rem; line-height: 1.1; font-weight: 700; color: rgb(24 24 27); font-variant-numeric: tabular-nums; }
    .psr-mediana { font-size: 1rem; line-height: 1.2; font-weight: 600; color: rgb(39 39 42); font-variant-numeric: tabular-nums; }
    .psr-cifra { flex: none; font-size: .875rem; font-weight: 600; color: rgb(39 39 42); font-variant-numeric: tabular-nums; }
    .psr-nota { font-size: .76rem; color: rgb(113 113 122); }
    .psr-entero { white-space: nowrap; }
    .psr-boton {
        align-self: flex-start; margin-top: .15rem;
        font-size: .75rem; font-weight: 600; line-height: 1.2;
        padding: .3rem .7rem; border: 0; border-radius: .5rem; cursor: pointer; font-family: inherit;
        color: #b45309; background: color-mix(in srgb, #d97706 10%, transparent);
        box-shadow: inset 0 0 0 1px color-mix(in srgb, #d97706 35%, transparent);
    }
    .psr-boton:hover { background: color-mix(in srgb, #d97706 18%, transparent); }
    .psr-aviso { font-size: .76rem; font-weight: 500; color: rgb(185 28 28); }
    .psr-barra { height: .45rem; border-radius: 999px; background: rgb(228 228 231); overflow: hidden; }
    .psr-barra i { display: block; height: 100%; border-radius: 999px; background: var(--c); }

    /* Lo que se va a pagar con la ley encima: verde, y la rebaja en violeta (21-dic-2026). */
    .psr-casilla-pagar .psr-grande { color: #047857; }
    .psr-ley { font-weight: 600; color: #6d28d9; }

    .dark .psr { background: rgb(255 255 255 / .1); box-shadow: 0 0 0 1px rgb(255 255 255 / .1); }
    .dark .psr-casilla { background: rgb(24 24 27); }
    .dark .psr-grande { color: rgb(250 250 250); }
    .dark .psr-mediana,
    .dark .psr-cifra { color: rgb(228 228 231); }
    .dark .psr-barra { background: rgb(255 255 255 / .1); }
    .dark .psr-aviso { color: rgb(252 165 165); }
    .dark .psr-boton { color: #fbbf24; }
    .dark .psr-segmentos { box-shadow: inset 0 0 0 1px rgb(255 255 255 / .15); }
    .dark .psr-segmento { color: rgb(212 212 216); }
    .dark .psr-segmento + .psr-segmento { box-shadow: inset 1px 0 0 rgb(255 255 255 / .15); }
    .dark .psr-segmento.es-el-actual { color: #fff; }
    .dark .psr-casilla-pagar .psr-grande { color: #34d399; }
    .dark .psr-ley { color: #c4b5fd; }
</style>
