{{--
    El cierre de caja impreso (Mauricio, 3-dic-2026; rediseñado el
    1-ene-2027: «mejor diseño, optimizando espacio y ahorrando tinta,
    manteniendo sus colores característicos»).

    De arriba abajo: quién abrió y quién cerró; lo cobrado, la gaveta y el
    POS en tres columnas; las transferencias con su banco y su número de
    referencia, y una casilla para marcarlas en el estado de cuenta; el
    efectivo y la tarjeta; lo facturado, y las firmas.

    Ahorra tinta: ningún fondo de color. El azul va en líneas y títulos, y
    el verde, el rojo y el ámbar solo en la palabra del resultado.

    Los números salen de `ArqueoDelTurno`: los mismos que vio quien cerró.
    Un turno que sigue abierto sale como corte parcial.

    ⚠️ Estilos propios y nada de Tailwind: se abre en una pestaña o en un
    iframe, fuera del CSS del panel.
--}}
@php($turno = $arqueo['turno'])
@php($logo = $sede->logoIncrustado())
@php($telefono = $sede->telefonoImpreso())
@php($alPie = str_replace(['"', '\\', '<', '>', "\n", "\r"], '', 'Cierre de caja '.$turno->numero.' · '.$turno->etiquetaCorta()))
@php($dinero = fn (string $monto): string => 'L '.number_format((float) $monto, 2))
@php($tono = fn (?string $resultado): string => match (true) { $resultado === null => '', $resultado === 'CUADRA' => 'bien', str_starts_with($resultado, 'FALTAN') => 'mal', default => 'ojo' })
@php($pasoDeUnDia = ! $turno->abierto_en->isSameDay($turno->cerrado_en ?? now()))
@php($cuantas = fn (int $numero, string $una, string $varias): string => $numero.' '.($numero === 1 ? $una : $varias))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $turno->numero }}</title>
    <style>
        @page {
            size: letter;
            margin: 10mm 12mm 12mm;

            @bottom-left {
                content: "{!! $alPie !!}";
                font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 9px; color: #475569;
            }

            @bottom-right {
                content: "Página " counter(page) " de " counter(pages);
                font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 9px; color: #475569;
            }
        }
        * { box-sizing: border-box; }
        html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }

        :root {
            --tinta: #0f172a; --texto: #1e293b; --suave: #475569; --raya: #cbd5e1; --raya-fina: #e2e8f0;
            --marca: #0c4a6e; --marca-viva: #0ea5e9; --bien: #15803d; --mal: #b91c1c; --ojo: #a16207;
        }

        body {
            margin: 0; background: #e5e7eb; color: var(--texto); font-variant-numeric: tabular-nums;
            font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 12px; line-height: 1.35;
        }
        body.incrustada { background: #fff; }
        body.incrustada .hoja { margin: 0 auto; }

        .hoja { width: 816px; min-height: 1056px; margin: 0 auto; padding: 38px 46px; background: #fff; }

        .barra { max-width: 816px; margin: 8px auto; display: flex; gap: 8px; justify-content: flex-end; }
        .barra button, .barra a {
            padding: 6px 14px; font-size: 12px; border-radius: 6px; cursor: pointer;
            border: 1px solid #d4d4d8; background: #fff; color: #111; text-decoration: none;
        }

        h1, h2, p { margin: 0; }
        h2 { color: var(--marca); font-size: 14px; }
        b { color: var(--tinta); }
        .entre { display: flex; justify-content: space-between; align-items: baseline; gap: 16px; }

        .encabezado { display: flex; justify-content: space-between; align-items: flex-end; gap: 24px; }
        .logo { display: block; max-width: 188px; max-height: 48px; margin-bottom: 6px; }
        .membrete { font-size: 11px; color: var(--suave); }
        .documento { text-align: right; font-size: 13px; color: var(--tinta); white-space: nowrap; }
        .documento h1 { margin-bottom: 4px; font-size: 20px; line-height: 1.1; color: var(--marca); }

        .franja { height: 0; margin: 10px 0; border-top: 3px solid var(--marca-viva); position: relative; }
        .franja::before { content: ""; position: absolute; top: -3px; left: 0; width: 70%; border-top: 3px solid var(--marca); }

        .parcial { margin-bottom: 10px; font-weight: 700; color: var(--ojo); }

        .gente { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 28px; }
        .gente span { color: var(--suave); }

        .cuentas { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 28px; margin-top: 16px; }
        .cuenta { display: flex; flex-direction: column; gap: 4px; }
        .cuenta h2 { margin-bottom: 2px; padding-bottom: 4px; border-bottom: 1px solid var(--marca); font-size: 12.5px; }
        .cuenta .entre { gap: 8px; }
        .cuenta .entre span:last-child { white-space: nowrap; }
        .cuenta .cierra { margin-top: auto; padding-top: 5px; border-top: 1px solid var(--raya); font-size: 13.5px; font-weight: 700; color: var(--marca); }
        .cuenta .bien { color: var(--bien); }
        .cuenta .mal { color: var(--mal); }
        .cuenta .ojo { color: var(--ojo); }
        .cuenta svg { width: 13px; height: 13px; margin-right: 4px; vertical-align: -2px; }
        .notas { margin-top: 10px; white-space: pre-line; }

        .lista { margin-top: 20px; }
        .lista > .entre span { font-size: 11px; color: var(--suave); }
        .lista table { width: 100%; margin-top: 8px; border-collapse: collapse; table-layout: fixed; line-height: 1.3; }
        .lista th, .lista td { padding: 3px 8px 3px 0; text-align: left; vertical-align: baseline; overflow-wrap: anywhere; }
        .lista th:last-child, .lista td:last-child { padding-right: 0; text-align: right; white-space: nowrap; overflow-wrap: normal; }
        .lista thead th { padding-top: 0; font-size: 10.5px; font-weight: 600; color: var(--suave); border-bottom: 1px solid var(--marca); }
        .lista tbody td { border-bottom: 1px solid var(--raya-fina); }
        .lista tbody tr:last-child td { border-bottom: 0; }
        .lista tfoot td { padding-top: 6px; font-weight: 700; color: var(--marca); border-top: 1px solid var(--marca); }
        .lista .recibo, .lista .hora { white-space: nowrap; }
        .lista .recibo { font-size: 11px; }
        .lista .referencia { font-weight: 700; color: var(--tinta); }
        .lista .sin-referencia { color: var(--ojo); }
        .casilla { display: inline-block; width: 11px; height: 11px; border: 1px solid var(--marca); border-radius: 2px; vertical-align: -1px; }
        .al-pie { margin-top: 6px; font-size: 11.5px; color: #334155; }
        .al-pie strong { color: var(--mal); }

        .facturado { margin-top: 18px; padding-top: 8px; border-top: 1px solid var(--raya); }
        .firmas { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 60px; margin-top: 52px; text-align: center; }
        .firmas div { padding-top: 5px; border-top: 1px solid var(--texto); }
        .pie { margin-top: 16px; font-size: 11px; color: var(--suave); }
        .pie strong { color: var(--marca); }

        @media print {
            body { background: #fff; }
            .hoja { width: auto; min-height: 0; margin: 0; padding: 0; }
            .no-imprime { display: none !important; }
            .lista thead { display: table-header-group; }
            .lista tfoot { display: table-row-group; }
            .lista tr, .cuentas, .final { break-inside: avoid; }
            .lista h2 { break-after: avoid; }
        }
    </style>
</head>
<body class="{{ ($incrustada ?? false) ? 'incrustada' : '' }}">
    @unless ($incrustada ?? false)
        <div class="barra no-imprime">
            <button type="button" onclick="window.print()">Imprimir</button>
            <a href="{{ url()->previous() }}">Volver</a>
        </div>
    @endunless

    <div class="hoja">
        <header class="encabezado">
            <div>
                @if ($logo)
                    <img src="{{ $logo }}" alt="{{ $sede->nombre }}" class="logo">
                @endif
                <p class="membrete"><b>{{ mb_strtoupper($sede->razon_social) }}</b> · R.T.N. {{ $sede->rtn ?? '—' }}{{ $telefono ? ' · Tel. '.$telefono : '' }}</p>
            </div>
            <div class="documento">
                <h1>Cierre de caja</h1>
                @if (filled($turno->nombre))
                    <b>{{ $turno->nombre }}</b> ·
                @endif
                {{ $turno->numero }}
            </div>
        </header>

        <div class="franja"></div>

        @unless ($arqueo['cerrado'])
            <p class="parcial">TURNO ABIERTO · CORTE PARCIAL: TODAVÍA NO SE CONTÓ LA GAVETA</p>
        @endunless

        <section class="gente">
            <div><span>Abrió</span> <b>{{ mb_strtoupper($arqueo['abrio']) }}</b><br>{{ $arqueo['abiertoEn'] }}, con {{ $dinero($arqueo['fondo']) }}</div>
            @if ($arqueo['cerrado'])
                <div><span>Cerró</span> <b>{{ mb_strtoupper((string) $arqueo['cerro']) }}</b><br>{{ $arqueo['cerradoEn'] }}, contó {{ $dinero((string) $arqueo['contado']) }}</div>
            @else
                <div><span>Cerró</span> <b>—</b><br>Sigue abierto</div>
            @endif
        </section>

        <section class="cuentas">
            <div class="cuenta">
                <h2>Cobrado en el turno</h2>
                @foreach ($arqueo['formas'] as $forma)
                    <div class="entre"><span>{{ $forma['etiqueta'] }}</span><span>{{ $dinero($forma['monto']) }}</span></div>
                @endforeach
                <div class="entre cierra"><span>Total</span><span>{{ $dinero($arqueo['cobrado']) }}</span></div>
            </div>

            <div class="cuenta">
                <h2>Efectivo en la gaveta</h2>
                <div class="entre"><span>Fondo con que abrió</span><span>{{ $dinero($arqueo['fondo']) }}</span></div>
                <div class="entre"><span>Tenía que haber</span><span>{{ $dinero($arqueo['esperado']) }}</span></div>
                @if ($arqueo['cerrado'])
                    <div class="entre"><span>Se contó</span><span>{{ $dinero((string) $arqueo['contado']) }}</span></div>
                    <div class="entre cierra {{ $tono($arqueo['resultado']) }}">
                        <span>Gaveta</span>
                        <span>
                            @if ($arqueo['cuadra'])
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 8.5 6.3 12.3 13.5 4"/></svg>
                            @endif
                            {{ $arqueo['resultado'] }}
                        </span>
                    </div>
                @endif
            </div>

            <div class="cuenta">
                <h2>Tarjeta en el POS</h2>
                <div class="entre"><span>En el sistema, {{ $cuantas($arqueo['cobrosConTarjeta'], 'cobro', 'cobros') }}</span><span>{{ $dinero($arqueo['tarjeta']) }}</span></div>
                @if ($arqueo['pos'] !== null)
                    <div class="entre"><span>Papel del POS</span><span>{{ $dinero((string) $arqueo['pos']) }}</span></div>
                    <div class="entre cierra {{ $tono($arqueo['posResultado']) }}">
                        <span>POS</span>
                        <span>
                            @if ($arqueo['posCuadra'])
                                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 8.5 6.3 12.3 13.5 4"/></svg>
                            @endif
                            {{ $arqueo['posResultado'] }}
                        </span>
                    </div>
                @endif
            </div>
        </section>

        @if ($arqueo['turno']->corregido_en !== null)
            <p class="notas"><b>Cierre corregido</b> por {{ mb_strtoupper($arqueo['turno']->corregidoPor->name ?? '—') }} el {{ $arqueo['turno']->corregido_en->format('d/m/Y H:i') }}. Reemplaza la copia anterior.</p>
        @endif

        @if (filled($arqueo['notas']))
            <p class="notas"><b>{{ $arqueo['pos'] !== null ? 'Qué pasó con el efectivo o el POS:' : 'Qué pasó con el efectivo:' }}</b> {{ $arqueo['notas'] }}</p>
        @endif

        @if ($arqueo['transferencias'] !== [])
            <section class="lista">
                <div class="entre">
                    <h2>Transferencias y depósitos</h2>
                    <span>Marcá cada una al verla en el estado de cuenta</span>
                </div>
                <table>
                    <colgroup><col style="width: 6%"><col style="width: 17%"><col style="width: 16%"><col style="width: {{ $pasoDeUnDia ? 11 : 7 }}%"><col><col style="width: 18%"><col style="width: 11%"></colgroup>
                    <thead>
                        <tr><th>Visto</th><th>Banco</th><th>N.º de referencia</th><th>Hora</th><th>Paciente</th><th>Recibo</th><th>Monto</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($arqueo['transferencias'] as $pago)
                            <tr>
                                <td><i class="casilla"></i></td>
                                <td>{{ $pago['banco'] }}</td>
                                <td class="{{ $pago['referencia'] === null ? 'sin-referencia' : 'referencia' }}">{{ $pago['referencia'] ?? 'Sin referencia' }}</td>
                                <td class="hora">{{ $pago['hora'] }}</td>
                                <td>{{ $pago['paciente'] }}</td>
                                <td class="recibo">{{ $pago['recibo'] }}</td>
                                <td>{{ number_format((float) $pago['monto'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td></td>
                            <td colspan="5">{{ $cuantas(count($arqueo['transferencias']), 'transferencia', 'transferencias') }}</td>
                            <td>{{ $dinero($arqueo['transferido']) }}</td>
                        </tr>
                    </tfoot>
                </table>
                @if (count($arqueo['porBanco']) > 1)
                    <p class="al-pie">Por banco: @foreach ($arqueo['porBanco'] as $banco => $suma){{ $loop->first ? '' : ' · ' }}{{ $banco }} <b>{{ $dinero($suma) }}</b>@endforeach</p>
                @endif
            </section>
        @endif

        @if ($arqueo['mostrador'] !== [])
            <section class="lista">
                <h2>Efectivo y tarjeta</h2>
                <table>
                    <colgroup><col style="width: 14%"><col style="width: {{ $pasoDeUnDia ? 12 : 9 }}%"><col><col style="width: 18%"><col style="width: 14%"></colgroup>
                    <thead>
                        <tr><th>Forma</th><th>Hora</th><th>Paciente</th><th>Recibo</th><th>Monto</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($arqueo['mostrador'] as $pago)
                            <tr>
                                <td>{{ $pago['forma'] }}</td>
                                <td class="hora">{{ $pago['hora'] }}</td>
                                <td>{{ $pago['paciente'] }}</td>
                                <td class="recibo">{{ $pago['recibo'] }}</td>
                                <td>{{ number_format((float) $pago['monto'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="4">{{ $cuantas(count($arqueo['mostrador']), 'cobro', 'cobros') }}</td>
                            <td>{{ $dinero($arqueo['enMostrador']) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </section>
        @endif

        @if ($arqueo['transferencias'] === [] && $arqueo['mostrador'] === [])
            <p class="lista">No se cobró nada en este turno.</p>
        @endif

        @foreach ($arqueo['anulados'] as $recibo)
            <p class="al-pie"><strong>ANULADO, NO SUMA:</strong> {{ $recibo['recibo'] }}, {{ $recibo['paciente'] }}, {{ $dinero($recibo['monto']) }}{{ filled($recibo['motivo']) ? '. '.$recibo['motivo'] : '' }}</p>
        @endforeach

        @if ($arqueo['recortado'])
            <p class="al-pie">Se muestran los primeros recibos del turno; los totales son de todos.</p>
        @endif

        <div class="final">
            <div class="facturado entre">
                <span>Facturado en el turno: <b>{{ $cuantas($arqueo['facturas'], 'factura', 'facturas') }} por {{ $dinero($arqueo['facturado']) }}</b></span>
                <span>A crédito de seguros, no entra a caja: <b>{{ $dinero($arqueo['seguros']) }}</b></span>
            </div>

            <div class="firmas">
                <div>Entrega{{ $arqueo['cerro'] !== null ? ': '.mb_strtoupper($arqueo['cerro']) : '' }}</div>
                <div>Recibe</div>
            </div>

            <footer class="pie entre">
                <span>Impreso el {{ now()->format('d/m/Y H:i') }}{{ auth()->user()?->name !== null ? ' por '.auth()->user()?->name : '' }}</span>
                <strong>ESTE DOCUMENTO NO ES UNA FACTURA</strong>
            </footer>
        </div>
    </div>
</body>
</html>
