<?php

declare(strict_types=1);

namespace App\Filament\Resources\Recepciones\Pages;

use App\Domain\Exceptions\RecepcionException;
use App\Domain\ValueObjects\LineaRecibida;
use App\Filament\Resources\Prestamos\PrestamoResource;
use App\Filament\Resources\Recepciones\RecepcionResource;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\Proveedor;
use App\Models\Recepcion;
use App\Services\AvisoDeLoQueSeDebe;
use App\Services\RegistradorDeRecepcion;
use App\Services\SugerenciasParaRecibir;
use App\Support\NumeroDeFormulario;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Notifications\Actions\Action as NotificationAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Renderless;

/**
 * Guardar acá NO es guardar un formulario: es mover el kardex.
 *
 * Por eso el guardado no lo hace Eloquent con el arreglo del formulario,
 * sino `RegistradorDeRecepcion`, que arma los objetos del dominio y hace
 * las cuatro escrituras —lote, movimiento, costo promedio y linea— en una
 * sola transaccion. Si algo falla, no queda nada.
 *
 * Los errores del dominio se traducen a un error de validacion de
 * Filament y no a una pantalla blanca: quien esta recibiendo necesita
 * poder corregir la linea y volver a intentar sin perder lo tecleado.
 */
class CreateRecepcion extends CreateRecord
{
    protected static string $resource = RecepcionResource::class;

    /**
     * Cuántas líneas se listan en la confirmación antes de resumir el
     * resto. Más que eso no entra en el recuadro sin scroll, y lo que no
     * se ve no se verifica.
     */
    private const RENGLONES_A_LA_VISTA = 12;

