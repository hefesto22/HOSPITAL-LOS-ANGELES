<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoPresupuesto;
use App\Domain\Enums\OrigenLineaPresupuesto;
use App\Domain\Enums\RangoEdad;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoCorrelativo;
use App\Domain\Exceptions\PresupuestoException;
use App\Domain\ValueObjects\Decimal;
use App\Models\Convenio;
use App\Models\Encuentro;
use App\Models\Expediente;
use App\Models\Item;
use App\Models\ItemPresentacion;
use App\Models\PlantillaPresupuesto;
use App\Models\Presupuesto;
use App\Models\PresupuestoLinea;
use App\Models\Sede;
use App\Support\TextoCanonico;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Arma el presupuesto que se le entrega a la familia (ADR-0008).
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 POR QUÉ NO REUSA `CalculadoraDeCargo`
 * ─────────────────────────────────────────────────────────────────────
 *
 * Porque un presupuesto no es un cargo chiquito: es otra cosa.
 *
 * El cargo pasa por cobertura del seguro, política de descuento
 * comercial, tope autorizado por rol y verificación de existencia. Nada
 * de eso aplica a un estimado —no hay seguro que reparta todavía, nadie
 * autorizó nada y no sale un frasco de bodega— y forzarlo por ese camino
 * obligaría a inventarle una `CoberturaAplicada` falsa a cada línea.
 *
 * Lo que SÍ comparte, porque tiene que dar el mismo número: el
 * `ResolutorDePrecio` —mismo tarifario, mismo convenio, misma vigencia—
 * y el régimen de ISV del ítem.
 *
 * ⚠️ El descuento del Art. 30 NO se comparte, y es a propósito: el
 * presupuesto cotiza en BRUTO y la ley se aplica una sola vez, en el
 * cargo. Aplicarla en los dos lados cobraba el 25 % dos veces.
 *
 * ─────────────────────────────────────────────────────────────────────
 * EL NÚMERO SE GASTA AL CREAR, NO AL EMITIR
 * ─────────────────────────────────────────────────────────────────────
 *
 * Un borrador descartado se lleva un número. Es a propósito: `numero` es
 * NOT NULL y único, y la alternativa —dejarlo nulo hasta emitir— pone al
 * sistema a repartir números en el momento en que alguien imprime, que
 * es cuando menos conviene fallar. Estos correlativos NO son fiscales
 * (`TipoCorrelativo` lo dice en su cabecera): los huecos no le importan
 * a nadie.
 */
final class CotizadorDePresupuesto
{
    /**
     * Cómo se llama la holgura cuando nadie le puso otro nombre: la que
     * agrega la plantilla sola, o la que se agregó con el nombre vacío.
     */
    public const string HOLGURA_POR_DEFECTO = 'HOLGURA DEL PRESUPUESTO';

    /**
     * La holgura que completa el monto acordado va siempre al final del
     * papel, después de todo lo que se agregue: es lo que cierra la
     * cuenta, no un renglón más en el medio.
     */
    public const int ORDEN_DEL_COMPLEMENTO = 1_000_000;

    public function __construct(
        private readonly ResolutorDePrecio $precios,
        private readonly AsignadorDeCorrelativo $correlativos,
    ) {}

    /**
     * Arma un presupuesto en BORRADOR a partir de una plantilla.
     *
     * `$encuentro` es opcional: mucha gente llega solo a preguntar
     * cuánto le sale y todavía no ingresó. Y el paciente también: sin
     * expediente va a nombre de `$aNombreDe` (ver `abrirBorrador()`).
     */
    public function desdePlantilla(
        PlantillaPresupuesto $plantilla,
        ?Expediente $expediente,
        Convenio $convenio,
        Sede $sede,
        CarbonInterface $fecha,
        ?Encuentro $encuentro = null,
        ?string $titulo = null,
        ?string $aNombreDe = null,
        ?string $telefono = null,
        ?RangoEdad $rangoEdad = null,
    ): Presupuesto {
        return DB::transaction(function () use (
            $plantilla,
            $expediente,
            $convenio,
            $sede,
            $fecha,
            $encuentro,
            $titulo,
            $aNombreDe,
            $telefono,
            $rangoEdad
        ): Presupuesto {
            $presupuesto = $this->abrirBorrador(
                expediente: $expediente,
                convenio: $convenio,
                sede: $sede,
                titulo: $titulo ?? $plantilla->nombre,
                encuentro: $encuentro,
                plantilla: $plantilla,
                aNombreDe: $aNombreDe,
                telefono: $telefono,
                rangoEdad: $rangoEdad,
            );

            $orden = 0;

            foreach ($plantilla->lineas()->with('item')->get() as $renglon) {
                $orden += 10;

                $this->agregarDelCatalogo(
                    presupuesto: $presupuesto,
                    item: $renglon->item,
                    cantidad: $renglon->cantidad,
                    fecha: $fecha,
                    orden: $orden,
                    opcional: $renglon->opcional,
                    nota: $renglon->nota,
                );
            }

            $this->recalcular($presupuesto);

            if (Decimal::de($plantilla->holgura_fraccion)->esCero()) {
                return $presupuesto->refresh();
            }

            $this->agregarHolgura(
                presupuesto: $presupuesto,
                monto: Decimal::de($presupuesto->total)
                    ->por($plantilla->holgura_fraccion)
                    ->redondeado(2),
                orden: $orden + 1000,
            );

            return $this->recalcular($presupuesto);
        });
    }

