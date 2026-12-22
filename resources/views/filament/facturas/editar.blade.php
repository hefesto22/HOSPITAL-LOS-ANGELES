{{-- La edición adentro del modal. La llave evita que la página de atrás la rearme al repintarse. --}}
@livewire(\App\Livewire\ModalDeFactura::class, ['factura' => $factura], key('factura-'.$factura))
