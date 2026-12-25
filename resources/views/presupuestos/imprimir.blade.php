{{--
    La cotización impresa (Mauricio, 3-dic-2026).

    «Que se pueda imprimir la cotización»: el papel que se le entrega a
    quien preguntó cuánto le salen los exámenes, o a la familia antes de
    la cirugía. Mismo membrete y misma letra que la factura, para que se
    reconozca como un papel del hospital, pero sin nada fiscal: una
    cotización no lleva C.A.I. ni casillas del SAR, y el pie lo dice.

    Todo sale de la fila del presupuesto y de sus renglones, con el precio
    con que se cotizó cada uno. Lo único que se lee del sistema son los
    datos del hospital, igual que en la factura.

    Con la tercera o cuarta edad (21-dic-2026) cada renglón lleva su
    descuento de ley con el porcentaje que le da el Art. 30, y con seguro
    se dice cuánto pone él y cuánto el paciente. Lo calcula
    `ProyectorDeLaCotizacion`, la misma cuenta que después hace la cuenta.

    ⚠️ Estilos propios y nada de Tailwind: se abre en una pestaña o en un
    iframe, fuera del CSS del panel.
--}}
@php($lineas = $presupuesto->detalle)
@php($logo = $sede->logoIncrustado())
@php($telefono = $sede->telefonoImpreso())
@php($anulado = $presupuesto->estado === \App\Domain\Enums\EstadoPresupuesto::Anulado)
@php($descuento = (float) $presupuesto->total_descuento)
@php($isv = (float) $presupuesto->total_isv)
@php($conLey = $proyeccion->llevaDescuentoDeLey())
@php($columnas = $conLey ? 6 : 5)
@php($porPorcentaje = $proyeccion->seguro === \App\Domain\ValueObjects\ProyeccionDeLaCotizacion::SEGURO_POR_PORCENTAJE)
@php($creador = $presupuesto->created_by === null ? null : $presupuesto->createdBy)
@php($alPie = str_replace(['"', '\\', '<', '>', "\n", "\r"], '', 'Cotización '.$presupuesto->numero.' · '.$presupuesto->nombreDelCliente()))
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $presupuesto->numero }}</title>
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
            .detalle thead { display: table-row-group; }
            .detalle tr { break-inside: avoid; }
            .final { break-inside: avoid; }
            .anulada-marca { position: fixed; }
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
        .documento .tipo { font-size: 22px; font-weight: 300; letter-spacing: .26em; margin-right: -.26em; color: var(--marca); line-height: 1; }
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

        .anulada {
            margin: 0 0 4mm; padding: 2.2mm 3.5mm; border: 1.5px solid #b91c1c; border-radius: 6px;
            color: #b91c1c; font-weight: 700; letter-spacing: .08em; text-align: center;
        }
        .anulada-marca { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; }
        .anulada-marca span { transform: rotate(-28deg); font-size: 120px; font-weight: 800; letter-spacing: .1em; color: rgba(185, 28, 28, .1); }

        .rotulo {
            display: block; margin-bottom: 1px; font-size: 7px; font-weight: 700; letter-spacing: .14em;
            text-transform: uppercase; color: var(--suave);
        }
        .valor { font-size: 9.5px; font-weight: 600; color: var(--tinta); font-variant-numeric: tabular-nums; }

        .partes { display: grid; grid-template-columns: 1fr 1fr; gap: 4mm; }
        .parte { padding: 3mm 3.5mm; border: 1px solid var(--raya); border-radius: 6px; }
        .parte .titulo {
            margin-bottom: 1.5mm; padding-bottom: 1.2mm; border-bottom: 1px solid var(--raya-fina);
            font-size: 7px; font-weight: 700; letter-spacing: .16em; text-transform: uppercase; color: var(--marca);
        }
        .parte .nombre { font-size: 11px; font-weight: 700; color: var(--tinta); }
        .parte .linea { display: flex; flex-wrap: wrap; gap: .5mm 5mm; margin-top: 1.2mm; font-size: 9px; color: var(--suave); }
        .parte .linea b { font-weight: 600; color: var(--texto); }

        .detalle { margin-top: 4mm; table-layout: fixed; }
        .detalle.continua { margin-top: 0; }
        .detalle thead th {
            padding: 2.2mm 2mm; text-align: left; font-size: 7.2px; font-weight: 700; letter-spacing: .12em;
            text-transform: uppercase; color: var(--marca); background: var(--fondo);
            border-top: 1.5px solid var(--marca); border-bottom: 1px solid var(--raya);
        }
        .detalle tbody td { padding: 1.3mm 2mm; border-bottom: 1px solid var(--raya-fina); font-size: 9px; }
        .detalle tbody tr.par td { background: #f8fafc; }
        .detalle.continua tbody tr:last-child td { border-bottom: 1px solid var(--raya); }
        .detalle .codigo { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 8.5px; color: var(--suave); }
        .detalle td.total { font-weight: 600; color: var(--tinta); }
        .detalle .opcional {
            margin-left: 1.5mm; padding: 0 1.2mm; border: 1px solid var(--raya); border-radius: 3px;
            font-size: 7px; letter-spacing: .06em; text-transform: uppercase; color: var(--suave);
        }
        .detalle .vacio td { padding: 4mm 2mm; text-align: center; color: var(--suave); }
        .num { text-align: right !important; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .detalle td.ley { color: #6d28d9; }
        .detalle td.ley .pct { display: block; font-size: 7.4px; color: var(--suave); }
        .cuentas .fila.ley { color: #6d28d9; }
        .cuentas .fila.ley b { color: #6d28d9; }
        .reparto { margin-top: 1.6mm; }
        .reparto .fila { font-size: 8.8px; }
        .reparto .fila.paciente { color: var(--tinta); font-weight: 600; }
        .reparto .fila.paciente b { font-weight: 700; }
        .reparto p { margin: 1.4mm 0 0; font-size: 8px; color: var(--suave); }

        .cierre { display: grid; grid-template-columns: 1fr 78mm; gap: 6mm; margin-top: 4mm; }
        .cierre-izquierda { display: flex; flex-direction: column; }
        .letras { padding: 2.2mm 3.5mm; border-left: 3px solid var(--marca-viva); border-radius: 0 6px 6px 0; background: var(--fondo); }
        .notas { min-height: 11mm; margin-top: 2.5mm; padding: 2.2mm 3.5mm; border: 1px solid var(--raya); border-radius: 6px; }
        .notas p { margin: 0; white-space: pre-line; }

        .cuentas .fila {
            display: flex; justify-content: space-between; gap: 2mm; padding: 1.15mm 0;
            border-bottom: 1px solid var(--raya-fina); font-size: 8.6px; color: var(--suave);
        }
        .cuentas b { font-weight: 500; color: var(--tinta); white-space: nowrap; font-variant-numeric: tabular-nums; }
        .pagar {
            display: flex; justify-content: space-between; align-items: center; margin-top: 2mm; padding: 2.6mm 3.5mm;
            border-radius: 6px; background: var(--marca); color: #fff;
        }
        .pagar span { font-size: 8px; font-weight: 700; letter-spacing: .16em; text-transform: uppercase; }
        .pagar strong { font-size: 14px; letter-spacing: .02em; font-variant-numeric: tabular-nums; }

        .firmas { display: grid; grid-template-columns: 1fr 1fr; gap: 7mm; margin-top: auto; padding-top: 6mm; }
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
        @if ($anulado)
            <div class="anulada-marca" aria-hidden="true"><span>ANULADA</span></div>
        @endif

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
                <div class="tipo">COTIZACIÓN</div>
                <div class="numero">Número<strong>{{ $presupuesto->numero }}</strong></div>
                <table class="fechas">
                    <tr>
                        <td>Fecha</td>
                        <td>{{ $presupuesto->created_at?->format('d/m/Y') }}</td>
                    </tr>
                    @if ($presupuesto->vence_el !== null)
                        <tr>
                            <td>Válida hasta</td>
                            <td>{{ $presupuesto->vence_el->format('d/m/Y') }}</td>
                        </tr>
                    @endif
                </table>
            </div>
        </header>

        <div class="franja"></div>

        @if ($anulado)
            <p class="anulada">ANULADA{{ filled($presupuesto->motivo_anulacion) ? ' — '.$presupuesto->motivo_anulacion : '' }}</p>
        @endif

        <section class="partes">
            <div class="parte">
                <div class="titulo">A nombre de</div>
                <div class="nombre">{{ $presupuesto->nombreDelCliente() }}</div>
                <div class="linea">
                    @if ($presupuesto->esDeUnPaciente() && $presupuesto->expediente !== null)
                        <span>Expediente <b>{{ $presupuesto->expediente->numero }}</b></span>
                    @endif
                    @if (filled($presupuesto->telefono))
                        <span>Tel. <b>{{ $presupuesto->telefono }}</b></span>
                    @endif
                    @if ($proyeccion->rango->tieneDescuentoLegal())
                        <span>Edad <b>{{ $proyeccion->etiquetaDeLaEdad() }}</b></span>
                    @endif
                </div>
            </div>

            <div class="parte">
                <div class="titulo">Concepto</div>
                <div class="nombre">{{ $presupuesto->titulo }}</div>
                <div class="linea">
                    <span>Precios de <b>{{ $presupuesto->convenio->nombre }}</b></span>
                </div>
            </div>
        </section>

        {{--
            Igual que en la factura: los dos últimos renglones viajan con
            el total y las firmas, para que la segunda hoja nunca sea el
            total solo.
        --}}
        @php($corte = max(0, $lineas->count() - 2))
        <table class="detalle">
            <colgroup>
                <col style="width: 20mm"><col><col style="width: 16mm"><col style="width: 24mm">@if ($conLey)<col style="width: 22mm">@endif<col style="width: 24mm">
            </colgroup>
            <thead>
                <tr>
                    <th>Código</th>
                    <th>Descripción</th>
                    <th class="num">Cant.</th>
                    <th class="num">Precio unit.</th>
                    @if ($conLey)
                        <th class="num">Desc. ley</th>
                    @endif
                    <th class="num">Importe</th>
                </tr>
            </thead>
            <tbody>
                @if ($lineas->isEmpty())
                    <tr class="vacio"><td colspan="{{ $columnas }}">Sin renglones</td></tr>
            </tbody>
        </table>

        <div class="final">
        <table class="detalle continua">
            <tbody>
                @endif
                @foreach ($lineas as $linea)
                    @if ($loop->index === $corte)
            </tbody>
        </table>

        <div class="final">
        <table class="detalle continua">
            <colgroup>
                <col style="width: 20mm"><col><col style="width: 16mm"><col style="width: 24mm">@if ($conLey)<col style="width: 22mm">@endif<col style="width: 24mm">
            </colgroup>
            <tbody>
                    @endif
                    <tr @class(['par' => $loop->iteration % 2 === 0])>
                        <td class="codigo">{{ $linea->item?->codigo ?? '—' }}</td>
                        <td>
                            {{ $linea->texto }}
                            @if ($linea->opcional)
                                <span class="opcional">Opcional</span>
                            @endif
                            @if ($proyeccion->noLoCubreElSeguro($linea->id))
                                <span class="opcional">No lo cubre el seguro</span>
                            @endif
                        </td>
                        <td class="num">{{ number_format((float) $linea->cantidad, 2) }}</td>
                        <td class="num">{{ number_format((float) $linea->precio_unitario, 2) }}</td>
                        @php($ley = $proyeccion->delRenglon($linea->id))
                        @if ($conLey)
                            <td class="num ley">
                                @if ($ley)
                                    − {{ number_format((float) $ley['monto']->redondeado(2), 2) }}
                                    <span class="pct">{{ $ley['fraccion']->comoPorcentaje() }}</span>
                                @else
                                    —
                                @endif
                            </td>
                        @endif
                        <td class="num total">{{ number_format((float) ($ley ? \App\Domain\ValueObjects\Decimal::de($linea->total)->restar($ley['monto'])->redondeado(2) : $linea->total), 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <section class="cierre">
            <div class="cierre-izquierda">
                <div class="letras">
                    <span class="rotulo">Son</span>
                    <span class="valor">{{ $enLetras }}</span>
                </div>

                @if (filled($presupuesto->notas))
                    <div class="notas">
                        <span class="rotulo">Notas</span>
                        <p>{{ $presupuesto->notas }}</p>
                    </div>
                @endif

                <div class="firmas">
                    <div>
                        <div class="firma"></div>
                        <div class="firma-rotulo">Elaborado por{{ $creador !== null ? ' '.mb_strtoupper($creador->name) : '' }}</div>
                    </div>
                    <div>
                        <div class="firma"></div>
                        <div class="firma-rotulo">Recibido</div>
                    </div>
                </div>
            </div>

            <div class="cierre-derecha">
                <div class="cuentas">
                    <div class="fila">
                        <span>Subtotal</span>
                        <b>{{ number_format((float) $presupuesto->total_bruto, 2) }}</b>
                    </div>
                    @if ($descuento > 0)
                        <div class="fila">
                            <span>Descuentos</span>
                            <b>− {{ number_format($descuento, 2) }}</b>
                        </div>
                    @endif
                    @if ($isv > 0)
                        <div class="fila">
                            <span>ISV</span>
                            <b>{{ number_format($isv, 2) }}</b>
                        </div>
                    @endif
                    @if ($conLey)
                        <div class="fila ley">
                            <span>Descuento de ley · {{ mb_strtolower($proyeccion->etiquetaDeLaEdad()) }}</span>
                            <b>− {{ number_format((float) $proyeccion->descuentoDeLey->redondeado(2), 2) }}</b>
                        </div>
                    @endif
                </div>

                <div class="pagar">
                    <span>{{ $conLey || $proyeccion->seguro !== null ? 'Total a pagar' : 'Total' }}</span>
                    <strong>L {{ number_format((float) $proyeccion->aPagar->redondeado(2), 2) }}</strong>
                </div>

                @if ($proyeccion->seguro !== null)
                    <div class="cuentas reparto">
                        @if ($porPorcentaje)
                            <div class="fila">
                                <span>Cubre {{ $proyeccion->pagador }} ({{ $proyeccion->fraccionDelSeguro->comoPorcentaje() }})</span>
                                <b>{{ number_format((float) $proyeccion->cubreElSeguro->redondeado(2), 2) }}</b>
                            </div>
                            <div class="fila paciente">
                                <span>Paga el paciente</span>
                                <b>L {{ number_format((float) $proyeccion->pagaElPaciente->redondeado(2), 2) }}</b>
                            </div>
                            <p>{{ $proyeccion->notaDelSeguro() }}</p>
                        @else
                            <p>{{ $proyeccion->notaDelSeguro() }}</p>
                        @endif
                    </div>
                @endif
            </div>
        </section>

        <footer class="pie">
            @if ($presupuesto->vence_el !== null)
                <p>Precios válidos hasta el {{ $presupuesto->vence_el->format('d/m/Y') }}. Después de esa fecha se vuelve a cotizar.</p>
            @endif
            @if ($conLey)
                <p>Incluye el descuento de la {{ mb_strtolower($proyeccion->etiquetaDeLaEdad()) }} del Art. 30 del Decreto 199-2006, reformado por el Decreto 59-2023: cada renglón con el porcentaje que le da la ley.</p>
            @elseif ($proyeccion->elPagadorNoAceptaLaLey())
                <p>{{ $proyeccion->pagador }} no acepta el descuento de ley de la tercera y cuarta edad.</p>
            @else
                <p>A los pacientes de la tercera y cuarta edad se les aplica su descuento de ley.</p>
            @endif
            <div class="no-es-factura">ESTE DOCUMENTO NO ES UNA FACTURA</div>
        </footer>
        </div>
    </div>
</body>
</html>