    /**
     * Abre un presupuesto vacío, para armarlo a mano sin plantilla.
     *
     * ─────────────────────────────────────────────────────────────────
     * A NOMBRE DE UN PACIENTE, O DE QUIEN SOLO PREGUNTA (3-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Mauricio: «que se pueda crear la cotización a nombre de x
     * paciente… a veces piden cotización solo por exámenes». Sin
     * expediente va a nombre de `$aNombreDe`, con el teléfono si lo dejó;
     * con expediente, el nombre suelto no se guarda. Sin ninguno de los
     * dos no se abre: lo exige también la base.
     *
     * Nace con su fecha de vencimiento puesta: es lo que dice el papel
     * desde la primera vez que se imprime. Agregarlo a la cuenta la
     * vuelve a contar (`emitir()`).
     */
    public function abrirBorrador(
        ?Expediente $expediente,
        Convenio $convenio,
        Sede $sede,
        string $titulo,
        ?Encuentro $encuentro = null,
        ?PlantillaPresupuesto $plantilla = null,
        ?string $aNombreDe = null,
        ?string $telefono = null,
        ?RangoEdad $rangoEdad = null,
    ): Presupuesto {
        $aQuien = $this->aQuien($expediente, $aNombreDe, $telefono);

        return Presupuesto::create([
            ...$aQuien,

            /*
             * La edad elegida es de quien no está registrado: con
             * paciente sale de su fecha de nacimiento (21-dic-2026).
             */
            'rango_edad'   => $expediente instanceof Expediente ? null : $rangoEdad,
            'sede_id'      => $sede->id,
            'numero'       => $this->correlativos->siguiente($sede, TipoCorrelativo::Presupuesto),
            'encuentro_id' => $expediente instanceof Expediente ? $encuentro?->id : null,
            'convenio_id'  => $convenio->id,
            'plantilla_id' => $plantilla?->id,
            'titulo'       => TextoCanonico::mayusculas($titulo) ?? $titulo,
            'estado'       => EstadoPresupuesto::Borrador,
            'vence_el'     => now()->addDays($this->diasDeVigencia($plantilla))->toDateString(),
        ]);
    }