    /**
     * La lista que sale debajo del buscador mientras se escribe
     * (`SugerenciasParaRecibir`).
     *
     * ─────────────────────────────────────────────────────────────────
     * 🔴 PÚBLICO: LO LLAMA EL NAVEGADOR (§9.M30)
     * ─────────────────────────────────────────────────────────────────
     *
     * Cualquiera con la página abierta puede llamarlo con cualquier
     * texto, así que vuelve a preguntar si puede recibir y devuelve solo
     * catálogo de lo que su área recibe: código, nombre, envases y cuánto
     * hay en los almacenes que ve. Nada de pacientes ni de costos.
     *
     * `#[Renderless]`: buscar no cambia nada de la pantalla. Sin esto
     * cada pausa del teclado volvía a pintar la recepción entera, con
     * todas sus líneas (§9.M31).
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function sugerenciasParaRecibir(mixed $texto): array
    {
        abort_unless(RecepcionResource::canCreate(), 403);

        return app(SugerenciasParaRecibir::class)->buscar(is_string($texto) ? mb_substr($texto, 0, 80) : '');
    }

    protected function handleRecordCreation(array $data): Model
    {
        $almacen = Almacen::query()->findOrFail($data['almacen_id']);

        $proveedor = isset($data['proveedor_id']) && is_numeric($data['proveedor_id'])
            ? Proveedor::query()->find((int) $data['proveedor_id'])
            : null;

        try {
            return app(RegistradorDeRecepcion::class)->registrar(
                almacen: $almacen,
                lineas: $this->lineasDelFormulario($data),
                proveedor: $proveedor,
                referencia: is_string($data['referencia'] ?? null) ? $data['referencia'] : null,
                fecha: isset($data['fecha_recepcion'])
                    ? Carbon::parse((string) $data['fecha_recepcion'])
                    : null,
                notas: is_string($data['notas'] ?? null) ? $data['notas'] : null,
            );
        } catch (RecepcionException $e) {
            Notification::make()
                ->danger()
                ->title('No se pudo recibir')
                ->body($e->getMessage())
                ->persistent()
                ->send();

            throw ValidationException::withMessages(['data.lineas' => $e->getMessage()]);
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<LineaRecibida>
     */
    private function lineasDelFormulario(array $data): array
    {
        $crudas = is_array($data['lineas'] ?? null) ? $data['lineas'] : [];

        $lineas = [];

        foreach ($crudas as $cruda) {
            if (! is_array($cruda)) {
                continue;
            }

            $vencimiento = $cruda['fecha_vencimiento'] ?? null;

            /*
             * ─────────────────────────────────────────────────────────
             * 🔴 LOS NÚMEROS LLEGAN COMO FLOAT, NO COMO TEXTO
             * ─────────────────────────────────────────────────────────
             *
             * Un `<input type="number">` viaja por Livewire como NÚMERO
             * de JavaScript, así que del otro lado llega `float`. El
             * conversor que vivía acá solo entendía `int` y `string`, y
             * ante cualquier otra cosa devolvía **'0'**.
             *
             * Resultado: se tecleaba «10 cajas de 100» —el resumen de la
             * pantalla, que lee el estado en vivo, mostraba las 1.000
             * unidades correctas— y al guardar el dominio recibía
             * cantidad cero y rebotaba con «tiene que ser mayor que
             * cero», señalando justo el campo que estaba bien lleno.
             *
             * Es la lección 🔴 del bloque 5d-1: un conversor de
             * formulario NUNCA devuelve cero ante lo que no entiende.
             * `NumeroDeFormulario` devuelve null —«no entiendo esto»— y
             * acá se traduce a un error que dice cuál es la línea.
             */
            $cantidad = NumeroDeFormulario::aDecimal($cruda['cantidad_presentacion'] ?? null);
            $porPresentacion = NumeroDeFormulario::aDecimal($cruda['unidades_por_presentacion'] ?? null);

            if ($cantidad === null || $porPresentacion === null) {
                throw ValidationException::withMessages([
                    'data.lineas' => 'Hay una línea con la cantidad o el contenido del envase vacíos '
                        .'o mal escritos. Revisá que sean números.',
                ]);
            }

            $lineas[] = new LineaRecibida(
                item: Item::query()->findOrFail($cruda['item_id']),
                presentacion: isset($cruda['item_presentacion_id']) && is_numeric($cruda['item_presentacion_id'])
                    ? ItemPresentacion::query()->find((int) $cruda['item_presentacion_id'])
                    : null,
                cantidadPresentacion: $cantidad,
                unidadesPorPresentacion: $porPresentacion,
                /*
                 * El costo SÍ puede ser cero y con razón: una donación
                 * entra sin costo. Vacío vale cero; texto que no se
                 * entiende, también — el dominio no puede distinguirlos
                 * y el margen se corrige con un ajuste.
                 */
                /*
                 * La pantalla ya no pide costo (11-oct-2026): llega vacío
                 * y la línea entra sin tocar el promedio. Vacío NO es
                 * cero —cero sería una donación—, por eso `aDecimal()` y
                 * no `aDecimalO()` con un cero de respaldo.
                 */
                costoPorPresentacion: NumeroDeFormulario::aDecimal($cruda['costo_por_presentacion'] ?? null),
                numeroLote: is_string($cruda['numero_lote'] ?? null) ? $cruda['numero_lote'] : null,
                vencimiento: is_string($vencimiento) && $vencimiento !== ''
                    ? Carbon::parse($vencimiento)
                    : null,
                apertura: is_string($cruda['fecha_apertura'] ?? null) && $cruda['fecha_apertura'] !== ''
                    ? Carbon::parse($cruda['fecha_apertura'])
                    : null,
            );
        }

        return $lineas;
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * VERIFICAR ANTES DE QUE ENTRE AL ESTANTE
     * ─────────────────────────────────────────────────────────────────
     *
     * Guardar una recepción NO es guardar un formulario: mueve el kardex,
     * y eso no se deshace con Ctrl+Z —se corrige con un ajuste, que pide
     * motivo y queda escrito—. Un botón
     * que hace todo eso sin preguntar nada es un botón que alguien
     * aprieta con «1000» donde iba «100».
     *
     * Por eso el paso de confirmación muestra el RESUMEN, no un «¿estás
     * seguro?». Lo que hay que verificar es qué entra y a qué almacén,
     * caja por caja. Un «¿seguro?» a secas se contesta que sí sin leer;
     * una lista que no cuadra con lo que hay en la mano, no.
     *
     * ⚠️ Esto NO reemplaza la revisión posterior de otra persona: son dos
     * controles distintos. Este dice «lo que tecleé está bien»; aquel
     * dice «alguien más miró lo que entró». Por eso este SÍ lo puede
     * hacer quien recibe, y aquel no.
     */
    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()
            ->requiresConfirmation()
            ->modalHeading('Verificar antes de ingresar al inventario')
            ->modalDescription(fn (): HtmlString => $this->resumenParaConfirmar())
            ->modalSubmitActionLabel('Sí, ingresar al inventario')
            ->modalIcon('heroicon-o-archive-box-arrow-down');
    }

