{{--
    Editar una factura de seguro, con la forma del modal de la cuenta (Mauricio,
    21-dic-2026): a nombre de quién, los descuentos, el buscador, los renglones con − y +
    y los totales. Los estilos de la hoja son los MISMOS de la cuenta
    (`estilos-de-la-factura-en-curso`); acá solo va lo que se escribe.

    🔴 `wire:model.live.blur` en lo que se teclea: en Livewire 4 el `.blur`
    solo no le avisa al servidor (§9.M11). Enter sale del campo.

    ⚠️ El PHP de este archivo va siempre en bloque de apertura y cierre,
    nunca en la forma de una línea (§9.M18).
--}}
<div
    class="bdr"
    x-data="{ cliente: false }"
    x-on:factura-guardada.window="$wire.$parent.unmountAction()"
>
    @include('filament.forms.partials.estilos-buscador-de-la-cuenta')
    @include('filament.pages.partials.estilos-de-la-factura-en-curso')

        @php
            $filas = is_array($datos['renglones'] ?? null) ? $datos['renglones'] : [];
            $nuevos = is_array($datos['nuevos'] ?? null) ? $datos['nuevos'] : [];
            $hechos = $calculo['renglones'] ?? [];
            $cuantos = count($filas) + count($nuevos) + count($paquetes);
            $numero = count($paquetes);
            $listas = ['renglones' => $filas, 'nuevos' => $nuevos];

            /* Casi todo el hospital es exento: el impuesto solo se muestra si algo lo lleva. */
            $cifras = ['bruto' => 'Bruto', 'descuentos' => 'Descuentos'];

            if ((float) ($calculo['gravado'] ?? 0) > 0) {
                $cifras += ['exento' => 'Exento', 'gravado' => 'Gravado', 'isv' => 'ISV'];
            }
        @endphp

        {{-- ── A nombre de quién: una línea, y se abre para cambiarlo ── --}}
        <section class="bdr-cliente" x-bind:class="cliente && 'bdr-abierto'">
            <button type="button" class="bdr-barra" x-on:click="cliente = ! cliente" x-bind:aria-expanded="cliente ? 'true' : 'false'">
                <span class="bdr-barra-signo" aria-hidden="true"><x-filament::icon icon="heroicon-m-user" /></span>
                <span class="bdr-barra-titulo">Cliente</span>
                <span class="bdr-barra-valor">
                    {{ $datos['cliente_nombre'] ?? '' }}
                    @if (filled($datos['cliente_documento'] ?? null))
                        <span class="bdr-tenue">{{ $documentos[$datos['cliente_documento_tipo'] ?? ''] ?? '' }} {{ $datos['cliente_documento'] }}</span>
                    @endif
                </span>
                <span class="bdr-barra-accion" x-text="cliente ? 'Cerrar' : 'Cambiar'">Cambiar</span>
                <x-filament::icon icon="heroicon-m-chevron-down" class="bdr-flecha" />
            </button>

            <div class="bdr-campos" x-show="cliente" x-cloak>
                <label class="bdr-campo bdr-doble">
                    <span>Nombre</span>
                    <input type="text" class="bdr-input sihla-mayusculas" maxlength="200" wire:model.live.blur="datos.cliente_nombre" x-on:keydown.enter.prevent="$el.blur()">
                </label>
                <label class="bdr-campo">
                    <span>Documento</span>
                    <select class="bdr-input" wire:model.live="datos.cliente_documento_tipo" @disabled($delSeguro)>
                        <option value="">Sin documento</option>
                        @foreach ($documentos as $valor => $nombre)
                            <option value="{{ $valor }}">{{ $nombre }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="bdr-campo">
                    <span>Número</span>
                    <input type="text" class="bdr-input" maxlength="20" wire:model.live.blur="datos.cliente_documento" x-on:keydown.enter.prevent="$el.blur()" @disabled($delSeguro)>
                    @if ($delSeguro)
                        <small>Sale de Seguros y convenios.</small>
                    @endif
                </label>
                <label class="bdr-campo bdr-doble">
                    <span>Dirección</span>
                    <input type="text" class="bdr-input sihla-mayusculas" maxlength="250" wire:model.live.blur="datos.cliente_direccion">
                </label>
                <label class="bdr-campo">
                    <span>Teléfono</span>
                    <input type="text" class="bdr-input" maxlength="30" wire:model.live.blur="datos.cliente_telefono">
                </label>
                <label class="bdr-campo">
                    <span>Constancia de exonerado</span>
                    <input type="text" class="bdr-input sihla-mayusculas" maxlength="40" wire:model.live.blur="datos.cliente_constancia_exonerado">
                </label>
                <label class="bdr-campo">
                    <span>Orden de compra exenta</span>
                    <input type="text" class="bdr-input sihla-mayusculas" maxlength="40" wire:model.live.blur="datos.cliente_orden_exenta">
                </label>
                <label class="bdr-campo">
                    <span>Registro SAG</span>
                    <input type="text" class="bdr-input sihla-mayusculas" maxlength="40" wire:model.live.blur="datos.cliente_registro_sag">
                </label>
                <label class="bdr-campo bdr-doble">
                    <span>Nota que se imprime en la factura</span>
                    <input type="text" class="bdr-input sihla-mayusculas" maxlength="200" wire:model.live.blur="datos.nota">
                </label>
            </div>
        </section>

        {{-- ── Los descuentos: la MISMA sección de la cuenta abierta ──── --}}
        <div wire:key="descuentos-de-la-factura">
            @include('filament.pages.partials.descuentos-de-la-cuenta', $losDescuentos)
        </div>

        {{-- ── El buscador ───────────────────────────────────────────── --}}
        <section class="bdr-buscador">
            {{ $this->formularioDelBuscador }}

            @if ($encontrados !== [])
                <div class="sihla-resultados bdr-resultados">
                    <div class="fi-ac">
                        @foreach ($encontrados as $encontrado)
                            <button
                                type="button"
                                class="fi-btn sihla-resultado"
                                data-tipo="{{ $encontrado['tipo'] }}"
                                data-elegido="no"
                                wire:key="encontrado-{{ $encontrado['id'] }}"
                                wire:click="agregar({{ $encontrado['id'] }})"
                                wire:loading.attr="disabled"
                                wire:target="agregar"
                            >
                                <span class="sihla-resultado-icono"><x-filament::icon :icon="$encontrado['icono']" class="sihla-resultado-svg" /></span>
                                <span class="sihla-resultado-texto">
                                    <span class="sihla-resultado-nombre">{{ $encontrado['nombre'] }}</span>
                                    <span class="sihla-resultado-detalle">{{ $encontrado['detalle'] }}</span>
                                    @if (in_array($encontrado['id'], $noCubre, true))
                                        <span><span class="sihla-chip sihla-chip-nocubre">No lo cubre el seguro</span></span>
                                    @endif
                                </span>
                            </button>
                        @endforeach
                    </div>
                </div>
                @if ($hayMas)
                    <p class="bdr-ayuda">Hay más: escribí más letras para achicar la lista.</p>
                @endif
            @elseif (\App\Models\Item::alcanzaParaBuscar($escrito))
                <p class="bdr-ayuda bdr-ayuda-roja">No hay nada con «{{ $escrito }}», ni como código ni como nombre.</p>
            @endif
        </section>

        {{-- ── La factura ────────────────────────────────────────────── --}}
        <div class="sihla-factura">
            <div class="sihla-factura-cabecera">
                <span class="sihla-factura-rotulo">
                    Factura {{ $factura->numero }}
                    <span class="sihla-factura-cuantos">{{ $cuantos }} {{ $cuantos === 1 ? 'renglón' : 'renglones' }}</span>
                </span>
                {{-- Se ve y no se escribe: es la del día que se emitió. --}}
                <span class="bdr-fecha" title="No se edita">
                    <x-filament::icon icon="heroicon-m-lock-closed" class="bdr-fecha-icono" />
                    Fecha <strong>{{ $factura->emitida_en->format('d/m/Y · H:i') }}</strong>
                </span>
            </div>

            @if ($cuantos === 0)
                <p class="sihla-factura-vacia">No queda ningún renglón. Escaneá o buscá el primero arriba.</p>
            @else
                <div class="sihla-factura-cuerpo bdr-cuerpo">
                    <table class="sihla-factura-tabla bdr-tabla">
                        <thead>
                            <tr>
                                <th class="sihla-col-n">#</th>
                                <th>Descripción</th>
                                <th class="sihla-num sihla-ancho-cant">Cant.</th>
                                <th class="sihla-num sihla-ancho-precio">P. unit.</th>
                                <th class="sihla-num sihla-ancho-desc">Desc.</th>
                                <th class="sihla-num sihla-ancho-importe">Importe</th>
                                <th class="sihla-col-acc"><span class="sihla-sr">Quitar</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($paquetes as $indice => $paquete)
                                @php
                                    $hecho = $hechos['p'.$paquete['cargo_id']] ?? null;
                                @endphp
                                <tr wire:key="paquete-{{ $paquete['cargo_id'] }}">
                                    <td class="sihla-col-n">{{ $indice + 1 }}</td>
                                    <td>
                                        <span class="sihla-linea-texto">{{ $paquete['texto'] }} <span class="sihla-etiqueta-paquete">Paquete</span></span>
                                        <span class="sihla-linea-nota">Su precio sale del presupuesto: acá solo cambia con los descuentos.</span>
                                    </td>
                                    <td class="sihla-num">{{ $hecho['cantidad'] ?? '1' }}</td>
                                    <td class="sihla-num">{{ $cifra($hecho['precio'] ?? null) }}</td>
                                    <td class="sihla-num">@include('livewire.partials.descuento-del-renglon')</td>
                                    <td class="sihla-num sihla-fuerte">L. {{ $cifra($hecho['total'] ?? $paquete['total']) }}</td>
                                    <td></td>
                                </tr>
                            @endforeach

                            @foreach ($listas as $lista => $renglones)
                                @foreach ($renglones as $posicion => $renglon)
                                    @php
                                        $esNuevo = $lista === 'nuevos';
                                        $ruta = "datos.{$lista}.{$posicion}";
                                        $hecho = $hechos[$esNuevo ? 'n'.$posicion : 'c'.($renglon['cargo_id'] ?? '')] ?? null;
                                        $elegir = $esNuevo ? ($opciones[$posicion] ?? null) : null;
                                        $tipo = \App\Domain\Enums\TipoItem::tryFrom((string) ($renglon['tipo'] ?? ''));
                                        $numero++;
                                    @endphp
                                    <tr wire:key="{{ $lista }}-{{ $esNuevo ? $posicion.'-'.($renglon['item_id'] ?? '') : ($renglon['cargo_id'] ?? '') }}" @class(['bdr-fila-incompleta' => filled($elegir['falta'] ?? null)])>
                                        <td class="sihla-col-n">{{ $numero }}</td>
                                        <td>
                                            <div class="sihla-linea">
                                                <span class="sihla-linea-icono" data-tipo="{{ $tipo->value ?? 'otro' }}" title="{{ $tipo?->etiquetaCorta() ?? 'Otro' }}" aria-hidden="true">
                                                    <x-filament::icon :icon="$tipo?->icono() ?? 'heroicon-o-ellipsis-horizontal-circle'" class="sihla-linea-icono-svg" />
                                                </span>
                                                <div class="sihla-linea-cuerpo">
                                                    <span class="sihla-linea-texto">{{ $renglon['descripcion'] ?? '' }}</span>
                                                    <span class="sihla-linea-nota">
                                                        @if (filled($renglon['de_quien'] ?? null))
                                                            <span class="sihla-linea-medico">{{ $renglon['de_quien'] }}</span>
                                                        @else
                                                            <span>{{ $tipo?->etiquetaCorta() ?? 'Otro' }}</span>
                                                        @endif
                                                        @if ($pagador !== null && $hecho !== null)
                                                            {{-- Nace según el convenio; se cambia tocando el otro. --}}
                                                            <span class="bdr-paga" role="group" aria-label="Quién lo paga">
                                                                <button type="button" wire:click="quienLoPaga('{{ $lista }}', {{ $posicion }}, true)" @class(['bdr-paga-uno', 'bdr-paga-seguro' => ! $hecho['nocubre']]) aria-pressed="{{ $hecho['nocubre'] ? 'false' : 'true' }}" title="Lo paga {{ $pagador }}">Seguro</button>
                                                                <button type="button" wire:click="quienLoPaga('{{ $lista }}', {{ $posicion }}, false)" @class(['bdr-paga-uno', 'bdr-paga-paciente' => $hecho['nocubre']]) aria-pressed="{{ $hecho['nocubre'] ? 'true' : 'false' }}" title="Lo paga el paciente, como copago">Paciente</button>
                                                            </span>
                                                            @if ($hecho['nocubre'])
                                                                <span class="sihla-chip sihla-chip-nocubre">No lo cubre el seguro</span>
                                                            @endif
                                                        @endif
                                                        @if (filled($hecho['regimen'] ?? null))
                                                            <span class="sihla-chip sihla-chip-isv">{{ $hecho['regimen'] }}</span>
                                                        @endif
                                                    </span>

                                                    @if ($elegir !== null && (count($elegir['formas']) > 1 || $elegir['estantes'] !== [] || $elegir['medicos'] !== []))
                                                        <span class="bdr-elegir">
                                                            @if (count($elegir['formas']) > 1)
                                                                <select @class(['bdr-select', 'bdr-falta' => blank($renglon['forma'] ?? null)]) wire:model.live="{{ $ruta }}.forma" aria-label="Cómo se le agrega">
                                                                    <option value="">¿Cómo se le agrega?</option>
                                                                    @foreach ($elegir['formas'] as $valor => $nombre)
                                                                        <option value="{{ $valor }}">{{ $nombre }}</option>
                                                                    @endforeach
                                                                </select>
                                                            @endif
                                                            @if ($elegir['estantes'] !== [])
                                                                <select @class(['bdr-select', 'bdr-falta' => blank($renglon['almacen_id'] ?? null)]) wire:model.live="{{ $ruta }}.almacen_id" aria-label="De qué estante">
                                                                    <option value="">¿De qué estante?</option>
                                                                    @foreach ($elegir['estantes'] as $valor => $nombre)
                                                                        <option value="{{ $valor }}">{{ $nombre }}</option>
                                                                    @endforeach
                                                                </select>
                                                            @endif
                                                            @if ($elegir['medicos'] !== [])
                                                                <select @class(['bdr-select', 'bdr-falta' => filled($elegir['falta'])]) wire:model.live="{{ $ruta }}.medico_id" aria-label="De qué médico es">
                                                                    <option value="">¿De qué médico es?</option>
                                                                    @foreach ($elegir['medicos'] as $valor => $nombre)
                                                                        <option value="{{ $valor }}">{{ $nombre }}</option>
                                                                    @endforeach
                                                                </select>
                                                            @endif
                                                        </span>
                                                    @endif
                                                </div>
                                            </div>
                                        </td>
                                        <td class="sihla-num">
                                            <span class="sihla-pastilla">
                                                <button type="button" class="sihla-pastilla-boton" wire:click="restarUno('{{ $lista }}', {{ $posicion }})" wire:loading.attr="disabled" @disabled(! is_numeric($renglon['cantidad'] ?? null) || (float) $renglon['cantidad'] <= 1) title="Restar uno" aria-label="Restar uno"><x-filament::icon icon="heroicon-m-minus" class="sihla-pastilla-icono" /></button>
                                                <input type="text" inputmode="decimal" class="bdr-cantidad" wire:model.live.blur="{{ $ruta }}.cantidad" x-on:keydown.enter.prevent="$el.blur()" x-on:focus="$el.select()" aria-label="Cantidad">
                                                <button type="button" class="sihla-pastilla-boton sihla-pastilla-mas" wire:click="sumarUno('{{ $lista }}', {{ $posicion }})" wire:loading.attr="disabled" title="Sumar uno" aria-label="Sumar uno"><x-filament::icon icon="heroicon-m-plus" class="sihla-pastilla-icono" /></button>
                                            </span>
                                            @if (filled($renglon['unidad'] ?? null))
                                                <span class="sihla-linea-unidad">{{ $renglon['unidad'] }}</span>
                                            @endif
                                        </td>
                                        <td class="sihla-num">
                                            <input
                                                type="text" inputmode="decimal" class="bdr-monto"
                                                wire:model.live.blur="{{ $ruta }}.precio"
                                                x-on:keydown.enter.prevent="$el.blur()" x-on:focus="$el.select()"
                                                placeholder="{{ $esNuevo ? $cifra($hecho['precio'] ?? null) : '' }}"
                                                aria-label="Precio unitario"
                                            >
                                        </td>
                                        <td class="sihla-num">
                                            @include('livewire.partials.descuento-del-renglon')
                                        </td>
                                        <td class="sihla-num sihla-fuerte">{{ $hecho === null ? '—' : 'L. '.$cifra($hecho['total']) }}</td>
                                        <td class="sihla-col-acc">
                                            <button type="button" class="sihla-anular" wire:click="quitar('{{ $lista }}', {{ $posicion }})" wire:loading.attr="disabled" title="Quitar este renglón" aria-label="Quitar este renglón">
                                                <x-filament::icon icon="heroicon-m-x-mark" class="sihla-anular-icono" />
                                            </button>
                                        </td>
                                    </tr>
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            <div class="sihla-factura-pie">
                @if (filled($calculo['aviso'] ?? null))
                    <p class="bdr-aviso" role="status">
                        <x-filament::icon icon="heroicon-m-exclamation-triangle" class="bdr-aviso-icono" />
                        <span>{{ $calculo['aviso'] }}</span>
                    </p>
                @endif

                <div class="sihla-pie-fila">
                    <dl class="sihla-pie-cifras">
                        @foreach ($cifras as $llave => $rotulo)
                            <div @class(['sihla-pie-cifra', 'sihla-pie-descuento' => $llave === 'descuentos' && (float) ($calculo[$llave] ?? 0) > 0])>
                                <dt>{{ $rotulo }}</dt>
                                <dd>{{ $llave === 'descuentos' && (float) ($calculo[$llave] ?? 0) > 0 ? '− ' : '' }}{{ $cifra($calculo[$llave] ?? null) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    <div class="sihla-pie-total">
                        <span>Total</span>
                        <strong>L. {{ $cifra($calculo['total'] ?? null) }}</strong>
                    </div>
                </div>

                @if (isset($calculo['total']))
                    <div class="sihla-pie-reparto">
                        @if ((float) $factura->total !== (float) $calculo['total'])
                            <span class="sihla-reparto">Antes <strong>L. {{ $cifra($factura->total) }}</strong></span>
                        @endif
                        @if ($pagador !== null)
                            <label class="sihla-reparto bdr-seguro">
                                {{ $pagador }} pone L.
                                <input type="text" inputmode="decimal" wire:model.live.blur="datos.cubre_el_seguro" placeholder="{{ $cifra($calculo['seguro'] ?? null) }}" x-on:keydown.enter.prevent="$el.blur()" x-on:focus="$el.select()" title="Vacío, se reparte como está en la cuenta" aria-label="Cuánto pone el seguro">
                            </label>
                            @if ($calculo['recortado'])
                                <span class="sihla-reparto sihla-reparto-saldo" title="Para que pague lo que no cubre, tocá «Seguro» en ese renglón">Puede poner hasta <strong>L. {{ $cifra($calculo['seguro']) }}</strong></span>
                            @endif
                        @endif
                        @if ($pagador !== null && (float) $calculo['no_cubre'] > 0)
                            <span class="sihla-reparto" title="Lo paga el paciente. Para que lo pague el seguro, tocá «Seguro» en el renglón">Copago por lo que no cubre <strong>L. {{ $cifra($calculo['no_cubre']) }}</strong></span>
                        @endif
                        @if ((float) $calculo['ya_pago'] > 0)
                            <span class="sihla-reparto">El paciente ya pagó <strong>L. {{ $cifra($calculo['ya_pago']) }}</strong></span>
                        @endif
                        @if ($calculo['cobrar'] ?? false)
                            <span class="sihla-reparto sihla-reparto-saldo">Al paciente le falta pagar <strong>L. {{ $cifra($calculo['saldo']) }}</strong></span>
                        @elseif (filled($calculo['devolver'] ?? null))
                            <span class="sihla-reparto sihla-reparto-saldo">Al paciente le quedan a favor <strong>L. {{ $cifra($calculo['devolver']) }}</strong></span>
                        @else
                            <span class="sihla-reparto">El paciente no debe nada</span>
                        @endif
                    </div>
                @endif
            </div>
        </div>

        {{-- ── Los botones, siempre a la vista ───────────────────────── --}}
        <div class="bdr-pie">
            @if ($calculo['cobrar'] ?? false)
                @php
                    $conQue = $cierre['cobrar_con'] ?? null;
                @endphp
                {{-- Una sola línea: cuánto, con qué y —si es transferencia— a qué banco. --}}
                <div class="bdr-cobro">
                    <span class="bdr-cobro-cuanto">
                        <small>Paga el paciente</small>
                        <strong>L. {{ $cifra($calculo['saldo']) }}</strong>
                    </span>
                    <span class="bdr-formas" role="radiogroup" aria-label="Con qué paga el paciente">
                        @foreach ($formasDePago as $forma)
                            <label class="bdr-forma" title="{{ $forma->etiqueta() }}">
                                <input type="radio" name="cobrar_con" value="{{ $forma->value }}" wire:model.live="cierre.cobrar_con">
                                <span>{{ $forma->name }}</span>
                            </label>
                        @endforeach
                    </span>
                    @if ($conQue === \App\Domain\Enums\FormaDePago::Transferencia->value)
                        <select @class(['bdr-select', 'bdr-banco', 'bdr-falta' => blank($cierre['banco'] ?? null)]) wire:model.live="cierre.banco" aria-label="A qué banco">
                            <option value="">¿A qué banco?</option>
                            @foreach ($bancos as $valor => $nombre)
                                <option value="{{ $valor }}">{{ $nombre }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>
            @endif

            <div class="bdr-botones">
                {{-- Un cobro nunca se hace sin que el botón lo diga (§9.M14). --}}
                <x-filament::button color="success" icon="heroicon-m-check" wire:click="guardar" wire:target="guardar">
                    @if ($calculo['cobrar'] ?? false)
                        Cobrar L. {{ $cifra($calculo['saldo']) }} y guardar
                    @else
                        Guardar
                    @endif
                </x-filament::button>
                <x-filament::button color="gray" x-on:click="if (! $wire.sucio || confirm('Hay cambios sin guardar. ¿Cerrar y perderlos?')) $wire.$parent.unmountAction()">Cerrar</x-filament::button>
            </div>
        </div>

    <style>
        [x-cloak] { display: none !important; }
        .bdr { display: flex; flex-direction: column; gap: .75rem; }
        .bdr .sihla-factura { margin-top: 0; }
        .bdr .dsc { margin-bottom: 0; }
        .bdr-tenue { margin-left: .35rem; color: rgb(113 113 122); font-weight: 400; }

        /* ── El cliente, plegado en una línea ── */
        .bdr-cliente, .bdr-buscador {
            border: 1px solid rgb(228 228 231); border-radius: .75rem; background: rgb(255 255 255);
        }
        .bdr-buscador { padding: .85rem 1rem 1rem; }
        .bdr-barra {
            display: flex; align-items: center; gap: .65rem; width: 100%; padding: .55rem .85rem;
            border: 0; border-radius: .75rem; background: transparent; cursor: pointer; text-align: left;
        }
        .bdr-barra:hover { background: rgb(250 250 250); }
        .bdr-barra:focus-visible { outline: 2px solid rgb(217 119 6); outline-offset: -2px; }
        .bdr-barra-signo {
            flex: none; display: inline-flex; align-items: center; justify-content: center;
            width: 1.6rem; height: 1.6rem; border-radius: .45rem; color: rgb(217 119 6); background: rgb(254 243 199);
        }
        .bdr-barra-signo svg { width: .95rem; height: .95rem; }
        .bdr-barra-titulo { flex: none; font-size: .875rem; font-weight: 600; color: rgb(24 24 27); }
        .bdr-barra-valor {
            flex: 1 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
            font-size: .82rem; font-weight: 500; color: rgb(63 63 70); text-transform: uppercase;
        }
        .bdr-barra-accion { flex: none; font-size: .78rem; font-weight: 600; color: rgb(217 119 6); }
        .bdr-flecha { flex: none; width: 1.05rem; height: 1.05rem; color: rgb(161 161 170); transition: transform .15s ease; }
        .bdr-abierto .bdr-flecha { transform: rotate(180deg); }

        .bdr-campos { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .7rem .85rem; }
        .bdr-cliente .bdr-campos { padding: .75rem 1rem 1rem; border-top: 1px solid rgb(244 244 245); }
        .bdr-campo { display: flex; flex-direction: column; gap: .25rem; min-width: 0; font-size: .74rem; color: rgb(82 82 91); }
        .bdr-campo small { font-size: .7rem; color: rgb(113 113 122); }
        .bdr-doble { grid-column: span 2; }
        .bdr-input, .bdr-select {
            width: 100%; height: 2.25rem; padding: 0 .65rem; border: 0; border-radius: .5rem; outline: none;
            font-size: .85rem; color: rgb(24 24 27); background-color: rgb(255 255 255);
            box-shadow: inset 0 0 0 1px rgb(212 212 216);
        }
        .bdr-input:focus, .bdr-select:focus { box-shadow: inset 0 0 0 2px rgb(217 119 6); }
        .bdr-input:disabled { opacity: .6; cursor: not-allowed; }

        .bdr-resultados { margin-top: .65rem; }
        .bdr-ayuda { margin: .5rem 0 0; font-size: .76rem; color: rgb(113 113 122); }
        .bdr-ayuda-roja { color: rgb(220 38 38); }

        .bdr-fecha { display: inline-flex; flex-wrap: wrap; align-items: center; gap: .35rem; font-size: .8rem; color: rgb(82 82 91); }
        .bdr-fecha strong { font-weight: 600; color: rgb(24 24 27); font-variant-numeric: tabular-nums; }
        .bdr-fecha-icono { width: .85rem; height: .85rem; color: rgb(161 161 170); }
        .dark .bdr-fecha { color: rgb(161 161 170); }
        .dark .bdr-fecha strong { color: rgb(244 244 245); }

        /* ── Lo que se escribe en la hoja ── */
        .bdr-tabla > thead > tr > th.sihla-ancho-cant { width: 8.5rem; }
        .bdr-tabla > thead > tr > th.sihla-ancho-precio { width: 7.5rem; }
        .bdr-tabla > thead > tr > th.sihla-ancho-desc { width: 7rem; }
        .bdr-monto, .bdr-cantidad, .bdr-seguro input {
            border: 0; outline: none; text-align: right; color: rgb(24 24 27);
            font: inherit; font-variant-numeric: tabular-nums;
        }
        .bdr-monto {
            width: 100%; height: 1.9rem; margin-top: -.25rem; padding: 0 .5rem; border-radius: .45rem;
            background: rgb(250 250 250); box-shadow: inset 0 0 0 1px rgb(228 228 231);
        }
        .bdr-monto:focus { background: rgb(255 255 255); box-shadow: inset 0 0 0 2px rgb(217 119 6); }
        /* El del tarifario se lee como un precio, no como un campo vacío. */
        .bdr-monto::placeholder { color: rgb(82 82 91); opacity: 1; }
        .bdr-cantidad { width: 2.6rem; height: 1.5rem; padding: 0; border-radius: .3rem; text-align: center; font-weight: 600; background: transparent; }
        .bdr-cantidad:focus { background: rgb(255 255 255); box-shadow: 0 0 0 2px rgb(217 119 6); }
        .bdr-seguro { display: inline-flex; align-items: center; gap: .3rem; }
        .bdr-seguro input { width: 6rem; padding: .05rem .4rem; border-radius: .35rem; font-weight: 700; background: rgb(255 255 255); box-shadow: inset 0 0 0 1px rgb(212 212 216); }
        .bdr-seguro input:focus { box-shadow: inset 0 0 0 2px rgb(217 119 6); }
        .bdr-seguro input::placeholder { color: rgb(63 63 70); opacity: 1; }

        .bdr-elegir { display: flex; flex-wrap: wrap; gap: .35rem; margin-top: .3rem; }
        .bdr-select { width: auto; max-width: 100%; height: 1.85rem; padding: 0 1.9rem 0 .55rem; font-size: .76rem; }
        .bdr-falta { box-shadow: inset 0 0 0 2px rgb(217 119 6); background-color: rgb(255 251 235); }

        .bdr-aviso { display: flex; align-items: flex-start; gap: .4rem; margin: 0; font-size: .8rem; font-weight: 500; color: rgb(146 64 14); }
        .bdr-aviso-icono { flex: none; width: 1.05rem; height: 1.05rem; margin-top: .05rem; }

        /* ── Los botones, pegados abajo. El -1rem es el margen del que se desliza: sin él se asoma la hoja ── */
        .bdr-pie {
            position: sticky; bottom: -1rem; z-index: 2; margin: 0 -1.5rem -1.5rem; padding: .85rem 1.5rem;
            background: rgb(255 255 255); border-top: 1px solid rgb(228 228 231); border-radius: 0 0 .75rem .75rem;
        }
        .bdr-pie { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem 1.25rem; }
        .bdr-botones { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem; }

        /* ── Quién paga cada renglón ── */
        .bdr-paga { display: inline-flex; border-radius: 999px; background: rgb(244 244 245); padding: .1rem; }
        .bdr-paga-uno { padding: .1rem .55rem; border-radius: 999px; font-size: .68rem; font-weight: 600; line-height: 1.35; color: rgb(113 113 122); cursor: pointer; }
        .bdr-paga-uno:hover { color: rgb(24 24 27); }
        .bdr-paga-uno:focus-visible { outline: 2px solid rgb(217 119 6); outline-offset: 1px; }
        .bdr-paga-seguro, .bdr-paga-seguro:hover { color: rgb(255 255 255); background: rgb(22 163 74); }
        .bdr-paga-paciente, .bdr-paga-paciente:hover { color: rgb(255 255 255); background: rgb(220 38 38); }

        /* ── Lo que paga el paciente, en la misma línea de los botones ── */
        .bdr-cobro { display: flex; flex-wrap: wrap; align-items: center; gap: .6rem .9rem; }
        .bdr-cobro-cuanto { display: flex; flex-direction: column; line-height: 1.15; }
        .bdr-cobro-cuanto small { font-size: .72rem; color: rgb(113 113 122); }
        .bdr-cobro-cuanto strong { font-size: 1.05rem; font-weight: 700; color: rgb(180 83 9); font-variant-numeric: tabular-nums; }
        .bdr-formas { display: inline-flex; padding: .2rem; gap: .15rem; border-radius: .6rem; background: rgb(244 244 245); }
        .bdr-forma { position: relative; cursor: pointer; }
        .bdr-forma input { position: absolute; inset: 0; opacity: 0; cursor: pointer; }
        .bdr-forma span {
            display: block; padding: .4rem .8rem; border-radius: .45rem;
            font-size: .8rem; font-weight: 600; color: rgb(82 82 91);
        }
        .bdr-forma:hover span { color: rgb(24 24 27); }
        .bdr-forma input:checked + span { color: rgb(255 255 255); background: rgb(217 119 6); }
        .bdr-forma input:focus-visible + span { outline: 2px solid rgb(217 119 6); outline-offset: 2px; }
        .bdr-select.bdr-banco { height: 2.3rem; font-size: .8rem; }

        @media (max-width: 40rem) {
            .bdr-campos { grid-template-columns: minmax(0, 1fr); }
            .bdr-doble { grid-column: auto; }
            /* Se desliza la tabla y no el modal: `contain` no deja que lo de adentro lo ensanche. */
            .bdr { contain: inline-size; }
            .bdr-cuerpo { overflow-x: auto; }
            .bdr-tabla { min-width: 38rem; }
            .bdr-pie { margin-inline: -1rem; padding-inline: 1rem; }
            .bdr-cobro, .bdr-formas, .bdr-banco { width: 100%; }
            .bdr-forma { flex: 1 1 0; text-align: center; }
            .bdr .dsc-ninguno { display: none; }
            .bdr .dsc-resumen { overflow: hidden; }
        }

        .dark .bdr-cliente, .dark .bdr-buscador { background: transparent; border-color: rgb(255 255 255 / .1); }
        .dark .bdr-barra:hover { background: rgb(255 255 255 / .03); }
        .dark .bdr-barra-signo { color: rgb(252 211 77); background: rgb(245 158 11 / .14); }
        .dark .bdr-barra-titulo { color: rgb(250 250 250); }
        .dark .bdr-barra-valor { color: rgb(212 212 216); }
        .dark .bdr-barra-accion { color: rgb(251 191 36); }
        .dark .bdr-tenue, .dark .bdr-ayuda, .dark .bdr-campo small { color: rgb(161 161 170); }
        .dark .bdr-ayuda-roja { color: rgb(248 113 113); }
        .dark .bdr-cliente .bdr-campos { border-top-color: rgb(255 255 255 / .08); }
        .dark .bdr-input, .dark .bdr-select { color: rgb(250 250 250); background-color: rgb(39 39 42); box-shadow: inset 0 0 0 1px rgb(255 255 255 / .12); }
        .dark .bdr-input:focus, .dark .bdr-select:focus { box-shadow: inset 0 0 0 2px rgb(217 119 6); }
        .dark .bdr-monto { color: rgb(244 244 245); background: rgb(255 255 255 / .04); box-shadow: inset 0 0 0 1px rgb(255 255 255 / .1); }
        .dark .bdr-monto:focus { background: rgb(24 24 27); box-shadow: inset 0 0 0 2px rgb(217 119 6); }
        .dark .bdr-monto::placeholder { color: rgb(212 212 216); }
        .dark .bdr-cantidad { color: rgb(244 244 245); }
        .dark .bdr-cantidad:focus { background: rgb(24 24 27); }
        .dark .bdr-seguro input { color: rgb(244 244 245); background: rgb(24 24 27); box-shadow: inset 0 0 0 1px rgb(255 255 255 / .15); }
        .dark .bdr-seguro input::placeholder { color: rgb(244 244 245); }
        .dark .bdr-select option, .dark .bdr-input option { color: rgb(244 244 245); background: rgb(39 39 42); }
        .dark .bdr-falta { background-color: rgb(69 51 16); box-shadow: inset 0 0 0 2px rgb(217 119 6); }
        .dark .bdr-aviso { color: rgb(252 211 77); }
        .dark .bdr-paga { background: rgb(255 255 255 / .06); }
        .dark .bdr-paga-uno { color: rgb(161 161 170); }
        .dark .bdr-paga-uno:hover, .dark .bdr-paga-seguro, .dark .bdr-paga-paciente { color: rgb(250 250 250); }
        .dark .bdr-cobro-cuanto small { color: rgb(161 161 170); }
        .dark .bdr-cobro-cuanto strong { color: rgb(252 211 77); }
        .dark .bdr-formas { background: rgb(255 255 255 / .06); }
        .dark .bdr-forma span { color: rgb(161 161 170); }
        .dark .bdr-forma:hover span { color: rgb(250 250 250); }
        .dark .bdr-forma input:checked + span { color: rgb(255 255 255); }
        .dark .bdr-pie { background: rgb(24 24 27); border-top-color: rgb(255 255 255 / .1); }
    </style>
</div>