    /**
     * Los datos del encabezado, mientras sigue vigente: a nombre de quién,
     * el pagador, el ingreso, el título y las notas.
     *
     * 🔴 La persona sigue al expediente. Antes el formulario guardaba el
     * expediente nuevo y dejaba la persona vieja: el papel salía a nombre
     * de quien se había elegido primero.
     *
     * ⚠️ Cambiar el pagador NO vuelve a cotizar los renglones: quedan con
     * el precio con que se agregaron, igual que antes.
     */
    public function cambiarDatos(
        Presupuesto $presupuesto,
        ?Expediente $expediente,
        Convenio $convenio,
        string $titulo,
        ?Encuentro $encuentro = null,
        ?PlantillaPresupuesto $plantilla = null,
        ?string $notas = null,
        ?string $aNombreDe = null,
        ?string $telefono = null,
    ): Presupuesto {
        if ($presupuesto->estado !== EstadoPresupuesto::Borrador) {
            throw PresupuestoException::yaNoSeToca($presupuesto->etiquetaDelEstado());
        }

        $aQuien = $this->aQuien($expediente, $aNombreDe, $telefono);

        /*
         * El ingreso tiene que ser de ESTE paciente: el selector lo
         * filtra, pero un ingreso de otro expediente que quedó elegido
         * antes de cambiar el paciente se descarta acá.
         */
        $ingreso = $expediente instanceof Expediente
            && $encuentro instanceof Encuentro
            && $encuentro->expediente_id === $expediente->id
                ? $encuentro->id
                : null;

        $presupuesto->update([
            ...$aQuien,
            'convenio_id'  => $convenio->id,
            'encuentro_id' => $ingreso,
            'plantilla_id' => $plantilla?->id,
            'titulo'       => TextoCanonico::mayusculas($titulo) ?? $titulo,
            'notas'        => TextoCanonico::parrafoEnMayusculas($notas),
        ]);

        return $presupuesto->refresh();
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * VIGENTE, ENVIADO, ANULADO (Mauricio, 3-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Enviado es una marca —cuándo y quién se la entregó— sobre la
     * cotización que sigue vigente: se sigue corrigiendo y se puede
     * agregar a la cuenta igual. Volver a vigente borra la marca. Anular
     * es otra cosa y no tiene vuelta (`AnularPresupuestoAction`).
     */
    public function marcarEnviado(Presupuesto $presupuesto, ?int $quien, CarbonInterface $cuando): Presupuesto
    {
        if ($presupuesto->estado !== EstadoPresupuesto::Borrador) {
            throw PresupuestoException::soloSeMarcaLoVigente($presupuesto->etiquetaDelEstado());
        }

        $presupuesto->update([
            'enviado_en'  => $cuando,
            'enviado_por' => $quien,
        ]);

        return $presupuesto->refresh();
    }

    public function volverAVigente(Presupuesto $presupuesto): Presupuesto
    {
        if ($presupuesto->estado !== EstadoPresupuesto::Borrador) {
            throw PresupuestoException::soloSeMarcaLoVigente($presupuesto->etiquetaDelEstado());
        }

        $presupuesto->update([
            'enviado_en'  => null,
            'enviado_por' => null,
        ]);

        return $presupuesto->refresh();
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * LA EDAD DE QUIEN NO ESTÁ REGISTRADO (Mauricio, 21-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * «¿Y si es de la tercera edad?» se pregunta con la cotización ya
     * armada: un clic y el papel sale con su descuento de ley. No toca
     * ningún renglón —siguen en precio de lista—; cambia lo que la
     * cotización adelanta (`ProyectorDeLaCotizacion`).
     *
     * Con un paciente que tiene fecha de nacimiento no se elige: se lee,
     * y es la misma que va a usar la cuenta.
     */
    public function cambiarEdad(Presupuesto $presupuesto, RangoEdad $rango): Presupuesto
    {
        if ($presupuesto->estado !== EstadoPresupuesto::Borrador) {
            throw PresupuestoException::yaNoSeToca($presupuesto->etiquetaDelEstado());
        }

        if ($presupuesto->laEdadSaleDelPaciente(now())) {
            throw PresupuestoException::laEdadEsDelPaciente();
        }

        $presupuesto->update(['rango_edad' => $rango]);

        return $presupuesto->refresh();
    }

    /**
     * A nombre de quién: el paciente registrado, o el nombre escrito a
     * mano con su teléfono. Nunca los dos y nunca ninguno.
     *
     * @return array{expediente_id: int|null, persona_id: int|null, a_nombre_de: string|null, telefono: string|null}
     */
    private function aQuien(?Expediente $expediente, ?string $aNombreDe, ?string $telefono): array
    {
        if ($expediente instanceof Expediente) {
            return [
                'expediente_id' => $expediente->id,
                'persona_id'    => $expediente->persona_id,
                'a_nombre_de'   => null,
                'telefono'      => null,
            ];
        }

        $nombre = TextoCanonico::mayusculas($aNombreDe);

        if ($nombre === null || mb_strlen($nombre) < 3) {
            throw PresupuestoException::faltaANombreDeQuien();
        }

        $numero = TextoCanonico::limpio($telefono);

        return [
            'expediente_id' => null,
            'persona_id'    => null,
            'a_nombre_de'   => mb_substr($nombre, 0, 150),
            'telefono'      => $numero === null ? null : mb_substr($numero, 0, 30),
        ];
    }

    /**
     * Cuántos días vale el papel: los de la plantilla, o los de la
     * configuración del hospital.
     */
    private function diasDeVigencia(?PlantillaPresupuesto $plantilla): int
    {
        $dias = $plantilla?->dias_vigencia;

        if (is_int($dias) && $dias > 0) {
            return $dias;
        }

        $porDefecto = config('sihla.presupuesto.dias_vigencia_por_defecto');

        return is_int($porDefecto) && $porDefecto > 0 ? $porDefecto : 15;
    }

    /**
     * Una línea cotizada contra el tarifario.
     *
     * ⚠️ Si el ítem no tiene precio para ese convenio, la línea NO se
     * salta: entra con precio cero, marcada como manual y con la nota a
     * la vista. Un presupuesto al que le falta un renglón en silencio es
     * peor que uno que dice «esto hay que llenarlo»: el primero se
     * imprime y se firma sin que nadie note el hueco.
     *
     * @param numeric-string $cantidad
     */
    public function agregarDelCatalogo(
        Presupuesto $presupuesto,
        Item $item,
        string $cantidad,
        CarbonInterface $fecha,
        int $orden = 0,
        bool $opcional = false,
        ?string $nota = null,
        ?ItemPresentacion $presentacion = null,
    ): PresupuestoLinea {
        $convenio = $presupuesto->convenio;
        $sede = $presupuesto->sede;

        if (! $this->precios->hayPrecio($item, $convenio, $fecha, $sede, $presentacion)) {
            return $this->agregarLineaManual(
                presupuesto: $presupuesto,
                texto: $item->nombre,
                cantidad: $cantidad,
                precioUnitario: '0.0000',
                item: $item,
                orden: $orden,
                opcional: $opcional,
                nota: $nota ?? 'SIN PRECIO EN EL TARIFARIO — hay que ponerlo a mano',
            );
        }

        $precio = $this->precios->para($item, $convenio, $fecha, $sede, $presentacion);

        $bruto = $precio->precio->cantidad()->por($cantidad);

        /*
         * ─────────────────────────────────────────────────────────────
         * 🔴 EL PRESUPUESTO COTIZA EN BRUTO. LA LEY SE APLICA UNA VEZ,
         * EN LA CUENTA.
         * ─────────────────────────────────────────────────────────────
         *
         * Antes cada renglón restaba acá el descuento del Art. 30, y
         * después el cargo del paquete se lo volvía a aplicar sobre el
         * total YA neto: a un paciente de 65 años, un presupuesto de
         * L 40,000 terminaba cobrándose L 23,400. El hospital regalaba
         * casi ocho mil sin que nadie lo decidiera.
         *
         * Ahora el descuento vive donde está el dinero de verdad —el
         * cargo—, se calcula una sola vez y con la categoría del renglón
         * que se factura, y sale IMPRESO en la factura, que es donde el
         * adulto mayor puede verificar que se lo dieron.
         *
         * ⚠️ Consecuencia visible: el papel del presupuesto muestra el
         * precio de lista. Para un paciente de 60+ la cuenta va a salir
         * MENOR que el presupuesto — nunca mayor, que es el lado seguro
         * del error. Falta agregarle al papel una línea informativa que
         * lo anticipe.
         */
        $descuento = Decimal::cero();

        return $this->escribirLinea(
            presupuesto: $presupuesto,
            item: $item,
            origen: OrigenLineaPresupuesto::Catalogo,
            texto: $presentacion instanceof ItemPresentacion
                ? $item->nombre.' — '.$presentacion->envase()
                : $item->nombre,
            cantidad: $cantidad,
            precioUnitario: $precio->precio->cantidad()->paraBase(4),
            bruto: $bruto,
            descuento: $descuento,
            orden: $orden,
            opcional: $opcional,
            nota: $nota,
            tarifarioId: $precio->fila?->id,
            origenPrecio: $precio->origen->value,
            /*
             * La categoría SÍ se guarda: dice bajo qué numeral del Art.
             * 30 cae este renglón, y es lo que explica el descuento que
             * después aparece en la factura. La fracción queda en cero
             * porque acá no se aplica ninguna.
             */
            categoriaLegal: $item->categoria_legal_descuento->value,
            fraccionLegal: null,
            presentacionId: $presentacion?->id,
        );
    }

    /**
     * Una línea con precio escrito a mano: el honorario del cirujano, que
     * cambia por médico, o algo que no está en el catálogo.
     *
     * @param numeric-string $cantidad
     * @param numeric-string $precioUnitario
     */
    public function agregarLineaManual(
        Presupuesto $presupuesto,
        string $texto,
        string $cantidad,
        string $precioUnitario,
        ?Item $item = null,
        int $orden = 0,
        bool $opcional = false,
        ?string $nota = null,
    ): PresupuestoLinea {
        $bruto = Decimal::de($precioUnitario)->por($cantidad);

        return $this->escribirLinea(
            presupuesto: $presupuesto,
            item: $item,
            origen: OrigenLineaPresupuesto::Manual,
            texto: $texto,
            cantidad: $cantidad,
            precioUnitario: $precioUnitario,
            bruto: $bruto,
            descuento: Decimal::cero(),
            orden: $orden,
            opcional: $opcional,
            nota: $nota,
        );
    }

    /**
     * El colchón, como línea visible.
     *
     * ⚠️ NUNCA lleva ítem —un CHECK de la base lo verifica— y nunca lleva
     * ISV: no es la venta de nada, es margen de error de la estimación.
     *
     * El nombre lo pone quien cotiza (Mauricio, 12-oct-2026): a la familia
     * se le explica distinto según el caso —IMPREVISTOS, MARGEN POR
     * COMPLICACIONES—. Vacío, sale con el de siempre.
     *
     * @param numeric-string $monto
     */
    public function agregarHolgura(
        Presupuesto $presupuesto,
        string $monto,
        int $orden = 9999,
        ?string $texto = null,
    ): PresupuestoLinea {
        return $this->escribirLinea(
            presupuesto: $presupuesto,
            item: null,
            origen: OrigenLineaPresupuesto::Holgura,
            texto: self::nombreValido($texto) ?? self::HOLGURA_POR_DEFECTO,
            cantidad: '1.0000',
            precioUnitario: $monto,
            bruto: Decimal::de($monto),
            descuento: Decimal::cero(),
            orden: $orden,
            forzarExento: true,
        );
    }

    /**
     * El nombre de un renglón escrito por una persona, listo para el
     * papel: MAYÚSCULAS, sin espacios de sobra y dentro de lo que cabe en
     * la columna (200). Nulo si no queda nada que valga: un CHECK de la
     * base exige al menos dos letras.
     */
    private static function nombreValido(?string $texto): ?string
    {
        $nombre = TextoCanonico::mayusculas($texto);

        if ($nombre === null || mb_strlen($nombre) < 2) {
            return null;
        }

        return rtrim(mb_substr($nombre, 0, 200));
    }

    /**
     * Cambia la cantidad —o el precio, si la línea es manual— de un
     * renglón que ya existe.
     *
     * 🔴 NO vuelve a consultar el tarifario. La línea ya congeló su
     * precio cuando se cotizó, y volver a resolverlo acá haría que
     * corregir un «3» por un «4» le cambiara el precio a la familia por
     * debajo, porque el tarifario pudo moverse en el medio.
     *
     * ⚠️ Un trigger de la base rechaza esto si el presupuesto ya no está
     * en borrador.
     *
     * El nombre solo cambia en los renglones que escribió una persona
     * —la holgura y lo agregado a mano sin ítem—
     * (`PresupuestoLinea::seLePuedeCambiarElNombre()`). En uno del
     * catálogo se ignora.
     *
     * 🔴 Dos precios que no se tocan acá, aunque llegue uno:
     *
     *   · el de medicamentos y materiales, que es el de lista
     *     (`PresupuestoLinea::precioEsDeLista()`, Mauricio 12-oct-2026);
     *   · el de la holgura que completa el monto acordado, que se calcula
     *     sola en `recalcular()` — tocarla a mano sería pelearse con ella.
     *
     * La pantalla ya no ofrece esos campos; esto es lo que protege si
     * alguien llama a la acción igual.
     *
     * @param numeric-string $cantidad
     * @param numeric-string|null $precioUnitario
     */
    public function ajustarLinea(
        PresupuestoLinea $linea,
        string $cantidad,
        ?string $precioUnitario = null,
        ?string $texto = null,
    ): PresupuestoLinea {
        $linea->loadMissing('item');

        $cambiaElPrecio = $precioUnitario !== null
            && ! Decimal::de($precioUnitario)->igualA($linea->precio_unitario);

        if ($cambiaElPrecio && $linea->precioEsDeLista()) {
            throw PresupuestoException::precioDeLista($linea->texto);
        }

        if ($linea->completa_el_monto && ($cambiaElPrecio || ! Decimal::de($cantidad)->igualA($linea->cantidad))) {
            throw PresupuestoException::elComplementoSeCalculaSolo();
        }

        $precio = $precioUnitario ?? $linea->precio_unitario;

        /*
         * 🔴 PISAR EL PRECIO DE UNA LÍNEA DE CATÁLOGO LA VUELVE «MANUAL».
         *
         * El honorario del cirujano cambia por médico y hay que poder
         * corregirlo — un presupuesto no es documento fiscal—. Pero el
         * número deja de venir del tarifario, y si la línea siguiera
         * diciendo «precio del tarifario» el reporte de presupuestado
         * contra real le echaría la culpa a la cotización cuando la
         * diferencia la puso una persona.
         *
         * Conserva el `item_id`: sigue siendo el mismo ítem, con precio
         * acordado.
         */
        $origen = $linea->origen === OrigenLineaPresupuesto::Catalogo && $cambiaElPrecio
            ? OrigenLineaPresupuesto::Manual
            : $linea->origen;

        $bruto = Decimal::de($precio)->por($cantidad);
        $brutoRedondeado = Decimal::de($bruto->redondeado(2));

        $descuento = Decimal::de(
            $brutoRedondeado->por($linea->descuento_legal_fraccion)->redondeado(2)
        );

        $subtotal = $brutoRedondeado->restar($descuento);
        $tasa = Decimal::de($linea->tasa_isv);
        $isv = Decimal::de($subtotal->por($tasa)->redondeado(2));
        $grava = ! $tasa->esCero();

        $linea->update([
            'texto' => $linea->seLePuedeCambiarElNombre()
                ? self::nombreValido($texto) ?? $linea->texto
                : $linea->texto,
            'cantidad'        => $cantidad,
            'precio_unitario' => $precio,
            'origen'          => $origen,
            'bruto'           => $brutoRedondeado->redondeado(2),
            'descuento'       => $descuento->redondeado(2),
            'subtotal'        => $subtotal->redondeado(2),
            'base_exenta'     => $grava ? '0.00' : $subtotal->redondeado(2),
            'base_gravada'    => $grava ? $subtotal->redondeado(2) : '0.00',
            'isv'             => $isv->redondeado(2),
            'total'           => $subtotal->sumar($isv)->redondeado(2),
        ]);

        $this->recalcular($linea->presupuesto);

        return $linea->refresh();
    }

    /**
     * Quita un renglón del presupuesto.
     *
     * Se borra y ya: mientras está en borrador, el papel no lo vio nadie
     * y una línea tachada solo ensucia. Lo que sí queda registrado es el
     * cambio DESPUÉS de emitir, y eso pasa por una revisión.
     */
    public function quitarLinea(PresupuestoLinea $linea): Presupuesto
    {
        $presupuesto = $linea->presupuesto;

        $linea->delete();

        return $this->recalcular($presupuesto);
    }

    /**
     * Suma las líneas y escribe los totales del encabezado.
     *
     * Las líneas OPCIONALES sí suman: el presupuesto tiene que decir el
     * techo, no el piso. Cotizar sin lo opcional es la forma más común de
     * quedar corto.
     *
     * Antes de sumar, la holgura que completa el monto acordado se ajusta
     * a lo que falte (`completarElMonto()`). Todo lo que toca un renglón
     * termina acá, y por eso alcanza con hacerlo en un solo lugar: se
     * agrega un renglón, la holgura se achica; se quita, crece.
     */
    public function recalcular(Presupuesto $presupuesto): Presupuesto
    {
        return DB::transaction(function () use ($presupuesto): Presupuesto {
            $this->completarElMonto($presupuesto);

            return $this->sumarTotales($presupuesto);
        });
    }

    /**
     * Fija cuánto se le cobra a la familia y deja que la holgura complete
     * la diferencia (Mauricio, 12-oct-2026).
     *
     * Lo que contó el doctor: los renglones suman L 645, a la familia se
     * le cobran L 1,000, y el resto va en holgura o agregando más cosas
     * hasta llegar. Con el monto fijado, eso lo hace el sistema: la
     * holgura que completa vale siempre «monto − lo demás».
     *
     * Si ya había una holgura —la que pone la plantilla—, ESA pasa a ser
     * la que completa, con su nombre: dos holguras en el papel serían dos
     * maneras de decir lo mismo. Si no había, se crea con `$nombre`.
     *
     * ⚠️ Si los renglones se pasan del monto, NO se recorta nada: la
     * holgura se va, el total queda en lo que suman, y la pantalla avisa
     * cuánto se pasa. Bajar precios para cuadrar es decisión de alguien.
     *
     * @param numeric-string|null $monto nulo o cero = sin monto acordado
     */
    public function acordarMonto(Presupuesto $presupuesto, ?string $monto, ?string $nombre = null): Presupuesto
    {
        if (! $presupuesto->estado->esEditable()) {
            throw PresupuestoException::yaNoSeToca($presupuesto->estado->etiqueta());
        }

        return DB::transaction(function () use ($presupuesto, $monto, $nombre): Presupuesto {
            $acordado = $monto !== null && Decimal::de($monto)->mayorQue('0')
                ? Decimal::de($monto)->redondeado(2)
                : null;

            $presupuesto->update(['monto_acordado' => $acordado]);

            if ($acordado !== null) {
                $this->adoptarLaHolguraQueYaHabia($presupuesto, $nombre);
            }

            $this->completarElMonto($presupuesto, $nombre);

            return $this->sumarTotales($presupuesto);
        });
    }

    /**
     * La holgura que ya estaba pasa a ser la que completa, y si llegó un
     * nombre, se lo lleva.
     */
    private function adoptarLaHolguraQueYaHabia(Presupuesto $presupuesto, ?string $nombre): void
    {
        $complemento = $presupuesto->complemento();

        if (! $complemento instanceof PresupuestoLinea) {
            $complemento = $presupuesto->detalle()
                ->where('origen', OrigenLineaPresupuesto::Holgura->value)
                ->reorder()
                ->orderByDesc('orden')
                ->first();

            if (! $complemento instanceof PresupuestoLinea) {
                return;
            }

            $complemento->update([
                'completa_el_monto' => true,
                'orden'             => self::ORDEN_DEL_COMPLEMENTO,
            ]);
        }

        $nombreValido = self::nombreValido($nombre);

        if ($nombreValido !== null) {
            $complemento->update(['texto' => $nombreValido]);
        }
    }

    /**
     * Ajusta la holgura que completa el monto acordado a lo que falte.
     *
     *   · sin monto acordado, la que completaba se queda como una holgura
     *     más, con el monto que tenía: quitar el acuerdo no debe mover el
     *     total a escondidas. Si sobra, se quita como cualquier renglón;
     *   · si falta, la holgura vale lo que falta —se crea si no estaba—;
     *   · si no falta nada o los renglones se pasan, se va.
     *
     * Es exenta y sin ítem, como toda holgura: no es la venta de nada.
     */
    private function completarElMonto(Presupuesto $presupuesto, ?string $nombre = null): void
    {
        $complemento = $presupuesto->complemento();

        if ($presupuesto->monto_acordado === null) {
            $complemento?->update(['completa_el_monto' => false]);

            return;
        }

        $loDemas = Decimal::cero();

        foreach ($presupuesto->detalle()->where('completa_el_monto', false)->pluck('total') as $total) {
            $loDemas = $loDemas->sumar(is_numeric($total) ? (string) $total : '0');
        }

        $falta = Decimal::de($presupuesto->monto_acordado)->restar($loDemas);

        if (! $falta->mayorQue('0')) {
            $complemento?->delete();

            return;
        }

        $monto = $falta->redondeado(2);

        if (! $complemento instanceof PresupuestoLinea) {
            $this->agregarHolgura(
                presupuesto: $presupuesto,
                monto: $monto,
                orden: self::ORDEN_DEL_COMPLEMENTO,
                texto: $nombre,
            )->update(['completa_el_monto' => true]);

            return;
        }

        if (Decimal::de($complemento->total)->igualA($monto)) {
            return;
        }

        $complemento->update([
            'cantidad'        => '1.0000',
            'precio_unitario' => $monto,
            'bruto'           => $monto,
            'descuento'       => '0.00',
            'subtotal'        => $monto,
            'base_exenta'     => $monto,
            'base_gravada'    => '0.00',
            'isv'             => '0.00',
            'total'           => $monto,
        ]);
    }

    /**
     * Suma las líneas y escribe los totales del encabezado.
     */
    private function sumarTotales(Presupuesto $presupuesto): Presupuesto
    {
        $bruto = Decimal::cero();
        $descuento = Decimal::cero();
        $exento = Decimal::cero();
        $gravado = Decimal::cero();
        $isv = Decimal::cero();
        $total = Decimal::cero();
        $lineas = 0;

        foreach ($presupuesto->detalle()->get() as $linea) {
            $bruto = $bruto->sumar($linea->bruto);
            $descuento = $descuento->sumar($linea->descuento);
            $exento = $exento->sumar($linea->base_exenta);
            $gravado = $gravado->sumar($linea->base_gravada);
            $isv = $isv->sumar($linea->isv);
            $total = $total->sumar($linea->total);
            $lineas++;
        }

        $presupuesto->update([
            'total_bruto'     => $bruto->redondeado(2),
            'total_descuento' => $descuento->redondeado(2),
            'total_exento'    => $exento->redondeado(2),
            'total_gravado'   => $gravado->redondeado(2),
            'total_isv'       => $isv->redondeado(2),
            'total'           => $total->redondeado(2),
            'lineas'          => $lineas,
        ]);

        return $presupuesto->refresh();
    }

    /**
     * Lo emite: a partir de acá las líneas quedan de piedra —lo verifica
     * un trigger— y el papel tiene fecha de vencimiento.
     */
    public function emitir(Presupuesto $presupuesto, CarbonInterface $ahora): Presupuesto
    {
        $this->recalcular($presupuesto);

        $dias = $this->diasDeVigencia($presupuesto->plantilla);

        $presupuesto->update([
            'estado'     => EstadoPresupuesto::Agregado,
            'emitido_en' => $ahora,
            'vence_el'   => $ahora->copy()->addDays($dias)->toDateString(),
        ]);

        return $presupuesto->refresh();
    }

    /**
     * @param numeric-string $cantidad
     * @param numeric-string $precioUnitario
     */
    private function escribirLinea(
        Presupuesto $presupuesto,
        ?Item $item,
        OrigenLineaPresupuesto $origen,
        string $texto,
        string $cantidad,
        string $precioUnitario,
        Decimal $bruto,
        Decimal $descuento,
        int $orden = 0,
        bool $opcional = false,
        ?string $nota = null,
        ?int $tarifarioId = null,
        ?string $origenPrecio = null,
        ?string $categoriaLegal = null,
        ?Decimal $fraccionLegal = null,
        bool $forzarExento = false,
        ?int $presentacionId = null,
    ): PresupuestoLinea {
        $brutoRedondeado = Decimal::de($bruto->redondeado(2));
        $descuentoRedondeado = Decimal::de($descuento->redondeado(2));
        $subtotal = $brutoRedondeado->restar($descuentoRedondeado);

        $regimen = $item?->regimen_isv;
        $grava = ! $forzarExento && $regimen !== null && $regimen->esGravado();
        $tasa = $grava ? Decimal::de($regimen->tasaComoTexto()) : Decimal::cero();

        $isv = Decimal::de($subtotal->por($tasa)->redondeado(2));

        return PresupuestoLinea::create([
            'presupuesto_id'           => $presupuesto->id,
            'orden'                    => $orden,
            'item_id'                  => $origen === OrigenLineaPresupuesto::Holgura ? null : $item?->id,
            'presentacion_id'          => $presentacionId,
            'origen'                   => $origen,
            'texto'                    => $texto,
            'cantidad'                 => $cantidad,
            'unidad_id'                => $item?->unidad_dispensacion_id,
            'precio_unitario'          => $precioUnitario,
            'tarifario_id'             => $tarifarioId,
            'origen_precio'            => $origenPrecio,
            'categoria_legal'          => $categoriaLegal,
            'descuento_legal_fraccion' => ($fraccionLegal ?? Decimal::cero())->paraBase(4),
            'descuento'                => $descuentoRedondeado->redondeado(2),
            'regimen_isv'              => $grava && $regimen !== null ? $regimen : RegimenIsv::Exento,
            'tasa_isv'                 => $tasa->paraBase(4),
            'bruto'                    => $brutoRedondeado->redondeado(2),
            'subtotal'                 => $subtotal->redondeado(2),
            'base_exenta'              => $grava ? '0.00' : $subtotal->redondeado(2),
            'base_gravada'             => $grava ? $subtotal->redondeado(2) : '0.00',
            'isv'                      => $isv->redondeado(2),
            'total'                    => $subtotal->sumar($isv)->redondeado(2),
            'opcional'                 => $opcional,
            'nota'                     => $nota,
        ]);
    }
}
