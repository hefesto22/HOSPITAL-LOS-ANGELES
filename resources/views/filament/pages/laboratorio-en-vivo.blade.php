{{--
    Laboratorio en vivo (21-dic-2026): lo que queda de cada producto que
    maneja laboratorio. Lo arma `ExistenciasDelLaboratorio`; la página se
    vuelve a leer sola cada 30 segundos con `wire:poll`.

    1. Los recuadros: cuántos productos hay en cada estado.
    2. La tabla: lo urgente arriba —vencido, en cero, se acaba, por
       vencer—, después lo que está bien y al final lo que todavía no se
       cuenta (stock infinito).
--}}
<x-filament-panels::page>
    <div class="sh lv" wire:poll.{{ \App\Filament\Pages\LaboratorioEnVivo::CADA_SEGUNDOS }}s="refrescar">
        @php
            $estados = [
                'vencido'    => ['Vencido', 'lv-rojo'],
                'cero'       => ['En cero', 'lv-rojo'],
                'se_acaba'   => ['Se acaba', 'lv-ambar'],
                'por_vencer' => ['Por vencer', 'lv-ambar'],
                'bien'       => ['Bien', 'lv-verde'],
                'sin_contar' => ['Sin contar', 'lv-gris'],
            ];
        @endphp

        <div class="lv-vivo">
            <span class="lv-punto" aria-hidden="true"></span>
            Actualizado a las {{ $leidoA }} · se actualiza cada {{ \App\Filament\Pages\LaboratorioEnVivo::CADA_SEGUNDOS }} segundos
        </div>

        <div class="lv-recuadros">
            @foreach ($estados as $clave => [$nombre, $color])
                <div class="sh-panel lv-recuadro">
                    <span class="lv-marca {{ $color }}"></span>
                    <span class="sh-etiqueta">{{ $nombre }}</span>
                    <span class="lv-numero">{{ $cuantosPorEstado[$clave] ?? 0 }}</span>
                </div>
            @endforeach
        </div>

        <div class="sh-panel">
            @if ($filasDelLaboratorio === [])
                <p class="sh-nota" style="padding: 1rem">Ningún producto está marcado para que lo maneje laboratorio.</p>
            @else
                <div style="overflow-x: auto">
                    <table class="sh-tabla">
                        <thead>
                            <tr>
                                <th>Producto</th>
                                <th>Estado</th>
                                <th class="sh-num">Hay</th>
                                <th class="sh-num">Gasto {{ \App\Services\ExistenciasDelLaboratorio::DIAS_DE_GASTO }} días</th>
                                <th class="sh-num">Alcanza</th>
                                <th>Vence</th>
                                <th>Abierto</th>
                                <th>Último movimiento</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($filasDelLaboratorio as $fila)
                                @php [$nombreEstado, $colorEstado] = $estados[$fila['estado']] ?? ['—', 'lv-gris']; @endphp
                                <tr wire:key="lv-{{ $fila['id'] }}">
                                    <td>
                                        <span class="sh-tabla-nombre">{{ $fila['nombre'] }}</span>
                                        <span class="sh-tabla-detalle">{{ $fila['codigo'] }}</span>
                                    </td>
                                    <td><span class="lv-estado {{ $colorEstado }}">{{ $nombreEstado }}</span></td>
                                    <td class="sh-num sh-total">
                                        @if ($fila['cantidad'] === null)
                                            ∞
                                        @else
                                            {{ $fila['cantidad'] }} {{ $fila['unidad'] }}
                                            @if ($fila['lotes'] > 1)
                                                <span class="sh-tabla-detalle">{{ $fila['lotes'] }} lotes</span>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="sh-num">{{ $fila['gasto'] === '0' ? '—' : $fila['gasto'].' '.$fila['unidad'] }}</td>
                                    <td class="sh-num">
                                        @if ($fila['alcanza'] === null)
                                            —
                                        @else
                                            {{ $fila['alcanza'] === 1 ? '1 día' : $fila['alcanza'].' días' }}
                                        @endif
                                    </td>
                                    <td>
                                        @if ($fila['vence'] === null)
                                            —
                                        @else
                                            {{ \Carbon\CarbonImmutable::parse($fila['vence'])->format('d/m/Y') }}
                                            <span class="sh-tabla-detalle">
                                                @if ($fila['dias_para_vencer'] < 0)
                                                    venció hace {{ abs($fila['dias_para_vencer']) }} días
                                                @elseif ($fila['dias_para_vencer'] === 0)
                                                    vence hoy
                                                @else
                                                    en {{ $fila['dias_para_vencer'] }} días
                                                @endif
                                            </span>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($fila['abierto'] === null)
                                            —
                                        @else
                                            {{ \Carbon\CarbonImmutable::parse($fila['abierto'])->format('d/m/Y') }}
                                            <span class="sh-tabla-detalle">hace {{ $fila['dias_abierto'] }} días</span>
                                        @endif
                                    </td>
                                    <td>
                                        {{ $fila['ultimo'] === null ? '—' : \Carbon\CarbonImmutable::parse($fila['ultimo'])->format('d/m/Y H:i') }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>

    @include('filament.partials.estilos-de-reporte')

    <style>
        .lv-vivo { display: inline-flex; align-items: center; gap: .5rem; font-size: .8125rem; color: var(--sh-tenue); }
        .lv-punto {
            width: .5rem; height: .5rem; border-radius: 999px; background: rgb(34 197 94);
            box-shadow: 0 0 0 0 rgb(34 197 94 / .6); animation: lv-latido 2s infinite;
        }
        @keyframes lv-latido {
            0% { box-shadow: 0 0 0 0 rgb(34 197 94 / .6); }
            70% { box-shadow: 0 0 0 .5rem rgb(34 197 94 / 0); }
            100% { box-shadow: 0 0 0 0 rgb(34 197 94 / 0); }
        }
        .lv-recuadros { display: grid; gap: .75rem; grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr)); }
        .lv-recuadro { display: flex; flex-direction: column; gap: .25rem; padding: .875rem 1rem; position: relative; }
        .lv-numero { font-size: 1.75rem; font-weight: 700; line-height: 1; color: var(--sh-texto); font-variant-numeric: tabular-nums; }
        .lv-marca { position: absolute; top: .875rem; right: 1rem; width: .625rem; height: .625rem; border-radius: 999px; }
        .lv-estado {
            display: inline-block; padding: .15rem .55rem; border-radius: 999px;
            font-size: .75rem; font-weight: 600; white-space: nowrap;
        }
        .lv-marca.lv-rojo { background: rgb(220 38 38); }
        .lv-marca.lv-ambar { background: rgb(217 119 6); }
        .lv-marca.lv-verde { background: rgb(22 163 74); }
        .lv-marca.lv-gris { background: rgb(161 161 170); }
        .lv-estado.lv-rojo { background: rgb(254 226 226); color: rgb(185 28 28); }
        .lv-estado.lv-ambar { background: rgb(254 243 199); color: rgb(146 64 14); }
        .lv-estado.lv-verde { background: rgb(220 252 231); color: rgb(21 128 61); }
        .lv-estado.lv-gris { background: rgb(244 244 245); color: rgb(82 82 91); }
        .dark .lv-estado.lv-rojo { background: rgb(248 113 113 / .12); color: rgb(252 165 165); }
        .dark .lv-estado.lv-ambar { background: rgb(251 191 36 / .12); color: rgb(253 230 138); }
        .dark .lv-estado.lv-verde { background: rgb(74 222 128 / .12); color: rgb(134 239 172); }
        .dark .lv-estado.lv-gris { background: rgb(161 161 170 / .12); color: rgb(212 212 216); }
        .lv .sh-tabla th { text-align: left; font-size: .75rem; font-weight: 600; color: var(--sh-tenue); padding: .625rem .75rem; }
        .lv .sh-tabla td { padding: .625rem .75rem; vertical-align: top; }
    </style>
</x-filament-panels::page>
