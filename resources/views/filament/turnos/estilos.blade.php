{{--
    Los cortes en «Turnos de caja» (2-ene-2027): los botones de cada fila y
    las ventanas de marcar mal, corregir y descargar. Estilos propios y
    colores literales: el CSS del panel está precompilado (§9.A7). Cada
    texto sobre su fondo pasa de 4.5:1, en claro y en oscuro.
--}}
<style>
    .ct, .ct-turno, .ct-revision, .ct-hojas {
        --ct-texto: #18181b; --ct-tenue: #52525b; --ct-fondo: #fff; --ct-suave: #f4f4f5; --ct-raya: #d4d4d8; --ct-borde: #a1a1aa;
        --ct-verde: #15803d; --ct-rojo: #b91c1c; --ct-ambar: #a16207; --ct-azul: #0369a1;
        --ct-verde-si: #16a34a; --ct-rojo-si: #dc2626; --ct-bien-fondo: #dcfce7; --ct-mal-fondo: #fee2e2; --ct-ojo-fondo: #fef3c7;
        color: var(--ct-texto); font-size: .875rem; line-height: 1.3rem;
    }
    .dark .ct, .dark .ct-turno, .dark .ct-revision, .dark .ct-hojas {
        --ct-texto: #fafafa; --ct-tenue: #d4d4d8; --ct-fondo: #27272a; --ct-suave: #27272a; --ct-raya: #3f3f46; --ct-borde: #52525b;
        --ct-verde: #4ade80; --ct-rojo: #f87171; --ct-ambar: #fbbf24; --ct-azul: #7dd3fc;
        --ct-verde-si: #14532d; --ct-rojo-si: #7f1d1d; --ct-bien-fondo: #14532d; --ct-mal-fondo: #450a0a; --ct-ojo-fondo: #422006;
    }

    .ct-verde { color: var(--ct-verde); font-weight: 600; }
    .ct-rojo { color: var(--ct-rojo); font-weight: 600; }
    .ct-ambar { color: var(--ct-ambar); font-weight: 600; }
    .ct-tenue { color: var(--ct-tenue); }
    .ct-num { font-variant-numeric: tabular-nums; }

    /* ── La fila ──
       La explicación va en renglones cortos: en la pantalla de 1366 del
       hospital, «Bien» y «Mal» tienen que verse sin correr la tabla. */
    .ct-celda { max-width: 9.25rem; }
    .ct-celda .fi-ta-text-description { font-size: .75rem; line-height: 1rem; overflow-wrap: anywhere; }
    .ct-turno { display: flex; align-items: center; gap: .35rem; padding: .5rem .75rem .5rem .35rem; }
    .ct-turno strong { display: block; font-weight: 600; white-space: nowrap; }
    .ct-turno small { display: block; color: var(--ct-tenue); font-size: .78rem; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .ct-icono { display: inline-flex; align-items: center; justify-content: center; flex: none; width: 2.5rem; height: 2.5rem; border-radius: .5rem; color: var(--ct-tenue); }
    button.ct-icono:hover { background: var(--ct-suave); color: var(--ct-texto); }
    .ct-icono svg { width: 1.25rem; height: 1.25rem; }

    .ct-revision { display: flex; flex-direction: column; align-items: stretch; gap: .35rem; width: 12.5rem; max-width: 100%; padding: .5rem .75rem; white-space: normal; }
    .ct-par { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .4rem; }
    .ct-par button { display: flex; align-items: center; justify-content: center; gap: .4rem; height: 2.5rem; border: 1px solid var(--ct-borde); border-radius: .55rem; font-weight: 600; transition: background-color .12s, border-color .12s; }
    .ct-par svg { width: .95rem; height: .95rem; }
    .ct-par .ct-bien svg { color: var(--ct-verde); }
    .ct-par .ct-mal svg { color: var(--ct-rojo); }
    .ct-par .ct-bien:hover:not(:disabled) { border-color: var(--ct-verde); }
    .ct-par .ct-mal:hover { border-color: var(--ct-rojo); }
    .ct-par .ct-bien.ct-si { border-color: #22c55e; background: var(--ct-verde-si); color: #fff; }
    .ct-par .ct-mal.ct-si { border-color: #ef4444; background: var(--ct-rojo-si); color: #fff; }
    .ct-par .ct-si svg { color: #fff; }
    .ct-par button[data-loading] { opacity: .6; }
    .ct-corregido { color: var(--ct-azul); font-size: .8rem; font-weight: 600; }
    .ct-nota { color: var(--ct-rojo); font-size: .8rem; line-height: 1.1rem; overflow-wrap: anywhere; }
    .ct-corregir { align-self: flex-start; height: 2.5rem; padding: 0 1rem; border-radius: .55rem; background: #b91c1c; color: #fff; font-weight: 600; }
    .ct-corregir:hover { background: #991b1b; }

    /* ── Las ventanas ── */
    .ct { display: flex; flex-direction: column; gap: 1rem; }
    .ct button { cursor: pointer; }
    .ct button:disabled { cursor: not-allowed; }
    .ct button:focus-visible, .ct-turno button:focus-visible, .ct-revision button:focus-visible { outline: 2px solid #f59e0b; outline-offset: 2px; }
    .ct-dos { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: .7rem; }
    .ct-dato { padding: .75rem .9rem; border-radius: .6rem; background: var(--ct-suave); }
    .ct-dato div { display: flex; justify-content: space-between; gap: .5rem; }
    .ct-dato b { font-weight: 600; font-variant-numeric: tabular-nums; }
    .ct-dato small { display: block; margin-top: .2rem; color: var(--ct-tenue); font-size: .8rem; font-variant-numeric: tabular-nums; }
    .ct-explico { margin: -.25rem 0 0; color: var(--ct-tenue); overflow-wrap: anywhere; }
    .ct-motivos { display: flex; flex-wrap: wrap; gap: .5rem; }
    .ct-motivos button { min-height: 2.6rem; padding: 0 .9rem; border: 1px solid var(--ct-borde); border-radius: 999px; font-weight: 500; }
    .ct-motivos .ct-si { border-color: #f59e0b; background: #fef3c7; color: #451a03; }
    .dark .ct-motivos .ct-si { background: #3a2a0c; color: #fff; }
    .ct-campo { display: block; width: 100%; padding: .65rem .85rem; border: 1px solid var(--ct-borde); border-radius: .6rem; background: var(--ct-fondo); color: var(--ct-texto); font-size: .95rem; font-weight: 400; line-height: 1.35rem; text-transform: uppercase; resize: none; }
    .ct-campo::placeholder { color: var(--ct-tenue); text-transform: none; }
    .ct-campo:focus, .ct-monto:focus-within { outline: none; border-color: #f59e0b; box-shadow: 0 0 0 1px #f59e0b; }

    .ct-pidieron { padding: .8rem 1rem; border-radius: .6rem; background: #fef2f2; color: #7f1d1d; }
    .dark .ct-pidieron { background: #3f0f12; color: #fff; }
    .ct-pidieron strong { display: block; font-weight: 600; overflow-wrap: anywhere; }
    .ct-pidieron small { font-size: .8rem; }
    .dark .ct-pidieron small { color: #fecaca; }

    .ct-lado { display: flex; flex-direction: column; gap: .6rem; padding: 1rem; border: 1px solid var(--ct-raya); border-radius: .75rem; }
    .ct-lado > strong { font-size: 1rem; font-weight: 600; }
    .ct-entre { display: flex; justify-content: space-between; gap: .5rem; color: var(--ct-tenue); }
    .ct-entre b { color: var(--ct-texto); font-weight: 600; }
    .ct-lado label { display: flex; flex-direction: column; gap: .35rem; color: var(--ct-tenue); }
    .ct-monto { display: flex; align-items: center; height: 3.2rem; border: 1px solid var(--ct-borde); border-radius: .6rem; background: var(--ct-fondo); }
    .ct-monto i { padding: 0 .25rem 0 .85rem; font-size: 1.1rem; font-style: normal; font-weight: 600; }
    .ct-monto input { width: 100%; min-width: 0; height: 100%; padding: 0 .75rem 0 .35rem; border: 0; background: transparent; color: var(--ct-texto); font-size: 1.35rem; font-weight: 700; font-variant-numeric: tabular-nums; outline: none; box-shadow: none; }
    .ct-dictamen { display: flex; align-items: center; justify-content: center; min-height: 2.5rem; border-radius: .55rem; font-weight: 700; }
    .ct-fondo-bien { background: var(--ct-bien-fondo); color: #14532d; }
    .ct-fondo-mal { background: var(--ct-mal-fondo); color: #7f1d1d; }
    .ct-fondo-ojo { background: var(--ct-ojo-fondo); color: #713f12; }
    .dark .ct-fondo-bien { color: #bbf7d0; }
    .dark .ct-fondo-mal { color: #fca5a5; }
    .dark .ct-fondo-ojo { color: #fcd34d; }
    .ct-pregunta { display: flex; flex-direction: column; gap: .35rem; font-weight: 600; }

    .ct-pie { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .6rem; }
    .ct-pie button { min-height: 2.9rem; padding: 0 1.2rem; border-radius: .6rem; font-weight: 600; }
    .ct-cancelar { border: 1px solid var(--ct-borde); }
    .ct-enviar { border: 1px solid #b45309; background: #b45309; color: #fff; }
    .ct-enviar-rojo { border-color: #b91c1c; background: #b91c1c; }
    .ct-enviar:disabled { border-color: var(--ct-raya); background: var(--ct-suave); color: var(--ct-tenue); }

    .ct-hojas { display: flex; align-items: center; gap: .7rem; padding: .8rem 1rem; border-radius: .6rem; background: var(--ct-suave); }
    .ct-hojas span { color: var(--ct-verde); font-weight: 600; }
    .ct-hojas svg { flex: none; width: 1.5rem; height: 1.5rem; color: var(--ct-verde); }
    .ct-hojas-no span, .ct-hojas-no svg { color: var(--ct-ambar); }
</style>
