<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\PrecioDeForma;
use App\Filament\Resources\Items\Pages\CreateItem;
use App\Filament\Resources\Items\Schemas\FormasDeVenta;
use App\Filament\Resources\Productos\ProductoResource;
use App\Models\Item;
use App\Models\Producto;
use App\Services\PreciosDesdeLosMinimos;
use App\Services\RegistradorDeProducto;
use App\Services\SincronizadorDePrincipiosActivos;
use App\Services\UbicadorDeProducto;
use App\Support\NumeroDeFormulario;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;

/**
 * Alta de un producto de farmacia.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 RÁPIDO Y CON PRECIO (Mauricio, 2-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «Que registrar un producto sea más sencillo, profesional y rápido.»
 *
 *   · El producto nace con precio: el mínimo de cada forma se escribe al
 *     lado de la forma (`FormasDeVenta`) y se guarda junto con la ficha,
 *     los envases y dónde hay, todo o nada (`RegistradorDeProducto`).
 *   · «Guardar y registrar otro» es el botón principal: guarda y deja el
 *     formulario listo para el siguiente, con el tipo, la categoría, en
 *     qué se dispensa y dónde hay ya puestos, y el cursor en Nombre.
 *   · «Registrar uno parecido» —desde la lista o la ficha— abre el alta
 *     con todo copiado de otro producto menos el nombre y el código de
 *     barras, y lo mantiene producto tras producto: es como se cargan
 *     las series (TUBO ENDOTRAQUEAL 2, 3, 3.5…).
 *
 * ─────────────────────────────────────────────────────────────────────
 * ⚠️ YA NO PASA POR EL ALTA DEL CATÁLOGO DE SERVICIOS
 * ─────────────────────────────────────────────────────────────────────
 *
 * Hereda de `CreateItem` por el código asignado al guardar
 * (`mutateFormDataBeforeCreate`), pero NO por su `handleRecordCreation`:
 * esa escribe los precios de servicios por pagador y exige el de lista
 * escrito como número suelto, que en farmacia no existe —acá la lista
 * sale del mínimo—. Llamarla rompía el alta de cualquier producto
 * («Falta el precio de lista»). Tampoco hay un `afterCreate` en el padre
 * desde el 13-oct-2026: llamarlo era otro error.
 */
class CreateProducto extends CreateItem
{
    protected static string $resource = ProductoResource::class;

    private const MOTIVO = 'PRECIO DEL ALTA DEL PRODUCTO';

    /**
     * Lo que se repite de un producto al siguiente con «Guardar y
     * registrar otro». El resto se limpia.
     */
    private const SE_REPITE = [
        'tipo',
        'categoria_id',
        'unidad_dispensacion_id',
        'stock_infinito',
        'lo_maneja_laboratorio',
        'ubicaciones',
        'se_almacena',
        'regimen_isv',
    ];

    /**
     * Lo que NUNCA se copia de un parecido: es lo que lo hace otro
     * producto.
     */
    private const NO_SE_COPIA = [
        'nombre',
        'codigo',
        'codigo_barras',
        'descripcion',
    ];

    /**
     * El producto del que se copia («Registrar uno parecido»). Viaja en
     * la dirección para que «Guardar y registrar otro» siga copiando.
     */
    #[Url]
    public ?int $parecido = null;

    /**
     * Lo que quedó cobrando cada forma, para el aviso.
     */
    protected string $preciosDelAlta = '';

