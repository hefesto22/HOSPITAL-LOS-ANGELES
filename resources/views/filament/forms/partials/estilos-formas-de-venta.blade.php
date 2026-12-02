{{--
    La tabla «Formas de venta y precios» de la ficha y el alta del producto
    (`FormasDeVenta`, 2-dic-2026): el mismo aspecto que «Precio vigente»
    (`precios-del-item`), que Mauricio pidió de modelo. Encabezado tenue y
    alineado como los números, sin rayas verticales, la principal con su
    chapa y la fila resaltada, el precio a la derecha y sin flechitas.

    La carga el panel en el `<head>` (AdminPanelProvider): el repetidor de
    Filament no deja poner un `<style>` adentro. Todo va bajo `.fv`, la
    clase que el repetidor lleva en `extraAttributes()`.

    ⚠️ Estilos propios y colores literales: el CSS del panel está
    precompilado (§9.A7) y en Filament 5 sus variables traen `oklch(…)`.
    Va SIN `@layer`, así que le gana al de Filament —que va todo en capas—
    sin pelear por especificidad (§9.M34). Lo de la tabla va dentro de
    `@container (min-width: 36rem)`, el mismo corte en que Filament la
    dibuja como tabla: en el celular sigue siendo una tarjeta por forma.
    Sin `overflow: hidden` en la tabla: recortaría la lista del selector.
--}}
<style>
    .fv {
        --fv-fondo: rgb(255 255 255);
        --fv-suave: rgb(250 250 250);
        --fv-anillo: rgb(9 9 11 / .1);
        --fv-linea: rgb(9 9 11 / .07);
        --fv-texto: rgb(9 9 11);
        --fv-tenue: rgb(113 113 122);
        --fv-acento: rgb(217 119 6);
        --fv-acento-fondo: rgb(255 251 235);
        --fv-ojo: rgb(161 98 7);
    }
    .dark .fv {
        --fv-fondo: rgb(24 24 27);
        --fv-suave: rgb(255 255 255 / .03);
        --fv-anillo: rgb(255 255 255 / .1);
        --fv-linea: rgb(255 255 255 / .07);
        --fv-texto: rgb(255 255 255);
        --fv-tenue: rgb(161 161 170);
        --fv-acento: rgb(251 191 36);
        --fv-acento-fondo: rgb(251 191 36 / .07);
        --fv-ojo: rgb(250 204 21);
    }

    /* Texto suelto de una celda, a la altura del texto de un campo. */
    .fv .fv-texto { padding: .5rem 0; font-size: .875rem; line-height: 1.25rem; color: var(--fv-texto); }
    .fv .fv-tenue { color: var(--fv-tenue); }
    .fv .fv-forma { font-weight: 600; }
    .fv .fv-edad { text-align: right; font-variant-numeric: tabular-nums; }
    .fv .fv-nota { color: var(--fv-tenue); }
    .fv .fv-ojo { color: var(--fv-ojo); }

    .fv .fv-chip {
        display: inline-block; margin-left: .375rem; padding: 0 .4375rem; border-radius: 9999px;
        font-size: .6875rem; font-weight: 600; line-height: 1.1rem; vertical-align: middle; white-space: nowrap;
        color: var(--fv-tenue); box-shadow: inset 0 0 0 1px var(--fv-anillo);
    }
    .fv .fv-chip-principal { color: var(--fv-acento); box-shadow: inset 0 0 0 1px var(--fv-acento); }
    .fv .fi-sc-text .fv-chip { margin-left: 0; }

    /* El precio: a la derecha, como en «Precio vigente», y sin flechitas. */
    .fv input.fv-precio { text-align: right; font-weight: 600; font-variant-numeric: tabular-nums; }
    .fv input[type='number'] { -moz-appearance: textfield; appearance: textfield; }
    .fv input[type='number']::-webkit-inner-spin-button,
    .fv input[type='number']::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }

    /* Lo que va debajo de un campo («trae 10 BLISTER», «Antes: L 8.00»). */
    .fv td .fi-sc-text { font-size: .75rem; line-height: 1.1rem; color: var(--fv-tenue); }

    @container (min-width: 36rem) {
        .fv > table {
            border-radius: .75rem;
            background: var(--fv-fondo);
            box-shadow: 0 0 0 1px var(--fv-anillo);
        }

        .fv > table > thead > tr > th {
            padding: .5rem .75rem;
            border-inline-end-width: 0;
            text-align: start;
            font-size: .75rem; font-weight: 600;
            color: var(--fv-tenue);
            background: var(--fv-suave);
            border-bottom: 1px solid var(--fv-linea);
        }
        .fv > table > thead > tr > th.fi-align-end { text-align: end; }

        .fv > table > tbody > tr > td {
            padding: .625rem .75rem;
            vertical-align: top;
            border-inline-end-width: 0;
            transition: background-color .12s ease;
        }
        .fv > table > tbody > tr > td:last-of-type { padding-left: .25rem; }
        .fv > table > tbody > tr:hover > td { background: var(--fv-suave); }

        /* La principal: la fila entera en ámbar, con la raya a la izquierda. */
        .fv > table > tbody > tr:has(.fv-chip-principal) > td { background: var(--fv-acento-fondo); }
        .fv > table > tbody > tr:has(.fv-chip-principal) > td:first-of-type { box-shadow: inset 3px 0 0 var(--fv-acento); }

        .fv > table > tbody > tr:last-child > td:first-of-type { border-end-start-radius: .75rem; }
        .fv > table > tbody > tr:last-child > td:last-of-type { border-end-end-radius: .75rem; }

        .fv .fi-fo-table-repeater-actions { justify-content: flex-end; padding-top: .25rem; }
    }
</style>
