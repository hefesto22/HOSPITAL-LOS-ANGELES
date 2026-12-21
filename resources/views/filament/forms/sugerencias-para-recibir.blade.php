{{--
    La lista que sale debajo del buscador de «Recibir mercadería» mientras
    se escribe (Mauricio, 21-dic-2026: «al buscar por nombre no funciona,
    mejorémoslo más profesional»).

    · El campo avisa cada pausa del teclado con un evento; la lista le
      pregunta al servidor sin volver a pintar la pantalla
      (`CreateRecepcion::sugerenciasParaRecibir`, renderless) y dibuja lo
      que vuelve.
    · ↑ ↓ mueven la marca, Enter agrega el marcado, Esc cierra. Con el
      mouse o el dedo: tocar uno.
    · Elegir le manda el CÓDIGO al escaneo de siempre, que abre la línea.
      Un código exacto, o un Enter que llega antes de que la lista busque
      —la pistola—, va tal cual al escaneo.
    · Lo escrito vive en el navegador (el campo no tiene `wire:model`): al
      mandar se borra, y si el servidor no lo resolvió lo devuelve con
      `sihla-recibir-buscar` para afinarlo.

    ⚠️ `wire:ignore`: las filas las dibuja Alpine, no el servidor. Sin esto
    cada respuesta de Livewire —agregar una línea, cambiar el almacén—
    borraba la lista a medio elegir.

    ⚠️ Estilos propios: el CSS del panel está precompilado (§9.A7), y en
    Filament 5 sus variables traen `oklch(…)` (§9.M28). Los colores por
    tipo son los del buscador de la cuenta.
--}}
@php
    $ruta = \Illuminate\Support\Str::beforeLast($getStatePath(), '.').'.escaneo';

    $iconos = [];

    foreach (\App\Domain\Enums\TipoItem::cases() as $tipoDeItem) {
        $iconos[$tipoDeItem->value] = svg($tipoDeItem->icono(), 'sihla-sug-svg')->toHtml();
    }

    $alpine = <<<'JS'
{
    ruta: '',
    iconos: {},
    campo: null,
    texto: '',
    resultados: [],
    directo: false,
    hayMas: false,
    deOtraArea: null,
    activo: 0,
    cargando: false,
    buscado: false,
    pedido: 0,
    ignorar: null,

    init() {
        this.ruta = this.$el.dataset.ruta || '';
        this.campo = document.getElementById(this.ruta);
        try { this.iconos = JSON.parse(this.$el.dataset.iconos || '{}'); } catch (e) { this.iconos = {}; }
    },

    get abierta() {
        return this.cargando || this.buscado;
    },

    valorDelCampo(porDefecto) {
        return this.campo ? String(this.campo.value || '').trim() : porDefecto;
    },

    async escribir(detalle, forzar) {
        if (detalle && detalle.campo) { this.campo = detalle.campo; }
        const t = this.valorDelCampo(String((detalle && detalle.texto) || '').trim());

        if (! forzar && t !== '' && t === this.ignorar) { return; }
        this.ignorar = null;

        if (t.length < 2) { this.limpiar(); return; }

        const n = ++this.pedido;
        this.cargando = true;

        let r = null;
        try { r = await this.$wire.sugerenciasParaRecibir(t); } catch (e) { r = null; }

        if (n !== this.pedido) { return; }
        this.cargando = false;

        if (! r || this.valorDelCampo(t) !== t) { return; }

        this.texto = t;
        this.resultados = Array.isArray(r.resultados) ? r.resultados : [];
        this.directo = !! r.directo;
        this.hayMas = !! r.hay_mas;
        this.deOtraArea = r.de_otra_area || null;
        this.activo = 0;
        this.buscado = true;
    },

    limpiar() {
        this.pedido++;
        this.texto = '';
        this.resultados = [];
        this.directo = false;
        this.hayMas = false;
        this.deOtraArea = null;
        this.activo = 0;
        this.cargando = false;
        this.buscado = false;
    },

    tecla(cual) {
        if (cual === 'esc') { this.limpiar(); return; }

        const total = this.resultados.length;
        if (total === 0) { return; }

        if (cual === 'abajo') { this.activo = (this.activo + 1) % total; }
        if (cual === 'arriba') { this.activo = (this.activo - 1 + total) % total; }

        this.$nextTick(() => {
            const fila = this.$refs.lista ? this.$refs.lista.querySelector('[data-activo="si"]') : null;
            if (fila) { fila.scrollIntoView({ block: 'nearest' }); }
        });
    },

    enter(detalle) {
        if (detalle && detalle.campo) { this.campo = detalle.campo; }
        const t = String((detalle && detalle.texto) || '').trim();
        if (t === '') { return; }

        if (! this.directo && this.texto === t && this.resultados.length > 0) {
            this.elegir(this.activo);
            return;
        }

        this.mandar(t);
    },

    elegir(i) {
        const r = this.resultados[i];
        if (r && r.codigo) { this.mandar(r.codigo); }
    },

    mandar(t) {
        this.limpiar();
        this.ignorar = t;
        if (this.campo) { this.campo.value = ''; this.campo.focus(); }
        this.$wire.set(this.ruta, t);
    },

    async devolver(detalle) {
        const t = String((detalle && detalle.texto) || '');
        if (this.campo) { this.campo.value = t; this.campo.focus(); }
        await this.escribir({ texto: t }, true);
    },

    titulo() {
        const n = this.resultados.length;
        return (n === 1 ? '1 producto' : n + ' productos') + ' con «' + this.texto + '»';
    },

    icono(tipo) {
        return this.iconos[tipo] || this.iconos.otro || '';
    },

    partes(nombre) {
        const original = String(nombre || '');
        const plano = (s) => s.split('').map((c) => c.normalize('NFD').charAt(0).toUpperCase()).join('');
        const base = plano(original);
        const palabras = plano(this.texto).split(/\s+/).filter((p) => p.length >= 2);
        const marca = new Array(original.length).fill(false);

        palabras.forEach((p) => {
            let desde = base.indexOf(p);
            while (desde !== -1) {
                for (let k = desde; k < desde + p.length; k++) { marca[k] = true; }
                desde = base.indexOf(p, desde + p.length);
            }
        });

        const partes = [];
        let actual = null;
        for (let k = 0; k < original.length; k++) {
            if (! actual || actual.m !== marca[k]) { actual = { t: '', m: marca[k] }; partes.push(actual); }
            actual.t += original[k];
        }

        return partes;
    },
}
JS;
@endphp

