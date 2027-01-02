{{--
    ¿Cómo está el corte? (Mauricio, 2-ene-2027)

    Para la administración son dos botones que dicen y cambian el estado:
    «Bien» se guarda al tocarlo; «Mal» abre la ventana para escribir qué.
    Para los demás es lo que se dijo, y a quien le toca corregir, el botón.
--}}
@php
    use App\Domain\Enums\RevisionDelCierre;
    use App\Models\TurnoDeCaja;
    use Illuminate\Support\Facades\Gate;

    $turno = $getRecord();
    $revision = $turno->revision;
    $revisa = Gate::allows('revisar', TurnoDeCaja::class);
    $esBien = $revision === RevisionDelCierre::Bien;
    $esMal = $revision === RevisionDelCierre::Mal;
@endphp

<div class="ct-revision">
    @if ($turno->estaAbierto())
        <span class="ct-tenue">Sigue abierto</span>
    @else
        @if ($revision === RevisionDelCierre::Corregido)
            <span class="ct-corregido" title="Se le pidió: {{ $turno->revision_nota }}">
                {{ $turno->corregidoPor->name ?? 'Quien lo cerró' }} ya lo corrigió
            </span>
        @endif

        @if ($revisa)
            <div class="ct-par">
                <button
                    type="button"
                    @class(['ct-bien', 'ct-si' => $esBien])
                    aria-pressed="{{ $esBien ? 'true' : 'false' }}"
                    wire:click="mountAction('marcarBien', { turno: {{ $turno->id }} })"
                    @disabled($esBien)
                >
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 8.5 6.3 12.3 13.5 4" /></svg>
                    Bien
                </button>
                <button
                    type="button"
                    @class(['ct-mal', 'ct-si' => $esMal])
                    aria-pressed="{{ $esMal ? 'true' : 'false' }}"
                    wire:click="mountAction('marcarMal', { turno: {{ $turno->id }} })"
                >
                    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M4 4l8 8M12 4l-8 8" /></svg>
                    Mal
                </button>
            </div>
        @elseif ($esBien)
            <span class="ct-verde">Está bien</span>
        @elseif ($revision === null)
            <span class="ct-tenue">Sin revisar</span>
        @elseif ($esMal)
            <span class="ct-rojo">Está mal</span>
        @endif

        @if ($esMal)
            <span class="ct-nota">{{ $turno->revision_nota }}</span>

            @if (Gate::allows('corregirCierre', $turno) && $turno->cerrado_por === auth()->id())
                <button type="button" class="ct-corregir" wire:click="mountAction('corregirCierre', { turno: {{ $turno->id }} })">Corregir</button>
            @endif
        @endif
    @endif
</div>
