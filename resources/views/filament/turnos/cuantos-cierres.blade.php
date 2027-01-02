{{-- Cuántas hojas va a traer el Excel, antes de bajarlo. --}}
<div @class(['ct-hojas', 'ct-hojas-no' => ! $sePuede]) role="status">
    <x-filament::icon icon="heroicon-o-table-cells" />
    <span>{{ $dice }}</span>
</div>
