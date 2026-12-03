{{--
    Las tarjetas del buscador de «Agregar a la cuenta» (Mauricio,
    2-dic-2026: «que sea más estético… funcional y atractivo a la vista»).

    Cada resultado es una acción de Filament —tocarla elige el producto—
    vestida de tarjeta: tres por fila y todas del mismo ancho, el dibujo
    del tipo en su color, el nombre, un renglón chico con el código, en qué
    se cobra y cuánto hay, y el elegido en ámbar con su marca. El HTML de
    adentro lo arma `CuentasAbiertas::tarjeta()`; el tipo y si está elegido
    llegan en `data-tipo` y `data-elegido`.

    La carga el panel en el `<head>` solo en «Cuentas abiertas»
    (AdminPanelProvider): las acciones de Filament no dejan poner un
    `<style>` adentro.

    ⚠️ Estilos propios y colores literales: el CSS del panel está
    precompilado (§9.A7) y en Filament 5 sus variables traen `oklch(…)`
    (§9.M28). Va SIN `@layer`, así que le gana al botón de Filament —que va
    todo en capas— sin pelear por especificidad (§9.M34). Los colores por
    tipo son los mismos de los renglones de la cuenta (`cargos-de-la-cuenta`).
--}}
<style>
    .sihla-resultados { container-type: inline-size; }

    .sihla-resultados .fi-ac {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: .5rem;
        align-items: stretch;
    }
    @container (max-width: 40rem) {
        .sihla-resultados .fi-ac { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @container (max-width: 26rem) {
        .sihla-resultados .fi-ac { grid-template-columns: minmax(0, 1fr); }
    }

    .sihla-resultados .fi-btn.sihla-resultado {
        --tipo: 113 113 122;
        position: relative;
        display: flex; align-items: flex-start; justify-content: flex-start; gap: .625rem;
        width: 100%; height: 100%; min-height: 3.5rem; margin: 0;
        padding: .625rem .75rem;
        border-radius: .75rem;
        background: rgb(255 255 255);
        box-shadow: inset 0 0 0 1px rgb(9 9 11 / .1);
        color: rgb(9 9 11);
        font-weight: 400; text-align: left; white-space: normal;
        opacity: 1;
        transition: box-shadow .12s ease, background-color .12s ease;
    }
    .sihla-resultados .fi-btn.sihla-resultado[data-elegido='no']:hover {
        background: rgb(250 250 250);
        box-shadow: inset 0 0 0 1px rgb(var(--tipo) / .45);
    }
    .sihla-resultados .fi-btn.sihla-resultado:focus-visible {
        outline: none;
        box-shadow: inset 0 0 0 2px rgb(var(--tipo) / .7);
    }
    .sihla-resultados .fi-btn.sihla-resultado[data-elegido='si'] {
        background: rgb(255 251 235);
        box-shadow: inset 0 0 0 2px rgb(217 119 6);
    }
    .sihla-resultados .fi-btn.sihla-resultado[data-loading] { opacity: .6; }
    .sihla-resultados .sihla-resultado .fi-loading-indicator { display: none !important; }

    /* El color de cada tipo. */
    .sihla-resultado[data-tipo='medicamento'] { --tipo: 5 150 105; }
    .sihla-resultado[data-tipo='insumo'] { --tipo: 13 148 136; }
    .sihla-resultado[data-tipo='estudio_laboratorio'] { --tipo: 2 132 199; }
    .sihla-resultado[data-tipo='estudio_imagen'] { --tipo: 79 70 229; }
    .sihla-resultado[data-tipo='servicio'],
    .sihla-resultado[data-tipo='procedimiento'],
    .sihla-resultado[data-tipo='estancia'] { --tipo: 217 119 6; }
    .sihla-resultado[data-tipo='paquete'] { --tipo: 234 88 12; }
    .sihla-resultado[data-tipo='honorario'],
    .sihla-resultado[data-tipo='medico'] { --tipo: 124 58 237; }

    .sihla-resultado-icono {
        flex: none; display: inline-flex; align-items: center; justify-content: center;
        width: 2rem; height: 2rem; border-radius: .5rem;
        color: rgb(var(--tipo));
        background: rgb(var(--tipo) / .1);
        box-shadow: inset 0 0 0 1px rgb(var(--tipo) / .18);
    }
    .sihla-resultado-icono .sihla-resultado-svg { width: 1.05rem; height: 1.05rem; }

    .sihla-resultado-texto {
        flex: 1; min-width: 0;
        display: flex; flex-direction: column; gap: .125rem;
    }
    .sihla-resultado-nombre {
        font-size: .8125rem; font-weight: 600; line-height: 1.3;
        display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;
    }
    .sihla-resultado-detalle {
        font-size: .75rem; line-height: 1.3; color: rgb(113 113 122);
        white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    }
    .sihla-resultado-falta { color: rgb(220 38 38); font-weight: 600; }

    /* La marca de elegido, arriba a la derecha. */
    .sihla-resultado-marca {
        display: none; position: absolute; top: .375rem; right: .375rem;
        color: rgb(217 119 6);
    }
    .sihla-resultado-marca .sihla-resultado-svg { width: 1.125rem; height: 1.125rem; }
    .sihla-resultado[data-elegido='si'] .sihla-resultado-marca { display: inline-flex; }
    .sihla-resultado[data-elegido='si'] .sihla-resultado-texto { padding-right: 1.25rem; }

    /* «Y 8 más»: no se toca, se achica escribiendo. */
    .sihla-resultados .fi-btn.sihla-resultado-mas {
        --tipo: 113 113 122;
        align-items: center;
        background: transparent;
        box-shadow: none;
        border: 1px dashed rgb(9 9 11 / .2);
        cursor: default;
    }
    .sihla-resultado-mas .sihla-resultado-nombre { font-weight: 500; }

    /* Tema oscuro. */
    .dark .sihla-resultados .fi-btn.sihla-resultado {
        background: rgb(24 24 27);
        box-shadow: inset 0 0 0 1px rgb(255 255 255 / .1);
        color: rgb(244 244 245);
    }
    .dark .sihla-resultados .fi-btn.sihla-resultado[data-elegido='no']:hover {
        background: rgb(255 255 255 / .04);
        box-shadow: inset 0 0 0 1px rgb(var(--tipo) / .55);
    }
    .dark .sihla-resultados .fi-btn.sihla-resultado[data-elegido='si'] {
        background: rgb(251 191 36 / .08);
        box-shadow: inset 0 0 0 2px rgb(251 191 36 / .75);
    }
    .dark .sihla-resultado-icono {
        background: rgb(var(--tipo) / .16);
        box-shadow: inset 0 0 0 1px rgb(var(--tipo) / .3);
        color: color-mix(in oklab, rgb(var(--tipo)) 60%, white);
    }
    .dark .sihla-resultado-detalle { color: rgb(161 161 170); }
    .dark .sihla-resultado-falta { color: rgb(248 113 113); }
    .dark .sihla-resultado-marca { color: rgb(251 191 36); }
    .dark .sihla-resultados .fi-btn.sihla-resultado-mas {
        background: transparent;
        box-shadow: none;
        border-color: rgb(255 255 255 / .15);
    }
</style>