    /**
     * @param array<string, mixed> $data
     *
     * @throws Halt
     */
    protected function handleRecordCreation(array $data): Model
    {
        $formas = FormasDeVenta::paraRegistrar($data[FormasDeVenta::CAMPO] ?? null);
        $sueltaPrincipal = FormasDeVenta::esSi($data[FormasDeVenta::SUELTA_PRINCIPAL] ?? null);
        $minimoSuelto = FormasDeVenta::minimoDeLaSuelta($data[FormasDeVenta::CAMPO] ?? null);
        $lugares = UbicadorDeProducto::idsDelFormulario($data['ubicaciones'] ?? null);

        unset(
            $data[FormasDeVenta::CAMPO],
            $data[FormasDeVenta::SUELTA_PRINCIPAL],
            $data['ubicaciones'],
            $data['precios'],
            $data['precios_motivo'],
        );

        try {
            $registrado = app(RegistradorDeProducto::class)->registrar(
                atributos: $data,
                formas: $formas,
                sueltaPrincipal: $sueltaPrincipal,
                minimoSuelto: $minimoSuelto,
                lugares: $lugares,
                motivo: self::MOTIVO,
            );
        } catch (SihlaException $e) {
            Notification::make()
                ->danger()
                ->title('No se creó el producto')
                ->body($e->getMessage())
                ->persistent()
                ->send();

            throw new Halt;
        }

        $this->preciosDelAlta = implode(' · ', array_map(
            static fn (PrecioDeForma $forma): string => $forma->rotulo.' '.$forma->lista->formateado(),
            $registrado['precios']->formas,
        ));

        return $registrado['producto'];
    }

    /**
     * «Guardar y registrar otro» primero: es lo que se hace cuando se
     * carga mercadería nueva, uno detrás de otro. «Guardar» lleva a la
     * ficha del que se acaba de crear.
     *
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getCreateAnotherFormAction()
                ->label('Guardar y registrar otro')
                ->color('primary'),
            $this->getCreateFormAction()
                ->label('Guardar')
                ->color('gray'),
            $this->getCancelFormAction(),
        ];
    }

    /**
     * Lo que se repite al registrar otro. Viniendo de un parecido se
     * repite todo menos lo que lo hace otro producto: así se carga una
     * serie sin volver a escribir los envases ni los precios.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function preserveFormDataWhenCreatingAnother(array $data): array
    {
        return $this->parecido !== null
            ? Arr::except($data, self::NO_SE_COPIA)
            : Arr::only($data, self::SE_REPITE);
    }

    /**
     * Viniendo de «Registrar uno parecido», el formulario abre con todo
     * lo del otro producto menos lo que lo hace otro.
     */
    protected function afterFill(): void
    {
        if ($this->parecido === null) {
            return;
        }

        $modelo = Producto::query()->find($this->parecido);

        if (! $modelo instanceof Producto) {
            $this->parecido = null;

            return;
        }

        /*
         * ⚠️ Sin un segundo `fill()`: el repetidor de las formas de venta
         * recuerda la fila que puso por defecto en el primero y, al volver
         * a llenarse, la pone ENCIMA de las filas que llegan
         * (`Repeater::mergeHydratedDefaultStateWithItemsState()`). El
         * parecido abría con la suelta vacía y sin sus envases. Se escribe
         * el estado y se vuelven a armar las filas sin repetir los ganchos,
         * como hace Filament en «Guardar y registrar otro» (§9.M38).
         */
        $this->form->rawState([
            ...$this->form->getRawState(),
            ...self::plantillaDe($modelo),
        ]);

        $sinPorDefecto = null;

        $this->form->hydrateState($sinPorDefecto, shouldCallHydrationHooks: false);
    }

    /**
     * Se va a la ficha y no al listado: «Guardar» es para seguir con ese
     * producto. Para seguir cargando está «Guardar y registrar otro».
     */
    protected function getRedirectUrl(): string
    {
        $producto = $this->getRecord();

        return $producto instanceof Item
            ? $this->getResource()::getUrl('edit', ['record' => $producto])
            : $this->getResource()::getUrl('index');
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title('Producto creado con su precio')
            ->body($this->preciosDelAlta !== '' ? $this->preciosDelAlta : null);
    }