    /**
     * Lo que va a entrar, línea por línea, y a qué almacén.
     *
     * Se arma del estado del formulario y no del registro, porque acá
     * todavía no hay registro: la idea es justamente verlo ANTES.
     *
     * ⚠️ Línea por línea y no un total de unidades: desde que la
     * recepción no lleva costo (11-oct-2026) el total en lempiras ya no
     * existe, y sumar 200 tabletas con 3 frascos de jarabe da «203» de
     * nada. Lo que se verifica contra lo que hay en la mano es cada caja.
     */
    private function resumenParaConfirmar(): HtmlString
    {
        $lineas = is_array($this->data['lineas'] ?? null) ? $this->data['lineas'] : [];

        $renglones = [];

        foreach ($lineas as $cruda) {
            if (! is_array($cruda)) {
                continue;
            }

            $renglon = $this->comoSeLeeLaLinea($cruda);

            if ($renglon !== null) {
                $renglones[] = $renglon;
            }
        }

        if ($renglones === []) {
            return new HtmlString('Todavía no agregaste ninguna línea.');
        }

        $almacen = is_numeric($this->data['almacen_id'] ?? null)
            ? Almacen::query()->find((int) $this->data['almacen_id'])
            : null;

        /*
         * ⚠️ La deuda va PRIMERO y no de coletilla al final. Este
         * recuadro se lee de arriba hacia abajo y se cierra apenas la
         * lista cuadra: lo que quede debajo no se lee.
         */
        $seDebe = app(AvisoDeLoQueSeDebe::class)->frase($this->itemsDelFormulario());

        $html = $seDebe === null ? '' : '<p>⚠️ '.e($seDebe).'</p>';

        $html .= '<p>Entran'.($almacen instanceof Almacen ? ' a <strong>'.e($almacen->nombre).'</strong>' : '').':</p>'
            .'<ul style="margin:.375rem 0 .5rem;padding-left:1.1rem;list-style:disc;text-align:left">';

        foreach (array_slice($renglones, 0, self::RENGLONES_A_LA_VISTA) as $renglon) {
            $html .= '<li>'.e($renglon).'</li>';
        }

        $html .= '</ul>';

        $resto = count($renglones) - self::RENGLONES_A_LA_VISTA;

        if ($resto > 0) {
            $html .= '<p>y '.$resto.' '.($resto === 1 ? 'línea más' : 'líneas más').'.</p>';
        }

        return new HtmlString(
            $html.'<p>Esto mueve el kardex: para corregirlo después hace falta un ajuste con motivo.</p>'
        );
    }

