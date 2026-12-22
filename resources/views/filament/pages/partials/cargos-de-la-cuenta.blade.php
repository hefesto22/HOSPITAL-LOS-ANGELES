{{--
    La cuenta, leída como lo que va a ser: una factura en construcción.

    ─────────────────────────────────────────────────────────────────────
    POR QUÉ CON FORMA DE DOCUMENTO Y NO DE TABLA DE SISTEMA
    ─────────────────────────────────────────────────────────────────────

    Quien carga tiene que poder mirar la pantalla y ver lo mismo que el
    paciente va a recibir impreso. Una tabla de sistema obliga a traducir;
    un documento se lee de una. Y lo que se lee, se revisa: los errores de
    captura se ven acá, no en caja tres días después.

    Las líneas van en orden ASCENDENTE, como en una factura, y el bloque
    hace scroll solo hasta el final para que la última cargada quede a la
    vista sin buscarla.

    El pie separa exento de gravado y de ISV porque es exactamente lo que
    el formato fiscal hondureño exige totalizar por separado (§8.6.1-3), y
    porque es lo primero que alguien va a querer cruzar cuando algo no
    cuadre.
--}}
@php($cuenta = $cuenta ?? null)
@php($usuario = $usuario ?? null)
@php($cargoAQuitar = $cargoAQuitar ?? null)
@php($restando = $restando ?? false)
{{--
    Lo que esta área carga, y por lo tanto lo que puede quitar: laboratorio
    sus exámenes, consulta externa sus consultas. `null` es sin restricción.
    Se pregunta una vez para toda la cuenta, no renglón por renglón.
--}}
@php($tiposDelArea = \App\Support\CatalogoDelRol::tiposQuePuedeCargar())

