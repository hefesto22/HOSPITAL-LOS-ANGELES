{{--
    Los estilos de «la factura en construcción»: la tabla, la pastilla del
    − y el +, los totales y el desglose del paquete.

    Aparte porque los usan dos: la cuenta en curso (`cargos-de-la-cuenta`)
    y el borrador de factura (`livewire/modal-de-borrador`). Son la misma
    hoja a propósito: quien corrige una factura ve lo mismo que quien arma
    la cuenta (Mauricio, 21-dic-2026).
--}}
<style>
    .sihla-factura {
        margin-top: 1rem; border: 1px solid rgb(228 228 231); border-radius: .6rem;
        overflow: hidden; background: rgb(255 255 255);
    }

    .sihla-factura-cabecera {
        display: flex; flex-wrap: wrap; gap: .25rem .75rem; align-items: baseline; justify-content: space-between;
        padding: .55rem .85rem; background: rgb(250 250 250);
        border-bottom: 1px solid rgb(228 228 231);
    }
    .sihla-factura-rotulo {
        font-size: .7rem; font-weight: 600; text-transform: uppercase;
        letter-spacing: .06em; color: rgb(113 113 122);
    }
    .sihla-factura-numero {
        font-size: .8rem; font-variant-numeric: tabular-nums; color: rgb(63 63 70);
    }

    .sihla-factura-vacia {
        padding: 1.5rem .85rem; font-size: .85rem; color: rgb(113 113 122); text-align: center;
    }

    .sihla-factura-cuerpo { max-height: min(48vh, 26rem); overflow-y: auto; }
    .sihla-factura-cuerpo-libre { max-height: none; }

    /*
     * ⚠️ Hijo directo (`>`) en todo lo de la tabla principal: adentro
     * vive la tabla del desglose, y un `td` a secas le pegaba al de
     * ella el padding, el borde y —peor— la cabecera pegajosa, que se
     * subía encima de la de la cuenta al hacer scroll.
     */
    .sihla-factura-tabla {
        width: 100%; border-collapse: collapse; table-layout: fixed;
        font-size: .82rem; font-variant-numeric: tabular-nums; color: rgb(63 63 70);
    }
    /* Con `table-layout: fixed` manda el ancho de la cabecera. */
    .sihla-factura-tabla > thead > tr > th.sihla-col-n { width: 2.4rem; }
    .sihla-factura-tabla > thead > tr > th.sihla-ancho-cant { width: 7.25rem; }
    .sihla-factura-tabla > thead > tr > th.sihla-ancho-precio { width: 6.75rem; }
    .sihla-factura-tabla > thead > tr > th.sihla-ancho-desc { width: 6.5rem; }
    .sihla-factura-tabla > thead > tr > th.sihla-ancho-importe { width: 8.5rem; }
    .sihla-factura-tabla > thead > tr > th.sihla-col-n { text-align: end; }
    .sihla-factura-tabla > thead > tr > th.sihla-col-acc { width: 2.75rem; }
    .sihla-sr {
        position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px;
        overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0;
    }
    .sihla-factura-tabla > thead > tr > th {
        position: sticky; top: 0; z-index: 1;
        background: rgb(255 255 255);
        text-align: start; font-weight: 600; font-size: .66rem;
        text-transform: uppercase; letter-spacing: .05em; color: rgb(113 113 122);
        padding: .5rem .7rem; border-bottom: 1px solid rgb(228 228 231);
    }
    /* Los títulos de las cifras, alineados con las cifras: a la derecha. */
    .sihla-factura-tabla > thead > tr > th.sihla-num { text-align: end; }
    .sihla-factura-tabla > tbody > tr > td {
        padding: .55rem .7rem; border-bottom: 1px solid rgb(244 244 245); vertical-align: top;
    }
    /* Las cifras a la altura del nombre, no del ícono. */
    .sihla-factura-tabla > tbody > tr > td.sihla-num,
    .sihla-factura-tabla > tbody > tr > td.sihla-col-n { padding-top: .72rem; }
    .sihla-factura-tabla > tbody > tr > td.sihla-col-acc { padding-top: .5rem; }
    .sihla-factura-tabla > tbody > tr:last-child > td { border-bottom: none; }
    .sihla-factura-tabla > tbody > tr:not(.sihla-desglose-fila):not(.sihla-motivo-fila):hover > td {
        background: rgb(250 250 250);
    }

    /*
     * La cirugía y su desglose se leen como un solo bloque: sin raya
     * entre el renglón y el panel, y el panel corrido a la altura de
     * la descripción.
     */
    .sihla-factura-tabla > tbody > tr.sihla-fila-paquete > td { border-bottom: none; }
    .sihla-factura-tabla > tbody > tr > td.sihla-desglose-celda { padding: 0 .7rem .85rem 2.7rem; }
    .sihla-etiqueta-paquete {
        display: inline-block; margin-left: .4rem; vertical-align: .1em;
        font-size: .6rem; font-weight: 700; letter-spacing: .06em; text-transform: uppercase;
        padding: .08rem .4rem; border-radius: 999px;
        color: #b45309; background: rgb(254 243 199);
    }
    .sihla-factura-cuantos {
        margin-left: .45rem; font-weight: 500; text-transform: none; letter-spacing: 0;
        color: rgb(161 161 170);
    }

    .sihla-col-n { width: 2rem; color: rgb(161 161 170); text-align: end; }
    .sihla-col-acc { width: 2rem; text-align: center; }
    .sihla-num { text-align: end; white-space: nowrap; }
    .sihla-fuerte { font-weight: 700; color: rgb(24 24 27); }

    /*
     * ── El renglón: ícono del tipo, qué es y de quién ─────────────
     * El color del ícono dice el tipo sin leer: violeta el honorario
     * de un médico, rosa el del personal, verde lo de farmacia, azul
     * el laboratorio, índigo la imagen, ámbar lo del hospital.
     */
    .sihla-linea { display: flex; align-items: flex-start; gap: .6rem; min-width: 0; }
    .sihla-linea-icono {
        --tipo: 113 113 122;
        flex: none; display: inline-flex; align-items: center; justify-content: center;
        width: 1.75rem; height: 1.75rem; border-radius: .5rem;
        color: rgb(var(--tipo)); background: rgb(var(--tipo) / .1);
        box-shadow: inset 0 0 0 1px rgb(var(--tipo) / .18);
    }
    .sihla-linea-icono-svg { width: .95rem; height: .95rem; }
    .sihla-linea-icono[data-tipo="honorario"] { --tipo: 124 58 237; }
    .sihla-linea-icono[data-tipo="personal"] { --tipo: 219 39 119; }
    .sihla-linea-icono[data-tipo="medicamento"] { --tipo: 5 150 105; }
    .sihla-linea-icono[data-tipo="insumo"] { --tipo: 13 148 136; }
    .sihla-linea-icono[data-tipo="estudio_laboratorio"] { --tipo: 2 132 199; }
    .sihla-linea-icono[data-tipo="estudio_imagen"] { --tipo: 79 70 229; }
    .sihla-linea-icono[data-tipo="servicio"],
    .sihla-linea-icono[data-tipo="procedimiento"],
    .sihla-linea-icono[data-tipo="estancia"] { --tipo: 217 119 6; }
    .sihla-linea-icono[data-tipo="paquete"] { --tipo: 234 88 12; }

    .sihla-linea-cuerpo { display: flex; flex-direction: column; gap: .1rem; min-width: 0; }
    .sihla-linea-texto {
        display: block; color: rgb(24 24 27); font-weight: 600; line-height: 1.3;
        overflow-wrap: break-word;
    }
    .sihla-linea-nota {
        display: flex; flex-wrap: wrap; align-items: center; gap: .15rem .4rem;
        font-size: .72rem; line-height: 1.35; color: rgb(113 113 122);
    }
    .sihla-linea-medico { font-weight: 500; color: rgb(82 82 91); }
    .sihla-linea-sep { color: rgb(212 212 216); }

    .sihla-chip {
        display: inline-block; padding: .05rem .45rem; border-radius: 999px;
        font-size: .6rem; font-weight: 700; letter-spacing: .05em; text-transform: uppercase;
    }
    .sihla-chip-isv { color: #1d4ed8; background: rgb(219 234 254); }
    .sihla-chip-tardio { color: #b45309; background: rgb(254 243 199); }
    .sihla-chip-nocubre { color: #b91c1c; background: rgb(254 226 226); }

    .sihla-desc { color: rgb(180 83 9); }
    .sihla-desc-pct { display: block; margin-top: .1rem; font-size: .68rem; color: rgb(161 161 170); }
    .sihla-nada { color: rgb(212 212 216); }

    /*
     * El envase pegado a la cantidad, más chico y en gris: es el
     * rótulo del número, no otro dato. En el mismo tamaño competiría
     * con la cifra, que es lo que hay que leer.
     */
    .sihla-linea-unidad { display: block; margin-top: .1rem; font-size: .66rem; color: rgb(161 161 170); white-space: normal; }

    /*
     * La pastilla del − y el + (7-dic-2026): suave y con el número al
     * centro; los botones se marcan al pasar por el renglón, y el +
     * se pone ámbar como el resto de la pantalla.
     */
    .sihla-pastilla {
        display: inline-flex; align-items: center; gap: .1rem; padding: .12rem;
        border-radius: 999px; background: rgb(244 244 245);
    }
    .sihla-pastilla-boton {
        display: inline-flex; align-items: center; justify-content: center;
        width: 1.5rem; height: 1.5rem; padding: 0; border: 0; border-radius: 999px;
        background: transparent; color: rgb(161 161 170); cursor: pointer;
        transition: background .12s ease, color .12s ease;
    }
    .sihla-pastilla-icono { width: .85rem; height: .85rem; }
    tr:hover .sihla-pastilla-boton { color: rgb(63 63 70); }
    .sihla-pastilla-boton:hover { background: rgb(255 255 255); }
    .sihla-pastilla-mas:hover { color: rgb(180 83 9); background: rgb(254 243 199); }
    .sihla-pastilla-boton:disabled { opacity: .35; cursor: not-allowed; background: transparent; }
    .sihla-pastilla-n { min-width: 1.6rem; text-align: center; font-weight: 600; font-variant-numeric: tabular-nums; }

    .sihla-anulado { opacity: .45; }
    .sihla-anulado .sihla-linea-texto { text-decoration: line-through; }

    .sihla-anular {
        display: inline-flex; align-items: center; justify-content: center;
        width: 1.75rem; height: 1.75rem; line-height: 1; color: rgb(161 161 170); cursor: pointer;
        border-radius: .45rem; border: 0; background: transparent;
        transition: color .12s ease, background .12s ease;
    }
    .sihla-anular-icono { width: 1rem; height: 1rem; }
    .sihla-anular:disabled { opacity: .5; cursor: progress; }
    .sihla-anular:hover { color: rgb(190 18 60); background: rgb(254 242 242); }

    /* La ✕ que va a preguntar se ve distinta ANTES de tocarla. */
    .sihla-anular-pregunta { color: rgb(180 120 20); }
    .sihla-anular-pregunta:hover { color: rgb(146 64 14); background: rgb(254 249 235); }

    .sihla-motivo-fila > td { background: rgb(254 249 235); padding: .6rem .85rem; }
    .sihla-motivo label {
        display: block; font-size: .72rem; color: rgb(120 83 12); margin-bottom: .35rem;
    }
    .sihla-motivo-fila-campos { display: flex; gap: .4rem; align-items: center; }
    .sihla-motivo-campo {
        flex: 1; font-size: .8rem; padding: .35rem .55rem;
        border: 1px solid rgb(214 158 46); border-radius: .35rem;
        background: rgb(255 255 255); color: rgb(24 24 27);
    }
    .sihla-motivo-quitar, .sihla-motivo-cancelar {
        font-size: .78rem; padding: .35rem .7rem; border-radius: .35rem; cursor: pointer;
        white-space: nowrap;
    }
    .sihla-motivo-quitar { background: rgb(190 18 60); color: rgb(255 255 255); }
    .sihla-motivo-quitar:disabled { opacity: .5; cursor: wait; }
    .sihla-motivo-cancelar { background: rgb(228 228 231); color: rgb(63 63 70); }



    /*
     * ── El pie en dos franjas ──────────────────────────────────────
     * Arriba las cifras en fila y el TOTAL grande a la derecha; abajo,
     * a quién le toca cuánto.
     */
    .sihla-factura-pie {
        display: flex; flex-direction: column; gap: .5rem;
        padding: .7rem 1rem .75rem; background: rgb(250 250 250);
        border-top: 1px solid rgb(228 228 231);
    }
    .sihla-pie-fila { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: .6rem 2rem; }
    .sihla-pie-cifras { display: flex; flex-wrap: wrap; gap: .4rem 1.6rem; margin: 0; }
    .sihla-pie-cifra { display: flex; flex-direction: column; gap: .1rem; }
    .sihla-pie-cifra dt,
    .sihla-pie-total span {
        font-size: .6rem; font-weight: 600; letter-spacing: .07em; text-transform: uppercase; color: rgb(161 161 170);
    }
    .sihla-pie-cifra dd {
        margin: 0; font-size: .85rem; font-weight: 500; color: rgb(63 63 70); font-variant-numeric: tabular-nums;
    }
    .sihla-pie-descuento dd { color: rgb(180 83 9); }
    .sihla-pie-total { display: flex; flex-direction: column; align-items: flex-end; gap: .05rem; margin-left: auto; }
    .sihla-pie-total strong {
        font-size: 1.4rem; font-weight: 700; line-height: 1.15; color: rgb(24 24 27); font-variant-numeric: tabular-nums;
    }
    .sihla-pie-reparto { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .35rem; }
    .sihla-reparto {
        padding: .18rem .6rem; border-radius: 999px; white-space: nowrap;
        font-size: .74rem; color: rgb(82 82 91); background: rgb(244 244 245);
        font-variant-numeric: tabular-nums;
    }
    .sihla-reparto strong { margin-left: .25rem; font-weight: 700; color: rgb(24 24 27); }
    .sihla-reparto-saldo { color: rgb(146 64 14); background: rgb(254 243 199); }
    .sihla-reparto-saldo strong { color: rgb(120 53 15); }
    .sihla-pie-notas { margin: 0; text-align: right; font-size: .7rem; font-style: italic; color: rgb(180 120 20); }

    .dark .sihla-factura { background: rgb(24 24 27); border-color: rgb(63 63 70); }
    .dark .sihla-factura-cabecera,
    .dark .sihla-factura-pie { background: rgb(39 39 42); border-color: rgb(63 63 70); }
    .dark .sihla-factura-tabla > thead > tr > th { background: rgb(24 24 27); border-bottom-color: rgb(63 63 70); }
    .dark .sihla-factura-tabla { color: rgb(212 212 216); }
    .dark .sihla-factura-tabla > tbody > tr > td { border-bottom-color: rgb(39 39 42); }
    .dark .sihla-factura-tabla > tbody > tr:not(.sihla-desglose-fila):not(.sihla-motivo-fila):hover > td {
        background: rgb(255 255 255 / .03);
    }
    .dark .sihla-etiqueta-paquete { color: #fbbf24; background: rgb(251 191 36 / .12); }
    .dark .sihla-factura-cuantos { color: rgb(113 113 122); }
    .dark .sihla-linea-texto,
    .dark .sihla-fuerte,
    .dark .sihla-pie-total strong,
    .dark .sihla-reparto strong { color: rgb(244 244 245); }
    .dark .sihla-pie-cifra dd { color: rgb(212 212 216); }
    .dark .sihla-pastilla { background: rgb(255 255 255 / .06); }
    .dark .sihla-pastilla-boton { color: rgb(113 113 122); }
    .dark tr:hover .sihla-pastilla-boton { color: rgb(228 228 231); }
    .dark .sihla-pastilla-boton:hover { background: rgb(255 255 255 / .1); }
    .dark .sihla-pastilla-mas:hover { color: rgb(252 211 77); background: rgb(245 158 11 / .16); }
    .dark .sihla-pastilla-n { color: rgb(244 244 245); }
    .dark .sihla-pie-cifra dt,
    .dark .sihla-pie-total span { color: rgb(113 113 122); }
    .dark .sihla-reparto { color: rgb(161 161 170); background: rgb(255 255 255 / .06); }
    .dark .sihla-reparto-saldo { color: rgb(252 211 77); background: rgb(245 158 11 / .14); }
    .dark .sihla-reparto-saldo strong { color: rgb(253 230 138); }
    .dark .sihla-pie-notas { color: rgb(251 191 36); }
    .dark .sihla-factura-numero { color: rgb(212 212 216); }
    .dark .sihla-anular:hover { background: rgb(69 26 26); }
    .dark .sihla-anular-pregunta:hover { background: rgb(69 51 16); color: rgb(252 211 77); }
    .dark .sihla-motivo-fila > td { background: rgb(45 39 25); }
    .dark .sihla-motivo label { color: rgb(252 211 77); }
    .dark .sihla-motivo-campo {
        background: rgb(24 24 27); color: rgb(244 244 245); border-color: rgb(146 64 14);
    }
    .dark .sihla-motivo-cancelar { background: rgb(63 63 70); color: rgb(212 212 216); }

    .dark .sihla-linea-icono {
        background: rgb(var(--tipo) / .16);
        box-shadow: inset 0 0 0 1px rgb(var(--tipo) / .3);
        color: color-mix(in oklab, rgb(var(--tipo)) 60%, white);
    }
    .dark .sihla-linea-nota { color: rgb(161 161 170); }
    .dark .sihla-linea-medico { color: rgb(212 212 216); }
    .dark .sihla-linea-sep { color: rgb(82 82 91); }
    .dark .sihla-chip-isv { color: #93c5fd; background: rgb(59 130 246 / .16); }
    .dark .sihla-chip-tardio { color: #fbbf24; background: rgb(251 191 36 / .14); }
    .dark .sihla-chip-nocubre { color: #f87171; background: rgb(248 113 113 / .14); }
    .dark .sihla-desc,
    .dark .sihla-pie-descuento dd { color: #fbbf24; }
    .dark .sihla-desc-pct,
    .dark .sihla-linea-unidad { color: rgb(113 113 122); }
    .dark .sihla-nada { color: rgb(82 82 91); }

    /*
     * A 360 px no caben siete columnas: se van el número, el precio
     * unitario, el descuento y el ícono, y queda lo que hay que leer
     * —qué, cuánto y cuánto suma—. El descuento sigue en el pie.
     */
    @media (max-width: 40rem) {
        .sihla-factura-tabla { table-layout: auto; }
        .sihla-factura-tabla > thead > tr > th { width: auto !important; }
        .sihla-factura-tabla .sihla-opc,
        .sihla-factura-tabla .sihla-col-n,
        .sihla-linea-icono { display: none; }
        .sihla-pie-total { margin-left: 0; align-items: flex-start; }
        .sihla-pie-reparto, .sihla-pie-notas { justify-content: flex-start; text-align: left; }
    }

    /*
     * ─────────────────────────────────────────────────────────────
     * EL DESGLOSE DEL PAQUETE (ADR-0009) — 12-oct-2026
     * ─────────────────────────────────────────────────────────────
     *
     * Plegado: un botón con el avance de farmacia. Abierto: un panel
     * con su propia cabecera, el estado en palabras y con color, y la
     * suma al pie. La raya ámbar a la izquierda dice «esto es de la
     * cirugía de arriba».
     */
    .sihla-desglose { font-size: .78rem; }
    .sihla-desglose-toggle {
        display: inline-flex; align-items: center; flex-wrap: wrap; gap: .3rem .6rem;
        padding: .32rem .7rem .32rem .45rem; border-radius: .5rem; cursor: pointer;
        border: 1px solid rgb(228 228 231); background: rgb(250 250 250);
        color: rgb(63 63 70); font: inherit; font-size: .74rem; text-align: left;
    }
    .sihla-desglose-toggle:hover { border-color: rgb(212 212 216); background: rgb(244 244 245); }
    .sihla-desglose-chevron { width: 1rem; height: 1rem; color: rgb(113 113 122); transition: transform .15s ease; }
    .sihla-desglose-abierto .sihla-desglose-chevron { transform: rotate(90deg); }
    .sihla-desglose-toggle-texto { font-weight: 600; color: rgb(39 39 42); }
    .sihla-desglose-cuenta { color: rgb(113 113 122); }
    .sihla-desglose-avance { display: inline-flex; align-items: center; gap: .4rem; color: rgb(113 113 122); }
    .sihla-desglose-barra {
        display: inline-block; width: 3.5rem; height: .3rem; border-radius: 999px;
        background: rgb(228 228 231); overflow: hidden;
    }
    .sihla-desglose-barra i { display: block; height: 100%; border-radius: 999px; background: #16a34a; }

    .sihla-desglose-panel {
        margin-top: .5rem; overflow: hidden; border-radius: .55rem;
        border: 1px solid rgb(228 228 231); border-left: 3px solid #d97706;
        background: rgb(250 250 250);
    }
    .sihla-desglose-tabla { width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums; }
    .sihla-desglose-tabla th {
        text-align: start; font-size: .62rem; font-weight: 600;
        letter-spacing: .06em; text-transform: uppercase; color: rgb(113 113 122);
        padding: .5rem .65rem; border-bottom: 1px solid rgb(228 228 231);
    }
    .sihla-desglose-tabla th.sihla-num { text-align: end; }
    .sihla-desglose-tabla td {
        padding: .45rem .65rem; border-bottom: 1px solid rgb(238 238 240);
        vertical-align: middle; color: rgb(39 39 42);
    }
    .sihla-desglose-tabla tbody tr:last-child td { border-bottom: none; }
    .sihla-desglose-tabla tbody tr:hover td { background: rgb(255 255 255); }

    .sihla-desglose-col-estado { width: 6.5rem; }
    .sihla-desglose-concepto { font-weight: 500; }
    .sihla-desglose-cant { white-space: nowrap; }
    .sihla-desglose-de { color: rgb(161 161 170); margin: 0 .1rem; }
    .sihla-desglose-unidad { font-size: .68rem; color: rgb(161 161 170); margin-left: .15rem; }
    .sihla-desglose-precio { width: 7.5rem; white-space: nowrap; font-weight: 600; }
    .sihla-desglose-opcional {
        margin-left: .4rem; font-size: .6rem; font-weight: 600; letter-spacing: .05em;
        text-transform: uppercase; padding: .05rem .35rem; border-radius: 999px;
        color: rgb(113 113 122); box-shadow: inset 0 0 0 1px rgb(212 212 216);
    }

    .sihla-estado {
        display: inline-flex; align-items: center; gap: .3rem; white-space: nowrap;
        font-size: .66rem; font-weight: 600; padding: .14rem .5rem; border-radius: 999px;
    }
    .sihla-estado::before {
        content: ''; width: .38rem; height: .38rem; border-radius: 999px; background: currentColor;
    }
    .sihla-estado-incluido { color: rgb(113 113 122); background: rgb(244 244 245); }
    .sihla-estado-completo { color: #15803d; background: rgb(220 252 231); }
    .sihla-estado-parcial { color: #b45309; background: rgb(254 243 199); }
    .sihla-estado-pendiente { color: #0369a1; background: rgb(224 242 254); }

    .sihla-desglose-acc { width: 10rem; text-align: right; white-space: nowrap; }
    .sihla-desglose-pregunta { display: inline-flex; gap: .3rem; align-items: center; }
    .sihla-desglose-campo {
        width: 3.6rem; text-align: right; font-size: .74rem;
        padding: .22rem .4rem; border-radius: .4rem;
        border: 1px solid rgb(212 212 216); background: rgb(255 255 255); color: rgb(24 24 27);
    }
    .sihla-btn-entregar, .sihla-btn-dar {
        font-size: .7rem; font-weight: 600; padding: .25rem .65rem; border-radius: .4rem;
        border: 0; cursor: pointer; white-space: nowrap;
    }
    .sihla-btn-entregar {
        color: #b45309; background: rgb(254 243 199 / .55);
        box-shadow: inset 0 0 0 1px rgb(217 119 6 / .45);
    }
    .sihla-btn-entregar:hover { background: rgb(254 243 199); }
    .sihla-btn-dar { color: rgb(255 255 255); background: #d97706; }
    .sihla-btn-dar:hover { background: #b45309; }
    .sihla-btn-dar[disabled] { opacity: .5; cursor: wait; }
    .sihla-btn-icono {
        display: inline-flex; align-items: center; justify-content: center;
        width: 1.65rem; height: 1.65rem; border-radius: .4rem; border: 0;
        background: transparent; color: rgb(113 113 122); cursor: pointer; font-size: .9rem;
    }
    .sihla-btn-icono:hover { background: rgb(244 244 245); color: rgb(39 39 42); }

    .sihla-desglose-suma td {
        font-weight: 700; color: rgb(24 24 27);
        border-top: 1px solid rgb(212 212 216); background: rgb(244 244 245);
    }

    .sihla-desglose-notas {
        display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between;
        gap: .5rem 1.25rem; padding: .6rem .7rem;
        border-top: 1px solid rgb(228 228 231); font-size: .7rem; color: rgb(113 113 122);
    }
    .sihla-desglose-notas-texto { flex: 1 1 24rem; display: grid; gap: .25rem; }
    .sihla-desglose-notas p { margin: 0; }
    .sihla-desglose-rebaja { color: #b45309; }
    .sihla-desglose-enlace { font-weight: 600; color: #b45309; white-space: nowrap; text-decoration: none; }
    .sihla-desglose-enlace:hover { text-decoration: underline; }

    .dark .sihla-desglose-toggle { background: rgb(255 255 255 / .04); border-color: rgb(63 63 70); color: rgb(212 212 216); }
    .dark .sihla-desglose-toggle:hover { background: rgb(255 255 255 / .07); border-color: rgb(82 82 91); }
    .dark .sihla-desglose-toggle-texto { color: rgb(244 244 245); }
    .dark .sihla-desglose-barra { background: rgb(255 255 255 / .12); }
    .dark .sihla-desglose-panel { background: rgb(255 255 255 / .025); border-color: rgb(63 63 70); border-left-color: #f59e0b; }
    .dark .sihla-desglose-tabla th { color: rgb(161 161 170); border-bottom-color: rgb(63 63 70); }
    .dark .sihla-desglose-tabla td { color: rgb(228 228 231); border-bottom-color: rgb(255 255 255 / .06); }
    .dark .sihla-desglose-tabla tbody tr:hover td { background: rgb(255 255 255 / .03); }
    .dark .sihla-desglose-opcional { color: rgb(161 161 170); box-shadow: inset 0 0 0 1px rgb(82 82 91); }
    .dark .sihla-estado-incluido { color: rgb(161 161 170); background: rgb(255 255 255 / .06); }
    .dark .sihla-estado-completo { color: #4ade80; background: rgb(34 197 94 / .12); }
    .dark .sihla-estado-parcial { color: #fbbf24; background: rgb(251 191 36 / .12); }
    .dark .sihla-estado-pendiente { color: #38bdf8; background: rgb(56 189 248 / .12); }
    .dark .sihla-desglose-campo { background: rgb(24 24 27); color: rgb(244 244 245); border-color: rgb(82 82 91); }
    .dark .sihla-btn-entregar { color: #fbbf24; background: rgb(251 191 36 / .08); box-shadow: inset 0 0 0 1px rgb(251 191 36 / .35); }
    .dark .sihla-btn-entregar:hover { background: rgb(251 191 36 / .16); }
    .dark .sihla-btn-icono:hover { background: rgb(255 255 255 / .08); color: rgb(244 244 245); }
    .dark .sihla-desglose-suma td { color: rgb(244 244 245); background: rgb(255 255 255 / .04); border-top-color: rgb(63 63 70); }
    .dark .sihla-desglose-notas { border-top-color: rgb(63 63 70); color: rgb(161 161 170); }
    .dark .sihla-desglose-rebaja,
    .dark .sihla-desglose-enlace { color: #fbbf24; }
</style>
