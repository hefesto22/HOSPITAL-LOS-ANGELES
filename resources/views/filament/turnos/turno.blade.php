{{--
    El turno, en la lista de «Turnos de caja»: la impresora a la izquierda
    abre el papel del cierre, y al lado cuál es y de qué hora a qué hora.
--}}
@php
    $turno = $getRecord();
    /* El turno C pasa de medianoche y se entiende; el que duró más de un día dice cuándo cerró. */
    $deUnDia = $turno->cerrado_en?->lessThan($turno->abierto_en->copy()->addDay()) ?? true;
@endphp

<div class="ct-turno">
    @if ($turno->estaAbierto())
        <span class="ct-icono" aria-hidden="true"></span>
    @else
        <button
            type="button"
            class="ct-icono"
            title="Ver e imprimir el cierre"
            aria-label="Ver e imprimir el cierre del {{ $turno->etiquetaCorta() }} del {{ $turno->abierto_en->format('d/m') }}"
            wire:click="mountAction('imprimirCierre', { turno: {{ $turno->id }} })"
        >
            <x-filament::icon icon="heroicon-o-printer" />
        </button>
    @endif

    <div title="{{ $turno->numero }}">
        <strong>{{ $turno->etiquetaCorta() }}</strong>
        <small>
            {{ $turno->abierto_en->format('d/m/y') }}{{ $turno->cerrado_en === null
                ? ', desde las '.$turno->abierto_en->format('H:i')
                : ', '.$turno->abierto_en->format('H:i').' a '.($deUnDia ? '' : $turno->cerrado_en->format('d/m').' ').$turno->cerrado_en->format('H:i') }}
        </small>
    </div>
</div>