@if ($cuenta)
    {{--
        🔴 Se muestran las líneas VIVAS, no las anuladas ni sus reversas.

        Rehacer una línea para aplicarle el descuento deja tres filas en la
        base —la original anulada, su reversa, y la nueva— y las tres suman
        cero entre ellas. Este bloque es el documento que el paciente va a
        recibir, no el libro: mostrarle tres renglones donde compró una caja
        lo vuelve ilegible justo cuando más se necesita revisarlo.

        El rastro completo NO se pierde: vive en «Cargos» y en la bitácora,
        que es donde se lo busca cuando hay que explicar algo.
    --}}
    @php($renglones = $cuenta->renglonesVivos())
    @php($varios = $cuenta->laCargaMasDeUno())
    {{-- El seguro que puede dejar renglones afuera (5-dic-2026); nulo de contado. --}}
    @php($seguroDeLaCuenta = $cuenta->loadMissing('convenio')->convenio->tipo->pagaUnTercero() ? $cuenta->convenio->nombre : null)

    <div class="sihla-factura">
        <div class="sihla-factura-cabecera">
            <span class="sihla-factura-rotulo">
                Cuenta en curso
                @if ($renglones->isNotEmpty())
                    <span class="sihla-factura-cuantos">{{ $renglones->count() }} {{ $renglones->count() === 1 ? 'renglón' : 'renglones' }}</span>
                @endif
            </span>
            <span class="sihla-factura-numero">{{ $cuenta->numero }}</span>
        </div>

        @if ($renglones->isEmpty())
            <p class="sihla-factura-vacia">
                Todavía no tiene nada cargado. Escaneá el primer ítem arriba, o tocá uno de los atajos.
            </p>
        @else
            {{--
                Con el desglose de una cirugía abierto, el cuerpo deja de
                tener alto propio: una tabla con scroll adentro de otra con
                scroll, adentro de un modal con scroll, era leer por una
                rendija. Abierto, crece y el que se desplaza es el modal.
            --}}
            {{--
                Arranca arriba (7-dic-2026): con la lista en orden
                alfabético lo último que se cargó ya no está al final.
            --}}
            <div class="sihla-factura-cuerpo {{ $this->paqueteAbierto ? 'sihla-factura-cuerpo-libre' : '' }}">
                {{--
                    Anchos fijos (11-nov-2026): con el ancho automático cada
                    renglón nuevo movía las columnas —«Cant.» saltaba de
                    lugar al cargar un honorario con nombre largo— y la
                    vista bailaba mientras se armaba la cuenta.
                --}}
                <table class="sihla-factura-tabla">
                    <thead>
                        <tr>
                            <th class="sihla-col-n">#</th>
                            <th>Descripción</th>
                            <th class="sihla-num sihla-ancho-cant">Cant.</th>
                            <th class="sihla-num sihla-opc sihla-ancho-precio">P. unit.</th>
                            <th class="sihla-num sihla-opc sihla-ancho-desc">Desc.</th>
                            <th class="sihla-num sihla-ancho-importe">Importe</th>
                            <th class="sihla-col-acc"><span class="sihla-sr">Quitar</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($renglones as $indice => $renglon)
                            @php($paquete = $renglon->presupuestoDelPaquete())

                            @php($tipo = $renglon->tipo())
                            @php($delPersonal = $renglon->ultimaEntrega()?->item?->esHonorarioDelPersonal() === true)
                            @php($deQuien = $renglon->deQuien())
                            @php($porcentaje = $renglon->porcentajeDeDescuento())
                            @php($regimen = $renglon->regimenQueSeDice())
                            @php($masYMenos = $paquete === null && $tipo !== \App\Domain\Enums\TipoItem::Honorario && $renglon->sePuedeQuitar() && $renglon->esDeLosTipos($tiposDelArea))
                            @php($idUltima = $renglon->ultimaEntrega()?->id)

                            <tr class="{{ $paquete !== null ? 'sihla-fila-paquete' : '' }}">
                                <td class="sihla-col-n">{{ $indice + 1 }}</td>

                                {{--
                                    Qué es, arriba; de quién o de qué tipo,
                                    abajo. El ícono dice el tipo de un
                                    vistazo —el honorario, el medicamento,
                                    el examen— y el «Exento» que iba en cada
                                    renglón ya no va: casi todo lo es, y lo
                                    que no, se marca (ver
                                    `RenglonDeCuenta::regimenQueSeDice()`).
                                --}}
                                <td>
                                    <div class="sihla-linea">
                                        <span
                                            class="sihla-linea-icono"
                                            data-tipo="{{ $delPersonal ? 'personal' : ($tipo->value ?? 'otro') }}"
                                            title="{{ $delPersonal ? 'Honorario del personal' : ($tipo?->etiquetaCorta() ?? 'Otro') }}"
                                            aria-hidden="true"
                                        >
                                            <x-filament::icon
                                                :icon="$delPersonal ? 'heroicon-o-user-group' : ($tipo?->icono() ?? 'heroicon-o-ellipsis-horizontal-circle')"
                                                class="sihla-linea-icono-svg"
                                            />
                                        </span>

                                        <div class="sihla-linea-cuerpo">
                                            <span class="sihla-linea-texto">
                                                {{ $renglon->titulo() }}
                                                @if ($paquete !== null)
                                                    <span class="sihla-etiqueta-paquete">Paquete</span>
                                                @endif
                                            </span>

                                            <span class="sihla-linea-nota">
                                                @if ($deQuien !== null)
                                                    <span class="sihla-linea-medico">{{ $deQuien }}</span>
                                                @else
                                                    <span>{{ $delPersonal ? 'Honorario del personal' : ($tipo?->etiquetaCorta() ?? 'Otro') }}</span>
                                                @endif

                                                {{--
                                                    El nombre aparece solo si
                                                    hay más de una persona
                                                    cargando. Con una sola se
                                                    repetiría en cada renglón
                                                    sin decir nada.
                                                --}}
                                                @if ($varios && $renglon->quien)
                                                    <span class="sihla-linea-sep" aria-hidden="true">·</span>
                                                    <span>{{ $renglon->quien }}</span>
                                                @endif
                                                @if ($renglon->cuantasEntregas() > 1)
                                                    <span class="sihla-linea-sep" aria-hidden="true">·</span>
                                                    <span>{{ $renglon->cuantasEntregas() }} entregas</span>
                                                @endif
                                                @if ($renglon->esTardio())
                                                    <span class="sihla-chip sihla-chip-tardio">Cargo tardío</span>
                                                @endif
                                                @if ($seguroDeLaCuenta !== null && $renglon->noLoCubreElSeguro())
                                                    <span class="sihla-chip sihla-chip-nocubre" title="Lo paga el paciente completo">No lo cubre {{ $seguroDeLaCuenta }}</span>
                                                @endif
                                                @if ($regimen !== null)
                                                    <span class="sihla-chip sihla-chip-isv">{{ $regimen }}</span>
                                                @endif
                                            </span>
                                        </div>
                                    </div>
                                </td>

                                {{--
                                    La cantidad y su envase juntos: «1
                                    FRASCO 60 ML» y no un «60» suelto que
                                    nadie entregó. El rótulo solo aparece
                                    cuando se cobró por envase.
                                --}}
                                {{--
                                    El − y el + (7-dic-2026): uno más o uno
                                    menos de lo mismo sin volver a buscarlo.
                                    Restan y suman sobre la ÚLTIMA entrega,
                                    como la ✕. En 1 el − no resta: para
                                    quitar el último está la ✕. Los
                                    honorarios y el paquete no los llevan.
                                --}}
                                <td class="sihla-num">
                                    @if ($masYMenos)
                                        <span class="sihla-pastilla" wire:key="pastilla-{{ $idUltima }}">
                                            <button
                                                type="button"
                                                class="sihla-pastilla-boton"
                                                wire:click="restarUno({{ $idUltima }})"
                                                wire:loading.attr="disabled"
                                                @disabled(! $renglon->cantidad->mayorQue('1'))
                                                title="{{ $renglon->cantidad->mayorQue('1') ? 'Restar uno' : 'Para quitar el último, usá la ✕' }}"
                                                aria-label="Restar uno"
                                            ><x-filament::icon icon="heroicon-m-minus" class="sihla-pastilla-icono" /></button>
                                            <span class="sihla-pastilla-n">{{ rtrim(rtrim($renglon->cantidad->redondeado(4), '0'), '.') }}</span>
                                            <button
                                                type="button"
                                                class="sihla-pastilla-boton sihla-pastilla-mas"
                                                wire:click="sumarUno({{ $idUltima }})"
                                                wire:loading.attr="disabled"
                                                title="Sumar uno"
                                                aria-label="Sumar uno"
                                            ><x-filament::icon icon="heroicon-m-plus" class="sihla-pastilla-icono" /></button>
                                        </span>
                                    @else
                                        {{ rtrim(rtrim($renglon->cantidad->redondeado(4), '0'), '.') }}
                                    @endif
                                    @if ($renglon->unidad)
                                        <span class="sihla-linea-unidad">{{ $renglon->unidad }}</span>
                                    @endif
                                </td>
                                <td class="sihla-num sihla-opc">{{ number_format((float) $renglon->precioUnitario, 2) }}</td>
                                <td class="sihla-num sihla-opc">
                                    @if ($renglon->descuento->esCero())
                                        <span class="sihla-nada">—</span>
                                    @else
                                        <span class="sihla-desc">− {{ number_format((float) $renglon->descuento->redondeado(2), 2) }}</span>
                                        @if ($porcentaje !== null)
                                            <span class="sihla-desc-pct">{{ $porcentaje }}</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="sihla-num sihla-fuerte">{{ $renglon->importe()->formateado() }}</td>

                                <td class="sihla-col-acc">
                                    @if ($renglon->sePuedeQuitar() && $renglon->esDeLosTipos($tiposDelArea))
                                        @php($ultima = $renglon->ultimaEntrega())
                                        @php($pideMotivo = $renglon->pideMotivoParaQuitar($usuario))
                                        {{--
                                            Quita la ÚLTIMA entrega, no el
                                            renglón entero: borrar de un
                                            clic algo que se cargó bien
                                            hace horas no es lo que alguien
                                            quiere decir con la ✕ sobre una
                                            lista que está armando. Dos
                                            clics quitan las dos.

                                            🔴 Dos ✕ distintas, y la
                                            diferencia no es cosmética.

                                            Si la línea es tuya y de
                                            recién, quita de una: es un
                                            error de tecleo y pedir una
                                            justificación por eso produce
                                            «aaaaaaaaaa», no auditoría.

                                            Si la puso otro turno, o ya no
                                            es de recién, abre el campo del
                                            porqué. Ahí quitarla dejó de
                                            ser corregir un tecleo — el
                                            medicamento pudo salir del
                                            carro, y quien la puso merece
                                            saber por qué desapareció.

                                            `wire:loading.attr` apaga el
                                            botón mientras viaja: dos clics
                                            seguidos anularían dos veces el
                                            mismo cargo, y el segundo
                                            revienta contra un estado que
                                            ya no es pendiente.
                                        --}}
                                        <button
                                            type="button"
                                            wire:click="{{ $pideMotivo ? 'pedirElMotivo' : 'quitarCargo' }}({{ $ultima?->id }})"
                                            wire:loading.attr="disabled"
                                            wire:target="quitarCargo({{ $ultima?->id }})"
                                            class="sihla-anular {{ $pideMotivo ? 'sihla-anular-pregunta' : '' }}"
                                            title="{{ $pideMotivo
                                                ? 'Quitar — hay que decir por qué'
                                                : ($renglon->cuantasEntregas() > 1
                                                    ? 'Quitar la última entrega ('.rtrim(rtrim((string) $ultima?->cantidad, '0'), '.').')'
                                                    : 'Quitar esta línea') }}"
                                        >
                                            <x-filament::icon icon="heroicon-m-x-mark" class="sihla-anular-icono" />
                                        </button>
                                    @endif
                                </td>
                            </tr>

                            {{--
                                El campo del porqué, debajo de la línea que
                                se va a quitar.

                                Va acá y no en un modal aparte: un modal
                                encima del modal de cargar no se puede
                                montar en esta pantalla —ya se probó, el
                                clic no hace nada y no da error— y además
                                taparía justo la línea que hay que mirar
                                para decidir.
                            --}}
                            {{--
                                El desglose del paquete presupuestado
                                (ADR-0009): qué de la cirugía ya se le dio
                                al paciente y qué falta.

                                Va debajo del renglón y plegado, como la
                                bitácora: la familia lee UN número y el
                                turno abre el detalle cuando lo necesita.
                            --}}
                            @if ($paquete !== null)
                                {{--
                                    🔴 `wire:key` NO ES OPCIONAL ACÁ.

                                    Sin él, Livewire REEMPLAZA este pedazo
                                    del DOM en cada actualización en vez de
                                    reconciliarlo, y con el nodo nuevo se
                                    van el desplegado y la posición del
                                    scroll. Con la key, es el mismo nodo y
                                    solo cambia lo que cambió.
                                --}}
                                <tr class="sihla-desglose-fila" wire:key="paquete-{{ $paquete->id }}">
                                    <td colspan="7" class="sihla-desglose-celda">
                                        @include('filament.pages.partials.desglose-del-paquete', [
                                            'presupuesto' => $paquete,
                                            'descuentoDeFarmacia' => $renglon->ultimaEntrega()?->descuento_comercial,
                                        ])
                                    </td>
                                </tr>
                            @endif

                            @if ($renglon->sePuedeQuitar() && $cargoAQuitar === $renglon->ultimaEntrega()?->id)
                                <tr class="sihla-motivo-fila">
                                    <td colspan="7">
                                        <div class="sihla-motivo">
                                            <label for="sihla-motivo-campo">
                                                {{ $restando ? '¿Por qué se resta uno?' : '¿Por qué se quita?' }} Lo puso
                                                <strong>{{ $renglon->quienPusoLaUltima() ?? 'otro turno' }}</strong>
                                                y queda escrito en la bitácora de la cuenta.
                                            </label>
                                            <div class="sihla-motivo-fila-campos">
                                                <input
                                                    id="sihla-motivo-campo"
                                                    type="text"
                                                    wire:model="motivoDeQuitar"
                                                    wire:keydown.enter="quitarConMotivo"
                                                    class="sihla-motivo-campo"
                                                    style="text-transform: uppercase"
                                                    placeholder="El paciente pidió traslado y no se le administró."
                                                    autofocus
                                                >
                                                <button
                                                    type="button"
                                                    wire:click="quitarConMotivo"
                                                    wire:loading.attr="disabled"
                                                    wire:target="quitarConMotivo"
                                                    class="sihla-motivo-quitar"
                                                >{{ $restando ? 'Restar uno' : 'Quitar' }}</button>
                                                <button
                                                    type="button"
                                                    wire:click="cancelarQuitar"
                                                    class="sihla-motivo-cancelar"
                                                >Cancelar</button>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>

            @php($descuentos = (float) $cuenta->total_descuento)
            @php($armado = $armado ?? null)

            {{--
                🔴 EL ORDEN DE ESTAS LÍNEAS NO ES DECORATIVO: ES LA CUENTA.

                `base_exenta` y `base_gravada` ya vienen NETAS del descuento
                —son el subtotal repartido, y el subtotal es bruto menos
                descuentos (`CalculadoraDeCargo`, paso 4)—. Con «Descuentos»
                abajo del ISV, quien sume de arriba hacia abajo llega a un
                total que no es el que dice el renglón TOTAL, y una factura
                que no cuadra a simple vista no la firma nadie.

                Con el bruto primero, la resta se lee sola:
                bruto − descuentos = exento + gravado, más ISV, igual TOTAL.

                Y va SIEMPRE, no solo cuando hay descuento: un renglón que
                aparece y desaparece deja la duda de si esta vez no hubo
                descuento o si el sistema no lo mostró.
            --}}
            {{--
                El pie en dos franjas (11-nov-2026, «más compacto»): las
                cifras en una fila que se lee de izquierda a derecha en el
                mismo orden de la cuenta —bruto, descuentos, exento, gravado,
                ISV— y el TOTAL grande a la derecha; abajo, a quién le toca
                cuánto. Antes eran nueve renglones apilados que empujaban el
                historial fuera de la pantalla.
            --}}
            @php($abonado = $cuenta->abonado())

            <div class="sihla-factura-pie">
                <div class="sihla-pie-fila">
                    <dl class="sihla-pie-cifras">
                        <div class="sihla-pie-cifra">
                            <dt>Bruto</dt>
                            <dd>{{ number_format((float) $cuenta->total_bruto, 2) }}</dd>
                        </div>
                        <div @class(['sihla-pie-cifra', 'sihla-pie-descuento' => $descuentos !== 0.0])>
                            <dt>Descuentos</dt>
                            <dd>{{ $descuentos === 0.0 ? '0.00' : '− '.number_format($descuentos, 2) }}</dd>
                        </div>
                        <div class="sihla-pie-cifra">
                            <dt>Exento</dt>
                            <dd>{{ number_format((float) $cuenta->total_exento, 2) }}</dd>
                        </div>
                        <div class="sihla-pie-cifra">
                            <dt>Gravado</dt>
                            <dd>{{ number_format((float) $cuenta->total_gravado, 2) }}</dd>
                        </div>
                        <div class="sihla-pie-cifra">
                            <dt>ISV</dt>
                            <dd>{{ number_format((float) $cuenta->total_isv, 2) }}</dd>
                        </div>
                    </dl>

                    <div class="sihla-pie-total">
                        <span>Total</span>
                        <strong>{{ $cuenta->saldo()->formateado() }}</strong>
                    </div>
                </div>

                <div class="sihla-pie-reparto">
                    <span class="sihla-reparto">Le toca al paciente <strong>{{ $cuenta->saldoDelPaciente()->formateado() }}</strong></span>

                    @if (! $cuenta->saldoDeLaAseguradora()->esCero())
                        <span class="sihla-reparto">Le toca a {{ $cuenta->convenio->nombre }} <strong>{{ $cuenta->saldoDeLaAseguradora()->formateado() }}</strong></span>
                    @endif

                    {{--
                        Lo que ya pagaron: solo si hay abonos. Con la cuenta
                        sin pagar, «Abonado 0.00» y un saldo igual al total
                        no dicen nada. El saldo es DERIVADO: total menos los
                        abonos vivos; anular un recibo lo cambia en el acto.
                    --}}
                    @if (! $abonado->esCero())
                        @php($saldo = $cuenta->saldoPendiente())

                        <span class="sihla-reparto">Abonado <strong>&minus; {{ number_format((float) $abonado->redondeado(2), 2) }}</strong></span>
                        <span class="sihla-reparto sihla-reparto-saldo">
                            {{ $saldo->esNegativo() ? 'Saldo a favor' : 'Saldo' }}
                            <strong>
                                {{ number_format((float) ($saldo->esNegativo()
                                    ? $cuenta->saldoAFavor()->redondeado(2)
                                    : $saldo->redondeado(2)), 2) }}
                            </strong>
                        </span>
                    @endif
                </div>

                {{--
                    El descuento que está puesto pero todavía no tocó ninguna
                    línea. Sin esto la pantalla se ve inerte: se teclea 30,
                    se escribe el motivo, y abajo no cambia nada — porque los
                    cargos ya asentados no se tocan. Decirlo junto a los
                    números es la diferencia entre «el sistema no hizo nada»
                    y «está armado y espera la próxima línea».

                    Los de servicios y honorarios se leen de la cuenta: es lo
                    que quedó guardado, no lo que se está tecleando.
                --}}
                @php($notas = [])
                @if (filled($armado) && (float) $armado > 0)
                    @php($notas[] = 'Descuento en farmacia · '.rtrim(rtrim(number_format((float) $armado, 2), '0'), '.').' % aplicado a toda la cuenta')
                @endif
                @foreach (['servicios', 'honorarios'] as $rubroDelPie)
                    @if ($cuenta->{'descuento_'.$rubroDelPie.'_monto'} !== null)
                        @php($notas[] = 'Descuento en '.$rubroDelPie.' · L '.number_format((float) $cuenta->{'descuento_'.$rubroDelPie.'_monto'}, 2).' repartido entre lo cargado')
                    @elseif ($cuenta->{'descuento_'.$rubroDelPie} !== null)
                        @php($notas[] = 'Descuento en '.$rubroDelPie.' · '.rtrim(rtrim(number_format((float) $cuenta->{'descuento_'.$rubroDelPie} * 100, 2), '0'), '.').' %, cada renglón hasta su tope')
                    @endif
                @endforeach

                @if ($notas !== [])
                    <p class="sihla-pie-notas">{{ implode(' · ', $notas) }}</p>
                @endif
            </div>
        @endif

        {{--
            ─────────────────────────────────────────────────────────────
            🔴 LA BITÁCORA: LO QUE LA FACTURA NO PUEDE MOSTRAR
            ─────────────────────────────────────────────────────────────

            Arriba está el DOCUMENTO —lo que el paciente va a recibir
            impreso— y por eso esconde las anuladas y sus reversas: tres
            filas que suman cero vuelven ilegible justo lo que hay que
            revisar.

            Esto es el LIBRO. En el cambio de turno la pregunta no es
            «cuánto va la cuenta», es qué pasó acá: quién cargó qué, a qué
            hora, qué se quitó, quién lo quitó y por qué. Con solo las
            vivas, una línea que el turno anterior puso y alguien quitó es
            una línea que nunca existió — y eso es lo que después nadie
            puede explicar.

            Cerrada por defecto: se abre cuando hace falta y no le roba
            pantalla a lo que se usa cien veces por turno.
        --}}
        {{--
            🔴 La caja también va al libro (11-oct-2026): «Abonado − 26.95»
            sin un renglón que lo explique es plata que nadie sabe de
            dónde salió.

            Rediseño del 12-oct-2026: un solo hilo, lo más reciente
            arriba y agrupado por día, contado como pasó —agregó, quitó,
            cambió, cobró, facturó, anuló— en vez de las filas crudas de
            la base (ver HistorialDeLaCuenta). Antes, cambiar el descuento
            del paquete dejaba cuatro renglones con «· -1 · Reversa»;
            ahora es uno: «Cambió APENDICECTOMIA de L. 1,000.00 a
            L. 925.60», con su motivo.

            Abierto y cerrado viven en Alpine y no en un `<details>`: el
            morph de Livewire le borra el `open` a un `<details>` en cada
            re-render (lección del desglose del paquete), y el estado de un
            `x-data` lo conserva.
        --}}
        @include('filament.pages.partials.historial-de-la-cuenta', ['cuenta' => $cuenta])
    </div>

    @include('filament.pages.partials.estilos-de-la-factura-en-curso')
@endif
