{{-- El descuento de un renglón de la factura, igual que en la cuenta: el de ley y el del hospital juntos, con su porcentaje. --}}
@if ((float) ($hecho['descuento'] ?? 0) > 0)
    <span class="sihla-desc">− {{ $cifra($hecho['descuento']) }}</span>
    @if (filled($hecho['porcentaje'] ?? null))
        <span class="sihla-desc-pct">{{ $hecho['porcentaje'] }}</span>
    @endif
@else
    <span class="sihla-nada">—</span>
@endif
