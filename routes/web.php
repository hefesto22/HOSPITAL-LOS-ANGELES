<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Filament v4 toma control de "/" porque el panel está configurado con
| ->path('/') en AdminPanelProvider. NO definir aquí Route::get('/') —
| Filament lo perderá si la ruta web tiene mayor prioridad.
|
| Este archivo queda disponible para rutas custom adicionales (webhooks,
| callbacks OAuth, endpoints públicos puntuales) que NO conflictúen con
| las rutas de Filament.
|
| Las rutas internas del panel (/login, /dashboard, /users, /shield/roles,
| /horizon, etc.) las gestiona Filament automáticamente.
*/

use App\Domain\Enums\AccionDeLectura;
use App\Http\Controllers\ConsumoDeProductosController;
use App\Http\Controllers\ReporteDeHonorariosController;
use App\Http\Controllers\ReporteDelMesController;
use App\Models\Factura;
use App\Models\Item;
use App\Models\Presupuesto;
use App\Models\PrincipioActivo;
use App\Models\Sede;
use App\Models\TurnoDeCaja;
use App\Services\ProyectorDeLaCotizacion;
use App\Support\ArqueoDelTurno;
use App\Support\BitacoraDeLectura;
use App\Support\NumeroEnLetras;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Etiquetas para imprimir
|--------------------------------------------------------------------------
|
| Tres cosas distintas se etiquetan en este hospital, y cada una resuelve
| un problema propio:
|
|   · LA PRESENTACIÓN — la caja de 100, el blíster de 12. Es lo único que
|     existe físicamente y lo único que se puede agarrar con la mano, así
|     que es lo que se escanea al recibir y al dispensar.
|   · EL PRINCIPIO ACTIVO — la etiqueta de la GAVETA. Se escanea y salen
|     todos los productos que lo llevan, en cualquier forma.
|   · EL ÍTEM — el código interno del catálogo. Sigue sirviendo para todo
|     lo que no viene envasado: un estudio, un procedimiento, un honorario.
|
| Van como rutas web y no como acciones de Filament a propósito: imprimir
| es abrir una página y apretar Ctrl+P. Un modal con JavaScript que arma
| otra ventana es más frágil, se lo come el bloqueador de pop-ups, y falla
| justo el día que hay que mostrarlo.
|
| ⚠️ Autenticadas y autorizadas igual que la ficha. Una ruta de impresión
| sin candado es un listado del catálogo entero servido por URL a
| cualquiera que adivine un id.
*/
Route::middleware(['web', 'auth'])->group(function (): void {
    /**
     * La hoja, armada igual para las tres.
     *
     * ⚠️ El enlace al OTRO formato se arma acá y se le pasa hecho a la
     * vista. Antes lo armaba la vista con `route('etiquetas.item', ...)`
     * fijo, y desde que hay más de un tipo de etiqueta eso mentía: al
     * principio activo le generaba la URL del ÍTEM con ese id —otro
     * producto— sin dar ningún error.
     *
     * @param array<string, mixed> $parametros
     */
    $hoja = function (
        string $ruta,
        array $parametros,
        string $codigo,
        string $nombre,
        ?string $subtitulo,
    ): View {
        /*
         * Dos formatos, y cada uno resuelve un problema distinto:
         *
         *   · `media` — media hoja A4 con UN código grande, para la
         *     gaveta o el estante. Es la que se lee de lejos.
         *   · `hoja`  — treinta etiquetas chicas en una A4, para el
         *     frasco, el blíster reenvasado y la caja.
         *
         * El default es la grande: es la que se pide de a una.
         */
        $formato = request()->string('formato', 'media')->toString();
        $formato = in_array($formato, ['media', 'hoja'], true) ? $formato : 'media';

        $copias = max(1, min(60, (int) request()->integer('copias', 30)));

        return view('etiquetas.item', [
            'codigo'         => $codigo,
            'nombre'         => $nombre,
            'subtitulo'      => $subtitulo,
            'formato'        => $formato,
            'copias'         => $formato === 'media' ? 1 : $copias,
            'urlOtroFormato' => $formato === 'media'
                ? route($ruta, [...$parametros, 'formato' => 'hoja', 'copias' => 30])
                : route($ruta, [...$parametros, 'formato' => 'media']),
        ]);
    };

    /*
     * La etiqueta del ÍTEM, con su código interno. Es la del catálogo:
     * lo que no viene en ninguna caja y aun así hay que poder identificar.
     */
    Route::get('/etiquetas/item/{item}', function (Item $item) use ($hoja) {
        abort_unless(auth()->user()?->can('view', $item) ?? false, 403);

        $principio = $item->principio_activo;

        return $hoja(
            'etiquetas.item',
            ['item' => $item->getKey()],
            $item->codigo,
            $item->nombre,
            is_string($principio) && $principio !== '' && $principio !== $item->nombre
                ? $principio
                : null,
        );
    })->name('etiquetas.item');

    /*
     * La etiqueta del ESTANTE, que es de lo que se trata todo esto: se
     * pega en la gaveta del acetaminofén y al escanearla salen los cuatro
     * productos que lo llevan.
     */
    Route::get('/etiquetas/principio/{principio}', function (PrincipioActivo $principio) use ($hoja) {
        abort_unless(auth()->user()?->can('view', $principio) ?? false, 403);

        return $hoja(
            'etiquetas.principio',
            ['principio' => $principio->getKey()],
            $principio->codigo,
            $principio->nombre,
            $principio->tambien_llamado,
        );
    })->name('etiquetas.principio');

    /*
    |------------------------------------------------------------------
    | La factura, para papel
    |------------------------------------------------------------------
    |
    | Misma decisión que las etiquetas: una página que se abre y se
    | imprime con Ctrl+P. Un PDF armado en el servidor agrega una
    | dependencia, tarda, y falla justo a las once de la noche con la
    | familia esperando el papel para irse.
    |
    | 🔴 TODO lo que se imprime sale de la fila de la factura, congelado
    | el día de la emisión. Lo único que se lee del sistema son los datos
    | del emisor: el hospital no cambia de nombre entre dos impresiones,
    | y si cambia, es el nombre de hoy el que corresponde.
    */
    Route::get('/facturas/{factura}/imprimir', function (Factura $factura, Request $peticion) {
        abort_unless(auth()->user()?->can('view', $factura) ?? false, 403);

        $factura->load(['detalle', 'cuenta:id,numero', 'rangoCai']);

        $sede = Sede::query()->findOrFail($factura->sede_id);

        return view('facturas.imprimir', [
            'factura'  => $factura,
            'sede'     => $sede,
            'enLetras' => NumeroEnLetras::lempiras($factura->total),

            /*
             * Adentro del modal la misma página se muestra en un iframe.
             * Ahí la barra de arriba sobra y encima estorba: «Volver»
             * navegaría el iframe y dejaría el modal mostrando la
             * pantalla anterior, adentro de sí mismo.
             */
            'incrustada' => $peticion->boolean('incrustada'),

            /*
             * El rango autorizado también va impreso: es lo que permite
             * verificar de un vistazo que este número cae adentro de lo
             * que el SAR autorizó.
             */
            'rango' => $factura->rangoCai === null
                ? '—'
                : $factura->rangoCai->numeroDe($factura->rangoCai->desde)
                    .' a la '.$factura->rangoCai->numeroDe($factura->rangoCai->hasta),
        ]);
    })->name('facturas.imprimir');

    /*
    |------------------------------------------------------------------
    | La cotización, para papel (Mauricio, 3-dic-2026)
    |------------------------------------------------------------------
    |
    | «Que se pueda imprimir la cotización»: a quien preguntó cuánto le
    | salen los exámenes, o a la familia antes de la cirugía. Misma
    | decisión que la factura —una página que se imprime con Ctrl+P— y
    | mismo permiso que abrir el presupuesto en el panel.
    |
    | Sale con el precio con que se cotizó cada renglón, no con el de hoy.
    */
    Route::get('/presupuestos/{presupuesto}/imprimir', function (Presupuesto $presupuesto, Request $peticion) {
        abort_unless(auth()->user()?->can('view', $presupuesto) ?? false, 403);

        $presupuesto->load([
            'detalle.item:id,codigo',
            'convenio',
            'expediente:id,numero',
            'persona',
            'createdBy:id,name',
        ]);

        $sede = Sede::query()->findOrFail($presupuesto->sede_id);

        /*
         * Lo que la cotización adelanta (21-dic-2026): el descuento de ley
         * de la tercera o cuarta edad renglón por renglón, y con seguro
         * cuánto pone él. «Son…» dice lo que se va a pagar.
         */
        $proyeccion = app(ProyectorDeLaCotizacion::class)->de($presupuesto, now());

        return view('presupuestos.imprimir', [
            'presupuesto' => $presupuesto,
            'sede'        => $sede,
            'proyeccion'  => $proyeccion,
            'enLetras'    => NumeroEnLetras::lempiras($proyeccion->aPagar->redondeado(2)),
            'incrustada'  => $peticion->boolean('incrustada'),
        ]);
    })->name('presupuestos.imprimir');

    /*
    |------------------------------------------------------------------
    | El cierre de caja impreso (Mauricio, 3-dic-2026)
    |------------------------------------------------------------------
    |
    | «Al darle contar y cerrar, que se abra un modal para imprimir el
    | reporte: así lo manejan bien por turno y tienen su copia física.»
    | Sale al cerrar el turno y se puede volver a sacar desde «Abrir
    | turno», en el último que se cerró. Mismo permiso que ver el turno.
    |
    | Lleva los nombres de los pacientes de cada recibo: cada vez que se
    | abre queda en la bitácora de lectura.
    */
    Route::get('/turnos/{turno}/imprimir', function (TurnoDeCaja $turno, Request $peticion) {
        abort_unless(auth()->user()?->can('view', $turno) ?? false, 403);

        BitacoraDeLectura::registrar(
            recursoTipo: TurnoDeCaja::class,
            recursoId: $turno->id,
            accion: AccionDeLectura::Imprimir,
            motivoTexto: 'CIERRE DE CAJA '.$turno->numero,
        );

        return view('turnos.imprimir', [
            'arqueo'     => ArqueoDelTurno::de($turno),
            'sede'       => Sede::query()->findOrFail($turno->sede_id),
            'incrustada' => $peticion->boolean('incrustada'),
        ]);
    })->name('turnos.imprimir');

    /*
    |------------------------------------------------------------------
    | Los honorarios del período, para papel (11-nov-2026)
    |------------------------------------------------------------------
    |
    | El de un médico —lo que se le entrega al liquidarle, con su firma
    | de recibido—, el de un turno o área del personal, y el general, de
    | la A a la Z. Mismo permiso que la pantalla «Honorarios por médico»,
    | y cada impresión queda en la bitácora: el papel lleva nombres de
    | pacientes.
    |
    | `{medico}` va como número y no con el modelo: el enlace también
    | tiene que abrir al médico que se dio de baja después de cobrar.
    */
    Route::get('/honorarios/reporte', [ReporteDeHonorariosController::class, 'general'])
        ->name('honorarios.reporte');

    Route::get('/honorarios/reporte/{medico}', [ReporteDeHonorariosController::class, 'medico'])
        ->whereNumber('medico')
        ->name('honorarios.reporte.medico');

    Route::get('/honorarios/reporte/turno/{item}', [ReporteDeHonorariosController::class, 'turno'])
        ->whereNumber('item')
        ->name('honorarios.reporte.turno');

    /*
    |------------------------------------------------------------------
    | El reporte del mes, para papel (11-nov-2026)
    |------------------------------------------------------------------
    |
    | Mismo permiso que la pantalla «Reporte del mes», y cada impresión
    | queda en la bitácora: con las facturas lleva nombres de pacientes.
    */
    Route::get('/reportes/mes', ReporteDelMesController::class)
        ->name('reportes.mes');

    /*
    |------------------------------------------------------------------
    | El consumo de productos, para papel (11-nov-2026)
    |------------------------------------------------------------------
    |
    | Mismo permiso que la pantalla «Consumo de productos», y cada
    | impresión queda en la bitácora: con cada uso lleva nombres de
    | pacientes.
    */
    Route::get('/reportes/consumo', ConsumoDeProductosController::class)
        ->name('reportes.consumo');
});