    /**
     * ⚠️ Después de guardar y NO antes: Filament sincroniza la relación
     * muchos-a-muchos recién cuando el modelo ya existe, así que antes de
     * este punto la lista de principios todavía es la vieja.
     *
     * De acá sale `items.principio_activo`, que es lo que alimenta la
     * columna generada `nombre_busqueda` — el buscador del mostrador. El
     * porqué completo está en `SincronizadorDePrincipiosActivos`.
     *
     * Y el cursor vuelve a Nombre: con «Guardar y registrar otro» lo que
     * sigue es escribir el nombre del siguiente. Con «Guardar» la página
     * se va a la ficha y esto no se nota.
     */
    protected function afterCreate(): void
    {
        /** @var Item $producto */
        $producto = $this->record;

        app(SincronizadorDePrincipiosActivos::class)->actualizarElTextoDe($producto);

        $this->js("setTimeout(() => document.querySelector('input[id$=\".nombre\"]')?.focus(), 60)");
    }

    /**
     * Lo que se copia de un producto a uno parecido: la ficha, los
     * envases como nuevos, dónde hay, los principios activos y lo mínimo
     * de cada forma.
     *
     * @return array<string, mixed>
     */
    private static function plantillaDe(Producto $modelo): array
    {
        $ubicador = app(UbicadorDeProducto::class);
        $donde = $ubicador->dondeEsta($modelo);
        $estado = FormasDeVenta::estadoDe($modelo);
        $minimos = app(PreciosDesdeLosMinimos::class)->minimosDe($modelo, now());

        $filas = [
            FormasDeVenta::LA_SUELTA => FormasDeVenta::filaDeLaSuelta($modelo->unidad_dispensacion_id, $minimos['suelta']?->redondeado(2)),
        ];

        foreach ($estado[FormasDeVenta::CAMPO] as $fila) {
            if (FormasDeVenta::esSi($fila['es_suelta'] ?? null)) {
                continue;
            }

            $trae = NumeroDeFormulario::aDecimal($fila['unidades_por_presentacion']);
            $minimo = $trae instanceof Decimal
                ? ($minimos['envases'][PreciosDesdeLosMinimos::clave($fila['unidad_id'], $trae)] ?? null)
                : null;

            $filas[(string) Str::uuid()] = [
                'es_suelta'                 => false,
                'presentacion_id'           => null,
                'usada'                     => false,
                'principal'                 => $fila['principal'],
                'era'                       => null,
                'era_clave'                 => null,
                'unidad_id'                 => $fila['unidad_id'],
                'unidades_por_presentacion' => $fila['unidades_por_presentacion'],
                'minimo'                    => $minimo?->redondeado(2),
                'minimo_era'                => null,
            ];
        }

        return [
            'tipo'                          => $modelo->tipo->value,
            'categoria_id'                  => $modelo->categoria_id,
            'unidad_dispensacion_id'        => $modelo->unidad_dispensacion_id,
            'stock_infinito'                => (bool) $modelo->stock_infinito,
            'lo_maneja_laboratorio'         => (bool) $modelo->lo_maneja_laboratorio,
            'ubicaciones'                   => $donde !== [] ? $donde : $ubicador->porDefecto(),
            'regimen_isv'                   => $modelo->regimen_isv->value,
            'requiere_lote'                 => (bool) $modelo->requiere_lote,
            'requiere_receta'               => (bool) $modelo->requiere_receta,
            'es_controlado'                 => (bool) $modelo->es_controlado,
            'fraccionable'                  => (bool) $modelo->fraccionable,
            'unidad_fraccion_id'            => $modelo->unidad_fraccion_id,
            'fracciones_por_unidad'         => $modelo->fracciones_por_unidad,
            'horas_caducidad_post_apertura' => $modelo->horas_caducidad_post_apertura,
            'codigo_atc'                    => $modelo->codigo_atc,
            'principiosActivos'             => $modelo->principiosActivos->modelKeys(),
            FormasDeVenta::CAMPO            => $filas,
            FormasDeVenta::SUELTA_PRINCIPAL => $estado[FormasDeVenta::SUELTA_PRINCIPAL],
        ];
    }
}