<div
    wire:ignore
    class="sihla-sug-raiz"
    data-ruta="{{ $ruta }}"
    data-iconos="{{ json_encode($iconos) }}"
    x-data="{{ $alpine }}"
    x-on:sihla-recibir-escribe.window="escribir($event.detail, false)"
    x-on:sihla-recibir-buscar.window="devolver($event.detail)"
    x-on:sihla-recibir-enter.window="enter($event.detail)"
    x-on:sihla-recibir-tecla.window="tecla($event.detail.tecla)"
>
    <style>
        .sihla-sug {
            margin-top: -.25rem;
            border-radius: .75rem;
            background: rgb(255 255 255);
            box-shadow: 0 0 0 1px rgb(9 9 11 / .08), 0 10px 24px -12px rgb(9 9 11 / .25);
            overflow: hidden;
        }
        .sihla-sug-cabeza {
            display: flex; align-items: center; justify-content: space-between; gap: .75rem;
            padding: .5rem .875rem;
            border-bottom: 1px solid rgb(9 9 11 / .06);
            font-size: .75rem; color: rgb(113 113 122);
        }
        .sihla-sug-titulo { font-weight: 600; color: rgb(63 63 70); min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .sihla-sug-teclas { display: inline-flex; align-items: center; gap: .25rem; white-space: nowrap; }
        .sihla-sug-teclas kbd {
            display: inline-flex; align-items: center; justify-content: center;
            min-width: 1.25rem; height: 1.25rem; padding: 0 .3rem;
            border-radius: .3rem; font: 600 .6875rem/1 ui-sans-serif, system-ui, sans-serif;
            color: rgb(63 63 70); background: rgb(244 244 245);
            box-shadow: inset 0 -1px 0 rgb(9 9 11 / .12), inset 0 0 0 1px rgb(9 9 11 / .08);
        }
        .sihla-sug-lista { max-height: 24rem; overflow-y: auto; padding: .25rem; }

        .sihla-sug-fila {
            --tipo: 113 113 122;
            position: relative;
            display: flex; align-items: center; gap: .75rem;
            width: 100%; padding: .5rem .625rem;
            border-radius: .5rem;
            text-align: left; color: rgb(9 9 11);
            cursor: pointer;
            transition: background-color .1s ease;
        }
        .sihla-sug-fila[data-activo='si'] {
            background: rgb(255 251 235);
            box-shadow: inset 3px 0 0 rgb(217 119 6);
        }
        .sihla-sug-fila[data-tipo='medicamento'] { --tipo: 5 150 105; }
        .sihla-sug-fila[data-tipo='insumo'] { --tipo: 13 148 136; }
        .sihla-sug-fila[data-tipo='estudio_laboratorio'] { --tipo: 2 132 199; }
        .sihla-sug-fila[data-tipo='estudio_imagen'] { --tipo: 79 70 229; }

        .sihla-sug-icono {
            flex: none; display: inline-flex; align-items: center; justify-content: center;
            width: 2.125rem; height: 2.125rem; border-radius: .5rem;
            color: rgb(var(--tipo));
            background: rgb(var(--tipo) / .1);
            box-shadow: inset 0 0 0 1px rgb(var(--tipo) / .18);
        }
        .sihla-sug-icono .sihla-sug-svg { width: 1.1rem; height: 1.1rem; }

        .sihla-sug-texto { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: .125rem; }
        .sihla-sug-nombre { font-size: .875rem; font-weight: 600; line-height: 1.3; }
        .sihla-sug-coincide { color: rgb(180 83 9); text-decoration: underline; text-decoration-color: rgb(217 119 6 / .5); text-underline-offset: 2px; }
        .sihla-sug-detalle {
            font-size: .75rem; line-height: 1.3; color: rgb(113 113 122);
            white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
        }
        .sihla-sug-codigo { font-variant-numeric: tabular-nums; font-weight: 600; color: rgb(82 82 91); }

        .sihla-sug-hay {
            flex: none; font-size: .75rem; font-weight: 600; white-space: nowrap;
            padding: .2rem .5rem; border-radius: 999px;
            color: rgb(4 120 87); background: rgb(16 185 129 / .1);
        }
        .sihla-sug-hay[data-cero='si'] { color: rgb(113 113 122); background: rgb(113 113 122 / .1); }

        .sihla-sug-enter {
            flex: none; visibility: hidden;
            display: inline-flex; align-items: center; justify-content: center;
            width: 1.5rem; height: 1.5rem; border-radius: .375rem;
            font-size: .8125rem; color: rgb(180 83 9); background: rgb(217 119 6 / .12);
        }
        .sihla-sug-fila[data-activo='si'] .sihla-sug-enter { visibility: visible; }

        .sihla-sug-pie { padding: .5rem .875rem; font-size: .75rem; color: rgb(113 113 122); border-top: 1px solid rgb(9 9 11 / .06); }
        .sihla-sug-vacio { padding: .875rem; font-size: .8125rem; color: rgb(82 82 91); }
        .sihla-sug-ajeno { color: rgb(180 83 9); }
        .sihla-sug-cargando { display: inline-flex; align-items: center; gap: .375rem; }
        .sihla-sug-punto { width: .375rem; height: .375rem; border-radius: 999px; background: rgb(217 119 6); animation: sihla-sug-late 1s ease-in-out infinite; }
        @keyframes sihla-sug-late { 50% { opacity: .25; } }

        @media (max-width: 40rem) {
            .sihla-sug-teclas { display: none; }
            .sihla-sug-fila { flex-wrap: wrap; }
            .sihla-sug-hay { margin-left: 2.875rem; }
            .sihla-sug-enter { display: none; }
        }

        .dark .sihla-sug {
            background: rgb(24 24 27);
            box-shadow: 0 0 0 1px rgb(255 255 255 / .1), 0 12px 28px -12px rgb(0 0 0 / .7);
        }
        .dark .sihla-sug-cabeza, .dark .sihla-sug-pie { border-color: rgb(255 255 255 / .08); color: rgb(161 161 170); }
        .dark .sihla-sug-titulo { color: rgb(228 228 231); }
        .dark .sihla-sug-teclas kbd { color: rgb(228 228 231); background: rgb(255 255 255 / .08); box-shadow: inset 0 -1px 0 rgb(0 0 0 / .4), inset 0 0 0 1px rgb(255 255 255 / .1); }
        .dark .sihla-sug-fila { color: rgb(244 244 245); }
        .dark .sihla-sug-fila[data-activo='si'] { background: rgb(251 191 36 / .09); box-shadow: inset 3px 0 0 rgb(251 191 36); }
        .dark .sihla-sug-icono { background: rgb(var(--tipo) / .16); box-shadow: inset 0 0 0 1px rgb(var(--tipo) / .3); color: color-mix(in oklab, rgb(var(--tipo)) 60%, white); }
        .dark .sihla-sug-coincide { color: rgb(251 191 36); text-decoration-color: rgb(251 191 36 / .5); }
        .dark .sihla-sug-detalle { color: rgb(161 161 170); }
        .dark .sihla-sug-codigo { color: rgb(212 212 216); }
        .dark .sihla-sug-hay { color: rgb(110 231 183); background: rgb(16 185 129 / .14); }
        .dark .sihla-sug-hay[data-cero='si'] { color: rgb(161 161 170); background: rgb(255 255 255 / .06); }
        .dark .sihla-sug-enter { color: rgb(251 191 36); background: rgb(251 191 36 / .14); }
        .dark .sihla-sug-vacio { color: rgb(212 212 216); }
        .dark .sihla-sug-ajeno { color: rgb(251 191 36); }
    </style>

    <div class="sihla-sug" x-show="abierta" x-cloak x-transition.opacity.duration.120ms>
        <div class="sihla-sug-cabeza">
            <span class="sihla-sug-titulo">
                <span class="sihla-sug-cargando" x-show="cargando &amp;&amp; resultados.length === 0">
                    <span class="sihla-sug-punto"></span> Buscando…
                </span>
                <span x-show="resultados.length > 0" x-text="titulo()"></span>
                <span x-show="buscado &amp;&amp; ! cargando &amp;&amp; resultados.length === 0">Sin resultados</span>
            </span>
            <span class="sihla-sug-teclas" x-show="resultados.length > 0">
                <kbd>↑</kbd><kbd>↓</kbd> moverse · <kbd>Enter</kbd> agregar · <kbd>Esc</kbd> cerrar
            </span>
        </div>

        <div class="sihla-sug-lista" x-ref="lista" role="listbox" x-show="resultados.length > 0">
            <template x-for="(r, i) in resultados" :key="r.id">
                <button
                    type="button"
                    role="option"
                    class="sihla-sug-fila"
                    :data-tipo="r.tipo"
                    :data-activo="i === activo ? 'si' : 'no'"
                    :aria-selected="i === activo ? 'true' : 'false'"
                    x-on:mousedown.prevent
                    x-on:mouseenter="activo = i"
                    x-on:click="elegir(i)"
                >
                    <span class="sihla-sug-icono" x-html="icono(r.tipo)"></span>
                    <span class="sihla-sug-texto">
                        <span class="sihla-sug-nombre"><template x-for="(p, j) in partes(r.nombre)" :key="j"><span :class="p.m ? 'sihla-sug-coincide' : ''" x-text="p.t"></span></template></span>
                        <span class="sihla-sug-detalle">
                            <span class="sihla-sug-codigo" x-text="r.codigo"></span><span x-text="' · ' + r.envases"></span><span x-show="r.area" x-text="' · ' + r.area"></span>
                        </span>
                    </span>
                    <span class="sihla-sug-hay" :data-cero="r.sin_existencia ? 'si' : 'no'" x-text="r.hay"></span>
                    <span class="sihla-sug-enter" aria-hidden="true">↵</span>
                </button>
            </template>
        </div>

        <p class="sihla-sug-vacio" x-show="buscado &amp;&amp; ! cargando &amp;&amp; resultados.length === 0">
            Nada con «<span x-text="texto"></span>» en lo que recibe tu área. Probá con menos letras o con el principio activo.
        </p>

        <p class="sihla-sug-pie" x-show="directo">Es un código del catálogo: Enter lo agrega con su envase.</p>
        <p class="sihla-sug-pie" x-show="hayMas &amp;&amp; ! directo">Hay más: escribí más letras para afinar.</p>
        <p class="sihla-sug-pie sihla-sug-ajeno" x-show="deOtraArea" x-text="deOtraArea"></p>
    </div>
</div>
