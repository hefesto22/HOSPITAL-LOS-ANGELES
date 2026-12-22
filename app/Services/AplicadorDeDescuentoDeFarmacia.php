<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\EstadoCargo;
use App\Domain\Enums\RangoEdad;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Models\Cargo;
use App\Models\Cuenta;
use App\Models\Item;
use App\Models\Presupuesto;
use Illuminate\Database\Eloquent\Collection as ColeccionDeModelos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * El descuento del hospital en lo que sale de farmacia.
 *
 * Vivía en `CuentasAbiertas`; salió de ahí el 22-dic-2026 para que el
 * borrador de factura (ADR-0010) rebaje con la MISMA regla que la cuenta
 * abierta (Mauricio: «la edición todo se maneja tal cual una cuenta
 * abierta»). El de servicios y honorarios es `AplicadorDeDescuentoDeLaCuenta`.
 */
final class AplicadorDeDescuentoDeFarmacia
{
    public function __construct(
        private readonly PoliticaDeDescuentoComercial $politica,
        private readonly AnuladorDeCargo $anulador,
        private readonly RegistradorDeCargo $registrador,
    ) {}

    /**
     * Los renglones a los que les falta —o les sobra— la rebaja.
     *
     * Solo lo de farmacia, solo lo que todavía se puede anular, y
     * solo lo que NO tiene ya el descuento que corresponde. Sin esa
     * última condición, cada vez que alguien saliera del campo se
     * anularía y recargaría la cuenta entera para dejarla igual.
     *
     * ─────────────────────────────────────────────────────────────
     * 🔴 LO ENTREGADO DENTRO DEL PAQUETE NO SE REHACE ACÁ
     * ─────────────────────────────────────────────────────────────
     *
     * Un medicamento presupuestado también es de farmacia, así que
     * caía en este barrido — y volvía a nacer SIN `presupuesto_id`,
     * sin `presupuesto_linea_id` y sin `IncluidoEnTarifa`. O sea:
     * convertido en un cargo cobrable normal. Poner un descuento
     * terminaba COBRÁNDOLE al paciente los medicamentos que ya
     * estaban adentro del paquete, y de paso borraba los checks del
     * desglose, que se cuentan por esas mismas columnas.
     *
     * Su rebaja no vive en esa línea: vive en el renglón del
     * paquete, y la pone al día su agregador (`paquetesDe()`).
     *
     * @return ColeccionDeModelos<int, Cargo>
     */
    public function porRehacer(Cuenta $cuenta): ColeccionDeModelos
    {
        $fraccion = self::fraccionDe($cuenta);

        return $this->lineasDe($cuenta)
            ->filter(fn (Cargo $cargo): bool => ! self::yaLoLleva($cargo, $fraccion));
    }

    /**
     * ¿Queda algo a lo que alcance? Lo de farmacia que se puede rehacer, y
     * el paquete: su renglón lleva la rebaja de los medicamentos de adentro.
     */
    public function alcanzaAAlgo(Cuenta $cuenta): bool
    {
        return $this->paquetesDe($cuenta)->isNotEmpty() || $this->lineasDe($cuenta)->isNotEmpty();
    }

    /**
     * Anula y vuelve a cargar esas líneas con el descuento de la cuenta.
     *
     * Todo va en UNA transacción. A mitad de camino —seis líneas rehechas
     * y cuatro sin rehacer— la cuenta cobraría dos precios distintos por
     * el mismo medicamento, en la misma factura, el mismo día.
     *
     * @param ColeccionDeModelos<int, Cargo> $lineas las de `porRehacer()`
     * @param bool $conSuFecha con la fecha en que se le dio y no la de hoy: al corregir una factura
     */
    public function rehacer(Cuenta $cuenta, ColeccionDeModelos $lineas, bool $conSuFecha = false): void
    {
        $fraccion = self::fraccionDe($cuenta);
        $motivo = $cuenta->motivo_descuento_hospital;

        DB::transaction(function () use ($lineas, $cuenta, $fraccion, $motivo, $conSuFecha): void {
            foreach ($lineas as $cargo) {
                $item = $cargo->item;

                if (! $item instanceof Item) {
                    continue;
                }

                $cantidad = Decimal::de($cargo->cantidad);
                $almacen = $cargo->almacen;

                $this->anulador->anular(
                    $cargo,
                    'Se rehace con el descuento del hospital de la cuenta '.$cuenta->numero,
                );

                $this->registrador->registrar($cuenta, new LineaDeCargo(
                    item: $item,
                    cantidad: $cantidad,
                    claveIdempotencia: (string) Str::uuid(),
                    almacen: $almacen,

                    /*
                     * ─────────────────────────────────────────────
                     * 🔴 SE REHACE IGUAL: MISMO LOTE, MISMO ENVASE
                     * ─────────────────────────────────────────────
                     *
                     * Lo único que cambia es la rebaja. Sin el
                     * envase, el blíster volvía a nacer como diez
                     * tabletas sueltas —L 40.50 en vez de L 38.50—
                     * porque el precio sale de la forma en que se
                     * vende (11-oct-2026, se vio en pantalla).
                     *
                     * Y el lote es el que el paciente se llevó: la
                     * anulación lo devolvió a ese mismo lote, y
                     * dejarlo al FEFO podía asentar otro. Ante un
                     * retiro de mercado, la pregunta «a quién se le
                     * dio el lote X» tiene que seguir contestándose
                     * con la verdad (§9.F9).
                     */
                    lote: $cargo->lote_id === null ? null : $cargo->lote,
                    descuentoComercialPorcentaje: $fraccion,
                    motivoDescuento: $fraccion instanceof Decimal ? $motivo : null,
                    autorizadoPor: $fraccion instanceof Decimal ? $cuenta->descuento_hospital_por : null,
                    ocurridoEn: $conSuFecha ? $cargo->ocurrido_en : null,
                    presentacion: $cargo->presentacion,
                    envases: is_numeric($cargo->cantidad_presentacion)
                        ? Decimal::de($cargo->cantidad_presentacion)
                        : null,

                    /*
                     * Y con el precio que ya tenía: cambiarle el
                     * descuento no es volver a venderlo al precio
                     * de hoy (§8.5-5).
                     */
                    mismoPrecioQue: $cargo,
                ));
            }
        });
    }

