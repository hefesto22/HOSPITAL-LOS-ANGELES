{{--
    El cierre de caja impreso (Mauricio, 3-dic-2026).

    «Al darle contar y cerrar, que se abra un modal para imprimir el
    reporte: así lo manejan bien por turno y tienen su copia física.»
    Mismo membrete y misma letra que la factura y la cotización. De arriba
    abajo: quién abrió y quién cerró, lo recibido por forma de pago, el
    arqueo de la gaveta con su resultado, lo facturado y lo que quedó a
    cargo de los seguros, los recibos uno por uno, y las firmas de quien
    entrega y quien recibe.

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
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $turno->numero }}</title>
    <style>
        @page {
            size: letter;
            margin: 11mm 12mm 13mm;

            @bottom-left {
                content: "{!! $alPie !!}";
                font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 7px; color: #64748b;
            }

            @bottom-right {
                content: "Página " counter(page) " de " counter(pages);
                font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 7px; color: #64748b;
            }
        }
        * { box-sizing: border-box; }
        html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }

        :root {
            --tinta: #0f172a;
            --texto: #1e293b;
            --suave: #64748b;
            --raya: #cbd5e1;
            --raya-fina: #e2e8f0;
            --fondo: #f1f5f9;
            --marca: #0c4a6e;
            --marca-viva: #0ea5e9;
            --bien: #15803d;
            --mal: #b91c1c;
            --ojo: #a16207;
        }

        body {
            margin: 0; background: #e5e7eb; color: var(--texto);
            font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 9.5px; line-height: 1.35;
        }
        body.incrustada { background: #fff; }
        body.incrustada .hoja { margin: 0 auto; }

        .hoja { position: relative; width: 216mm; min-height: 279mm; margin: 0 auto; padding: 11mm 12mm; background: #fff; }

        .barra { max-width: 216mm; margin: 8px auto; display: flex; gap: 8px; justify-content: flex-end; }
        .barra button, .barra a {
            padding: 6px 14px; font-size: 12px; border-radius: 6px; cursor: pointer;
            border: 1px solid #d4d4d8; background: #fff; color: #111; text-decoration: none;
        }

        @media print {
            body { background: #fff; }
            .hoja { width: auto; min-height: 0; margin: 0; padding: 0; }
            .no-imprime { display: none !important; }
            .recibos thead { display: table-header-group; }
            .recibos tr { break-inside: avoid; }
            .final { break-inside: avoid; }
        }

        table { border-collapse: collapse; width: 100%; }
        td, th { vertical-align: top; }

        .encabezado { display: flex; justify-content: space-between; align-items: flex-start; gap: 10mm; }
        .membrete { min-width: 0; }
        .logo { display: block; max-height: 17mm; max-width: 78mm; margin-bottom: 2.5mm; }
        .membrete p { margin: 1px 0 0; color: var(--suave); font-size: 8.8px; }
        .membrete .razon { margin: 0; font-size: 11.5px; font-weight: 700; color: var(--tinta); letter-spacing: .02em; }
        .membrete.sin-logo .razon { font-size: 17px; }
        .membrete .rtn { color: var(--texto); font-weight: 600; }

        .documento { flex: none; min-width: 64mm; text-align: right; }
        .documento .tipo { font-size: 19px; font-weight: 300; letter-spacing: .22em; margin-right: -.22em; color: var(--marca); line-height: 1; }
        .documento .numero { margin-top: 3mm; font-size: 8px; letter-spacing: .14em; text-transform: uppercase; color: var(--suave); }
        .documento .numero strong {
            display: block; margin-top: 1px; font-size: 13px; letter-spacing: .03em; color: var(--tinta);
            font-variant-numeric: tabular-nums;
        }
        .fechas { width: auto; margin: 3mm 0 0 auto; }
        .fechas td { padding: 1px 0 1px 6mm; text-align: right; font-size: 9px; }
        .fechas td:first-child { padding-top: 2px; font-size: 7.5px; letter-spacing: .08em; text-transform: uppercase; color: var(--suave); }
        .fechas td:last-child { font-weight: 600; color: var(--tinta); font-variant-numeric: tabular-nums; }

        .franja {
            height: 3px; margin: 4mm 0 3.5mm; border-radius: 2px;
            background: linear-gradient(90deg, var(--marca) 0 70%, var(--marca-viva) 70% 100%);
        }

        .parcial {
            margin: 0 0 4mm; padding: 2.2mm 3.5mm; border: 1.5px solid var(--ojo); border-radius: 6px;
            color: var(--ojo); font-weight: 700; letter-spacing: .08em; text-align: center;
        }

        .rotulo {
            display: block; margin-bottom: 1.5mm; font-size: 7px; font-weight: 700; letter-spacing: .16em;
            text-transform: uppercase; color: var(--marca);
        }

        .partes { display: grid; grid-template-columns: 1fr 1fr; gap: 4mm; }
        .parte { padding: 3mm 3.5mm; border: 1px solid var(--raya); border-radius: 6px; }
        .parte .titulo {
            margin-bottom: 1.5mm; padding-bottom: 1.2mm; border-bottom: 1px solid var(--raya-fina);
            font-size: 7px; font-weight: 700; letter-spacing: .16em; text-transform: uppercase; color: var(--marca);
        }
        .parte .nombre { font-size: 11px; font-weight: 700; color: var(--tinta); }
        .parte .linea { display: flex; flex-wrap: wrap; gap: .5mm 5mm; margin-top: 1.2mm; font-size: 9px; color: var(--suave); }
        .parte .linea b { font-weight: 600; color: var(--texto); font-variant-numeric: tabular-nums; }

        .cuadros { display: grid; grid-template-columns: 1fr 1fr; gap: 4mm; margin-top: 4mm; }
        .cuadro { padding: 3mm 3.5mm; border: 1px solid var(--raya); border-radius: 6px; }
        .fila {
            display: flex; justify-content: space-between; gap: 3mm; padding: 1.15mm 0;
            border-bottom: 1px solid var(--raya-fina); font-size: 9px;
        }
        .fila:last-child { border-bottom: 0; }
        .fila span small { display: block; font-size: 7.5px; color: var(--suave); }
        .fila b { font-weight: 600; color: var(--tinta); white-space: nowrap; font-variant-numeric: tabular-nums; }
        .fila.gaveta span { font-weight: 600; color: var(--tinta); }
        .fila.total { margin-top: 1mm; padding-top: 1.6mm; border-top: 1.5px solid var(--marca); border-bottom: 0; }
        .fila.total span, .fila.total b { font-weight: 700; color: var(--marca); }

        .veredicto {
            display: flex; justify-content: space-between; align-items: center; margin-top: 2mm; padding: 2.4mm 3.5mm;
            border-radius: 6px; color: #fff; background: var(--marca);
        }
        .veredicto span { font-size: 8px; font-weight: 700; letter-spacing: .16em; text-transform: uppercase; }
        .veredicto strong { font-size: 12px; letter-spacing: .02em; font-variant-numeric: tabular-nums; }
        .veredicto.bien { background: var(--bien); }
        .veredicto.mal { background: var(--mal); }
        .veredicto.ojo { background: var(--ojo); }
        .rotulo.pos { margin-top: 3mm; }
        .notas { margin-top: 2mm; font-size: 8.8px; color: var(--texto); white-space: pre-line; }
        .notas b { display: block; font-size: 7px; letter-spacing: .14em; text-transform: uppercase; color: var(--suave); }

        .facturacion {
            display: flex; flex-wrap: wrap; justify-content: space-between; gap: 2mm 6mm; margin-top: 4mm;
            padding: 2.4mm 3.5mm; border-left: 3px solid var(--marca-viva); border-radius: 0 6px 6px 0; background: var(--fondo);
            font-size: 9px;
        }
        .facturacion b { color: var(--tinta); font-variant-numeric: tabular-nums; }
        .facturacion small { color: var(--suave); }

        .recibos { margin-top: 4mm; table-layout: fixed; }
        .recibos thead th {
            padding: 2mm; text-align: left; font-size: 7.2px; font-weight: 700; letter-spacing: .12em;
            text-transform: uppercase; color: var(--marca); background: var(--fondo);
            border-top: 1.5px solid var(--marca); border-bottom: 1px solid var(--raya);
        }
        .recibos tbody td { padding: 1.2mm 2mm; border-bottom: 1px solid var(--raya-fina); font-size: 8.6px; }
        .recibos tbody tr.par td { background: #f8fafc; }
        .recibos .apagado td { color: var(--suave); }
        .recibos .apagado .monto { text-decoration: line-through; }
        .recibos .motivo { display: block; font-size: 7.5px; color: var(--mal); }
        .recibos .vacio td { padding: 4mm 2mm; text-align: center; color: var(--suave); }
        .recibos tfoot td { padding: 1.6mm 2mm; font-size: 9px; font-weight: 700; color: var(--marca); border-top: 1.5px solid var(--marca); }
        .num { text-align: right !important; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .recortado { margin-top: 1.5mm; font-size: 8px; color: var(--suave); }

        .firmas { display: grid; grid-template-columns: 1fr 1fr; gap: 10mm; margin-top: 12mm; }
        .firma { padding-top: 10mm; border-bottom: 1px solid var(--texto); }
        .firma-rotulo { margin-top: 1.2mm; text-align: center; font-size: 8px; color: var(--suave); }

        .pie { margin-top: 5mm; padding-top: 2.5mm; border-top: 1px solid var(--raya); text-align: center; }
        .pie p { margin: 1mm 0 0; font-size: 8.4px; color: var(--suave); }
        .pie .no-es-factura { margin-top: 1.8mm; font-size: 9px; font-weight: 700; letter-spacing: .12em; color: var(--marca); }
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
            <div @class(['membrete', 'sin-logo' => ! $logo])>
                @if ($logo)
                    <img src="{{ $logo }}" alt="{{ $sede->nombre }}" class="logo">
                @endif

                <p class="razon">{{ mb_strtoupper($sede->razon_social) }}</p>
                @if ($sede->direccion)
                    <p>{{ $sede->direccion }}</p>
                @endif
                @if ($telefono || $sede->email)
                    <p>
                        @if ($telefono)
                            Tel. {{ $telefono }}
                        @endif
                        @if ($telefono && $sede->email)
                            &nbsp;·&nbsp;
                        @endif
                        @if ($sede->email)
                            {{ $sede->email }}
                        @endif
                    </p>
                @endif
                <p class="rtn">R.T.N. {{ $sede->rtn ?? '—' }}</p>
            </div>

            <div class="documento">
                <div class="tipo">CIERRE DE CAJA</div>
                <div class="numero">{{ $turno->etiquetaCorta() }}<strong>{{ $turno->numero }}</strong></div>
                <table class="fechas">
                    <tr>
                        <td>Abierto</td>
                        <td>{{ $arqueo['abiertoEn'] }}</td>
                    </tr>
                    <tr>
                        <td>Cerrado</td>
                        <td>{{ $arqueo['cerradoEn'] ?? 'Sigue abierto' }}</td>
                    </tr>
                </table>
            </div>
        </header>

        <div class="franja"></div>

        @unless ($arqueo['cerrado'])
            <p class="parcial">TURNO ABIERTO · CORTE PARCIAL: TODAVÍA NO SE CONTÓ LA GAVETA</p>
        @endunless

        <section class="partes">
            <div class="parte">
                <div class="titulo">Abrió</div>
                <div class="nombre">{{ mb_strtoupper($arqueo['abrio']) }}</div>
                <div class="linea">
                    <span>El <b>{{ $arqueo['abiertoEn'] }}</b></span>
                    <span>Con <b>{{ $dinero($arqueo['fondo']) }}</b></span>
                </div>
            </div>

            <div class="parte">
                <div class="titulo">Cerró</div>
                @if ($arqueo['cerrado'])
                    <div class="nombre">{{ mb_strtoupper((string) $arqueo['cerro']) }}</div>
                    <div class="linea">
                        <span>El <b>{{ $arqueo['cerradoEn'] }}</b></span>
                        <span>Contó <b>{{ $dinero((string) $arqueo['contado']) }}</b></span>
                    </div>
                @else
                    <div class="nombre">—</div>
                    <div class="linea"><span>Sigue abierto</span></div>
                @endif
            </div>
        </section>

        <section class="cuadros">
            <div class="cuadro">
                <span class="rotulo">Lo recibido en el turno</span>
                @foreach ($arqueo['formas'] as $forma)
                    <div @class(['fila', 'gaveta' => $forma['gaveta']])>
                        <span>{{ $forma['etiqueta'] }}<small>{{ $forma['nota'] }}</small></span>
                        <b>{{ $dinero($forma['monto']) }}</b>
                    </div>
                @endforeach
                <div class="fila total">
                    <span>Total cobrado</span>
                    <b>{{ $dinero($arqueo['cobrado']) }}</b>
                </div>

                @if ($arqueo['pos'] !== null)
                    <span class="rotulo pos">Cierre del POS</span>
                    <div class="fila">
                        <span>Tarjeta en el sistema<small>{{ $arqueo['cobrosConTarjeta'] }} {{ $arqueo['cobrosConTarjeta'] === 1 ? 'cobro' : 'cobros' }} con tarjeta</small></span>
                        <b>{{ $dinero($arqueo['tarjeta']) }}</b>
                    </div>
                    <div class="fila">
                        <span>Total del papel del POS</span>
                        <b>{{ $dinero((string) $arqueo['pos']) }}</b>
                    </div>
                    <div @class([
                        'veredicto',
                        'bien' => $arqueo['posCuadra'] === true,
                        'mal' => $arqueo['posCuadra'] === false && str_starts_with((string) $arqueo['posResultado'], 'FALTAN'),
                        'ojo' => $arqueo['posCuadra'] === false && str_starts_with((string) $arqueo['posResultado'], 'SOBRAN'),
                    ])>
                        <span>POS</span>
                        <strong>{{ $arqueo['posResultado'] }}</strong>
                    </div>
                @endif
            </div>

            <div class="cuadro">
                <span class="rotulo">Arqueo de la gaveta</span>
                @foreach ($arqueo['formas'] as $forma)
                    @if ($forma['gaveta'])
                        <div class="fila">
                            <span>Abrió con</span>
                            <b>{{ $dinero($arqueo['fondo']) }}</b>
                        </div>
                        <div class="fila">
                            <span>+ {{ $forma['etiqueta'] }}</span>
                            <b>{{ $dinero($forma['monto']) }}</b>
                        </div>
                    @endif
                @endforeach
                <div class="fila total">
                    <span>Tenía que haber</span>
                    <b>{{ $dinero($arqueo['esperado']) }}</b>
                </div>

                @if ($arqueo['cerrado'])
                    <div class="fila">
                        <span>Contado</span>
                        <b>{{ $dinero((string) $arqueo['contado']) }}</b>
                    </div>
                    <div @class([
                        'veredicto',
                        'bien' => $arqueo['cuadra'] === true,
                        'mal' => $arqueo['cuadra'] === false && str_starts_with((string) $arqueo['resultado'], 'FALTAN'),
                        'ojo' => $arqueo['cuadra'] === false && str_starts_with((string) $arqueo['resultado'], 'SOBRAN'),
                    ])>
                        <span>Resultado</span>
                        <strong>{{ $arqueo['resultado'] }}</strong>
                    </div>
                    @if (filled($arqueo['notas']))
                        <div class="notas"><b>{{ $arqueo['pos'] !== null ? 'Qué pasó con el efectivo o el POS' : 'Qué pasó con el efectivo' }}</b>{{ $arqueo['notas'] }}</div>
                    @endif
                @endif
            </div>
        </section>

        <div class="facturacion">
            <span>Facturado en el turno: <b>{{ $arqueo['facturas'] }} {{ $arqueo['facturas'] === 1 ? 'factura' : 'facturas' }}</b> por <b>{{ $dinero($arqueo['facturado']) }}</b></span>
            <span>A cargo de seguros: <b>{{ $dinero($arqueo['seguros']) }}</b> <small>(a crédito, no entra a caja)</small></span>
        </div>

        <table class="recibos">
            <colgroup>
                <col style="width: 7mm"><col style="width: 20mm"><col style="width: 30mm"><col><col style="width: 30mm"><col style="width: 30mm"><col style="width: 24mm">
            </colgroup>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Hora</th>
                    <th>Recibo</th>
                    <th>Paciente</th>
                    <th>Cuenta</th>
                    <th>Forma</th>
                    <th class="num">Monto</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($arqueo['recibos'] as $recibo)
                    <tr @class(['par' => $loop->iteration % 2 === 0, 'apagado' => $recibo['anulado']])>
                        <td>{{ $loop->iteration }}</td>
                        <td>{{ $recibo['hora'] }}</td>
                        <td>{{ $recibo['numero'] }}</td>
                        <td>
                            {{ $recibo['paciente'] }}
                            @if ($recibo['anulado'])
                                <span class="motivo">ANULADO{{ filled($recibo['motivo']) ? ' — '.$recibo['motivo'] : '' }}</span>
                            @endif
                        </td>
                        <td>{{ $recibo['cuenta'] }}</td>
                        <td>{{ $recibo['formas'] }}</td>
                        <td class="num monto">{{ number_format((float) $recibo['total'], 2) }}</td>
                    </tr>
                @empty
                    <tr class="vacio"><td colspan="7">No se hizo ningún recibo en este turno</td></tr>
                @endforelse
            </tbody>
            @if ($arqueo['recibos'] !== [])
                <tfoot>
                    <tr>
                        <td colspan="6">
                            {{ $arqueo['vigentes'] }} {{ $arqueo['vigentes'] === 1 ? 'recibo' : 'recibos' }}
                            @if ($arqueo['anulados'] > 0)
                                · {{ $arqueo['anulados'] }} {{ $arqueo['anulados'] === 1 ? 'anulado' : 'anulados' }}, no suman
                            @endif
                        </td>
                        <td class="num">{{ $dinero($arqueo['cobrado']) }}</td>
                    </tr>
                </tfoot>
            @endif
        </table>

        @if ($arqueo['recortado'])
            <p class="recortado">Se muestran los primeros recibos del turno; los totales de arriba son de todos.</p>
        @endif

        <div class="final">
            <section class="firmas">
                <div>
                    <div class="firma"></div>
                    <div class="firma-rotulo">Entrega{{ $arqueo['cerro'] !== null ? ' '.mb_strtoupper($arqueo['cerro']) : '' }}</div>
                </div>
                <div>
                    <div class="firma"></div>
                    <div class="firma-rotulo">Recibe</div>
                </div>
            </section>

            <footer class="pie">
                <p>Impreso el {{ now()->format('d/m/Y H:i') }}{{ auth()->user()?->name !== null ? ' por '.auth()->user()?->name : '' }}.</p>
                <div class="no-es-factura">ESTE DOCUMENTO NO ES UNA FACTURA</div>
            </footer>
        </div>
    </div>
</body>
</html>
