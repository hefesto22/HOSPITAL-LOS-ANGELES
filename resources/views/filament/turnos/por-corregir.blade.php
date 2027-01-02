{{--
    «Revisá tu cierre»: la franja roja arriba de cualquier pantalla para
    quien tiene un corte marcado mal (Mauricio, 2-ene-2027: «le aparece
    notificación de que tiene que revisar ese turno»).

    Está en el marco de la página, que se pinta una vez al abrirla. Por eso
    se esconde con el aviso `cierre-corregido`, que manda «Turnos de caja»
    al guardar la corrección.
--}}
@if ($turnos->isNotEmpty())
    <style>
        .ct-franja { display: flex; align-items: center; gap: 1rem; margin-top: 1.25rem; padding: .8rem 1rem; border: 1px solid #b91c1c; border-radius: .75rem; background: #fef2f2; color: #7f1d1d; font-size: .875rem; line-height: 1.3rem; }
        .ct-franja svg { flex: none; width: 1.6rem; height: 1.6rem; color: #b91c1c; }
        .ct-franja div { flex: 1; min-width: 0; }
        .ct-franja strong { display: block; font-size: 1rem; font-weight: 700; }
        .ct-franja span { overflow-wrap: anywhere; }
        .ct-franja a { flex: none; display: inline-flex; align-items: center; height: 2.75rem; padding: 0 1.15rem; border-radius: .6rem; background: #b91c1c; color: #fff; font-weight: 700; }
        .ct-franja a:hover { background: #991b1b; }
        .ct-franja a:focus-visible { outline: 2px solid #f59e0b; outline-offset: 2px; }
        .dark .ct-franja { background: #3f0f12; color: #fecaca; }
        .dark .ct-franja svg { color: #fca5a5; }
        .dark .ct-franja strong { color: #fff; }
        .dark .ct-franja a { background: #fafafa; color: #7f1d1d; }
        @media (max-width: 30rem) { .ct-franja { flex-wrap: wrap; } .ct-franja a { width: 100%; justify-content: center; } }
    </style>

    @foreach ($turnos as $turno)
        <div class="ct-franja" role="alert" x-data="{ pendiente: true }" x-show="pendiente" x-on:cierre-corregido.window="if ($event.detail.turno === {{ $turno->id }}) pendiente = false">
            <x-filament::icon icon="heroicon-o-exclamation-triangle" />
            <div>
                <strong>Revisá tu cierre del {{ \App\Services\RevisorDeCierres::cual($turno) }}</strong>
                <span>{{ $turno->revision_nota }}</span>
            </div>
            <a href="{{ \App\Services\RevisorDeCierres::enlace($turno, 'corregirCierre') }}">Corregir</a>
        </div>
    @endforeach
@endif