    /**
     * «2 × CAJA X 100 TABLETAS — ACETAMINOFEN 500 MG TABLETA = 200 TAB».
     *
     * @param array<mixed> $cruda
     */
    private function comoSeLeeLaLinea(array $cruda): ?string
    {
        $cantidad = NumeroDeFormulario::aDecimal($cruda['cantidad_presentacion'] ?? null);
        $porEnvase = NumeroDeFormulario::aDecimal($cruda['unidades_por_presentacion'] ?? null);
        $item = is_numeric($cruda['item_id'] ?? null) ? Item::query()->find((int) $cruda['item_id']) : null;

        if ($cantidad === null || $porEnvase === null || ! $item instanceof Item) {
            return null;
        }

        $presentacion = is_numeric($cruda['item_presentacion_id'] ?? null)
            ? ItemPresentacion::query()->find((int) $cruda['item_presentacion_id'])
            : null;

        $unidad = $item->unidad_dispensacion_id === null ? '' : ' '.$item->unidadDispensacion->codigo;
        $unidades = self::sinCeros($cantidad->por($porEnvase)->redondeado(4));

        if (! $presentacion instanceof ItemPresentacion) {
            return $unidades.$unidad.' — '.$item->nombre.' (sin envase)';
        }

        return self::sinCeros($cantidad->redondeado(4)).' × '.$presentacion->envase()
            .' — '.$item->nombre.' = '.$unidades.$unidad;
    }

    /**
     * «200.0000» → «200», «0.5000» → «0.5».
     */
    private static function sinCeros(string $valor): string
    {
        return str_contains($valor, '.') ? rtrim(rtrim($valor, '0'), '.') : $valor;
    }

    /**
     * Los productos que están en el formulario ahora mismo.
     *
     * Sale del estado en vivo y no del registro porque acá todavía no hay
     * registro: la idea es justamente avisar ANTES de guardar.
     *
     * @return list<int>
     */
    private function itemsDelFormulario(): array
    {
        $lineas = is_array($this->data['lineas'] ?? null) ? $this->data['lineas'] : [];

        $ids = [];

        foreach ($lineas as $cruda) {
            if (is_array($cruda) && is_numeric($cruda['item_id'] ?? null)) {
                $ids[] = (int) $cruda['item_id'];
            }
        }

        return $ids;
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * 🔴 EL AVISO QUE CONVIERTE LA DEUDA EN UNA TAREA
     * ─────────────────────────────────────────────────────────────────
     *
     * Regla de Mauricio: «cuando a nosotros nos entre de ese medicamento
     * a bodega o farmacia, que aparezca que hay que devolverle x cantidad
     * a x empresa o persona».
     *
     * El renglón de la recepción ya lo avisa mientras se teclea y el
     * resumen lo repite antes de confirmar, pero los dos se ven con la
     * caja todavía sin abrir. Este es el que queda DESPUÉS, cuando el
     * producto ya está en el estante y devolverlo es posible — y lleva el
     * botón que abre la pantalla donde se salda, porque un aviso sin
     * dónde apretar es un aviso que se cierra.
     *
     * ⚠️ `persistent()`: los otros avisos del sistema se van solos a los
     * pocos segundos, y está bien —dicen que algo salió—. Este dice que
     * queda algo por hacer, y quien recibe suele estar de espaldas a la
     * pantalla acomodando cajas cuando aparece.
     */
    protected function afterCreate(): void
    {
        $aviso = app(AvisoDeLoQueSeDebe::class);
        $registro = $this->getRecord();

        $items = $this->itemsDelFormulario();

        if ($registro instanceof Recepcion) {
            /*
             * Lo guardado le gana a lo tecleado: entre el formulario y
             * este método el dominio pudo haber unido o descartado
             * líneas, y avisar sobre un producto que al final no entró
             * es la clase de aviso que enseña a no leer los avisos.
             */
            $items = [];

            foreach ($registro->lineas as $linea) {
                $items[] = $linea->item_id;
            }
        }

        $frase = $aviso->frase($items);

        if ($frase === null) {
            return;
        }

        Notification::make()
            ->warning()
            ->persistent()
            ->title('Hay que devolver lo que se pidió prestado')
            ->body($frase)
            ->actions([
                NotificationAction::make('ver_prestamos')
                    ->label('Ver préstamos')
                    ->button()
                    ->url(PrestamoResource::getUrl('index'))
                    ->markAsRead(),
            ])
            ->send();
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Recibido. El kardex ya se movió y el costo promedio se recalculó.';
    }
}