    /**
     * Los paquetes presupuestados que hoy tienen renglón vivo en esta
     * cuenta.
     *
     * ⚠️ Solo los `pendiente`. Un paquete ya facturado no se rehace
     * anulando: eso es nota de crédito, y el bloque 7 todavía no existe.
     *
     * @return ColeccionDeModelos<int, Presupuesto>
     */
    public function paquetesDe(Cuenta $cuenta): ColeccionDeModelos
    {
        /** @var ColeccionDeModelos<int, Presupuesto> $paquetes */
        $paquetes = Presupuesto::query()
            ->whereIn('id', $cuenta->cargos()
                ->whereNotNull('presupuesto_id')
                ->whereNull('presupuesto_linea_id')
                ->where('estado', EstadoCargo::Pendiente->value)
                ->distinct()
                ->pluck('presupuesto_id'))
            ->get();

        return $paquetes;
    }

    /**
     * Cuánto puede rebajar el hospital a ESTE paciente, en fracción.
     *
     * Es la misma clase que usa `CalculadoraDeCargo`, a propósito: si la
     * pantalla tuviera su propia tabla de topes, el día que dirección
     * cambie uno quedarían dos verdades y la pantalla ofrecería algo que
     * el servicio rechaza.
     *
     * Mira la cuenta entera y no solo la edad: con un pagador que no
     * aplica el Art. 30 (PALIG, 9-oct-2026) el adulto mayor no recibe el
     * de ley, y el tope le suma lo que la ley no le dio — 35 % la tercera
     * edad, 40 % la cuarta —. Con el tope de su edad solo, quedaba por
     * debajo del 30 % que se le puede dar a un joven del mismo seguro.
     *
     * La categoría es la de medicamentos porque es lo único que esto
     * toca: solo cae en lo que sale de farmacia (`se_almacena`), y eso
     * nace con esa categoría.
     */
    public function tope(?Cuenta $cuenta): Decimal
    {
        if (! $cuenta instanceof Cuenta) {
            return $this->politica->topeDeLaCategoria(null, CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico, now());
        }

        return $this->politica->topeEnLaCuenta(
            $cuenta,
            CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico,
            now(),
        );
    }

    /**
     * Corto a propósito: el porqué está en el código y en el mensaje de
     * error, no debajo de un campo que alguien mira de reojo entre dos
     * pacientes. Acá solo va el número que necesita para decidir.
     */
    public function ayuda(?Cuenta $cuenta): string
    {
        $tope = $this->tope($cuenta);

        if ($tope->esCero()) {
            /*
             * Dos razones distintas para el mismo cero (2-dic-2026): el
             * paciente ya recibe el descuento de ley más alto, o el precio
             * de farmacia no cubre nada del de ley y no deja espacio.
             */
            return $this->politica->farmaciaSinEspacio(now())
                ? 'No aplica: los precios de farmacia ya son el precio real.'
                : 'No aplica: ya recibe el descuento de ley más alto.';
        }

        $caso = $cuenta instanceof Cuenta ? $cuenta->encuentro->persona->rangoDeEdadEn(now()) : null;

        if (! $caso instanceof RangoEdad || ! $caso->tieneDescuentoLegal() || ! $cuenta instanceof Cuenta) {
            return 'Hasta '.$tope->comoPorcentaje().'.';
        }

        return $cuenta->convenio->aplicaDescuentoLegal()
            ? 'Hasta '.$tope->comoPorcentaje().', además del de ley.'
            : 'Hasta '.$tope->comoPorcentaje().'. Este pagador no da el de ley: es todo su descuento.';
    }

    public static function fraccionDe(Cuenta $cuenta): ?Decimal
    {
        return $cuenta->descuento_hospital === null ? null : Decimal::de($cuenta->descuento_hospital);
    }

    /**
     * @return ColeccionDeModelos<int, Cargo>
     */
    private function lineasDe(Cuenta $cuenta): ColeccionDeModelos
    {
        return $cuenta->cargos()
            ->with(['item', 'almacen', 'lote', 'presentacion'])
            ->orderBy('id')
            ->get()
            ->filter(static fn (Cargo $cargo): bool => $cargo->admiteAnulacionDirecta()
                && $cargo->item?->se_almacena === true
                && $cargo->presupuesto_linea_id === null);
    }

    /**
     * ¿Esta línea ya tiene exactamente el descuento que le toca?
     *
     * Se compara en LEMPIRAS y no en fracciones, por la misma razón que
     * en `CalculadoraDeCargo`: el descuento vive redondeado al centavo, y
     * volver a dividirlo por el bruto devuelve un porcentaje que casi
     * nunca es idéntico al que se pidió.
     */
    private static function yaLoLleva(Cargo $cargo, ?Decimal $fraccion): bool
    {
        $objetivo = $fraccion instanceof Decimal
            ? Decimal::de($cargo->bruto)->por($fraccion)->redondeado(2)
            : '0.00';

        return Decimal::de($cargo->descuento_comercial)->igualA($objetivo);
    }
}
