{{--
    La cotización adentro de un modal, lista para imprimir (3-dic-2026).

    Es el mismo visor de la factura —ver `facturas/modal.blade.php`, que
    explica el porqué de cada decisión—: la hoja va en un IFRAME porque es
    un documento completo con su tamaño carta, se dibuja a 816 px y se
    encoge con `scale()` hasta lo que quepa, y se imprime con
    `contentWindow.print()` para no mandar el panel entero a la impresora.

    ⚠️ El CSS va acá adentro: el del panel viene precompilado y las clases
    de Tailwind que no usa no existen (§9.A7).
--}}
<div
    x-data="{
        ANCHO: 816,
        escala: 1,
        alto: 1056,
        desplazamiento: 0,
        observador: null,

        init() {
            this.$nextTick(() => this.ajustar());

            if (window.ResizeObserver && this.$refs.marco) {
                this.observador = new ResizeObserver(() => this.ajustar());
                this.observador.observe(this.$refs.marco);
            }
        },

        destroy() {
            this.observador?.disconnect();
        },

        ajustar() {
            const marco = this.$refs.marco;

            if (! marco || marco.clientWidth === 0) {
                return;
            }

            this.escala = Math.min(1, marco.clientWidth / this.ANCHO);
            this.alto = marco.clientHeight / this.escala;
            this.desplazamiento = Math.max(0, (marco.clientWidth - this.ANCHO * this.escala) / 2);
        },

        imprimir() {
            const marco = this.$refs.papel;

            if (! marco?.contentWindow) {
                return;
            }

            marco.contentWindow.focus();
            marco.contentWindow.print();
        },
    }"
    class="sihla-vista-cotizacion"
>
    <style>
        .sihla-vista-cotizacion { display: flex; flex-direction: column; gap: .75rem; }
        .sihla-vista-cotizacion .sihla-acciones { display: flex; justify-content: flex-end; }
        .sihla-vista-cotizacion .sihla-marco {
            position: relative;
            overflow: hidden;
            width: 100%;
            height: min(72vh, 1100px);
            border-radius: .75rem;
            border: 1px solid rgb(228 228 231);
            background: rgb(244 244 245);
        }
        .dark .sihla-vista-cotizacion .sihla-marco {
            border-color: rgb(63 63 70);
            background: rgb(24 24 27);
        }
        .sihla-vista-cotizacion .sihla-papel {
            position: absolute;
            top: 0;
            left: 0;
            border: 0;
            background: rgb(255 255 255);
            transform-origin: top left;
            box-shadow: 0 1px 3px rgb(0 0 0 / .12), 0 8px 24px rgb(0 0 0 / .08);
        }
    </style>

    <div class="sihla-acciones">
        <x-filament::button icon="heroicon-o-printer" x-on:click="imprimir()">
            Imprimir
        </x-filament::button>
    </div>

    <div class="sihla-marco" x-ref="marco">
        <iframe
            x-ref="papel"
            src="{{ route('presupuestos.imprimir', ['presupuesto' => $presupuesto, 'incrustada' => 1]) }}"
            title="Cotización {{ $presupuesto->numero }}"
            class="sihla-papel"
            :style="`width: ${ANCHO}px; height: ${alto}px; transform: translateX(${desplazamiento}px) scale(${escala});`"
        ></iframe>
    </div>
</div>
