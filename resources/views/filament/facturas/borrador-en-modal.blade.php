{{-- El borrador adentro del modal. La llave evita que la página de atrás lo rearme al repintarse. --}}
@livewire(\App\Livewire\ModalDeBorrador::class, ['borrador' => $borrador], key('borrador-'.$borrador))
