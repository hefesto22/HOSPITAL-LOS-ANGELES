<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\MotivoDeAjuste;
use App\Domain\Enums\TipoDeAjuste;
use App\Domain\Exceptions\AjusteException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LineaAjustada;
use App\Models\Ajuste;
use App\Models\AjusteLinea;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\Lote;
use App\Models\User;
use App\Support\UsuarioAutenticado;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Support\Facades\Auth;

/**
 * ─────────────────────────────────────────────────────────────────────
 * DESHACER UNA BAJA MAL REGISTRADA (21-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: «que tenga registro, ya que puede bajar 2 y quizás solo era
 * uno, o se equivocó de producto». La baja no se borra ni se edita: el
 * kardex es append-only (§9.0.3). Se deshace con un movimiento de vuelta
 * —un ajuste de corrección, «Error de registro»— que dice a cuál baja
 * corrige y por qué. En el historial quedan las dos: lo que se bajó, y
 * quién lo devolvió y cuándo.
 *
 *   · Una baja se deshace una sola vez, toda o una parte (bajó 2, era 1:
 *     se devuelve 1).
 *   · La deshace quien la hizo, el mismo día; o dirección, cuando sea.
 *     Si no, deshacer sería otra puerta para sumar existencia sin papel.
 *   · Solo bajas: no una diferencia de conteo (esa la corrige otro
 *     conteo) ni una carga inicial.
 */
final class DeshacedorDeBaja
{
    /** Cómo empieza la referencia de la corrección: «DESHACE LA BAJA #15». */
    public const REFERENCIA = 'DESHACE LA BAJA #';

    /** Las bajas que se pueden deshacer. */
    private const TIPOS = [
        TipoDeAjuste::Merma,
        TipoDeAjuste::Vencimiento,
        TipoDeAjuste::Correccion,
        TipoDeAjuste::ConsumoDelTurno,
    ];

    public function __construct(
        private readonly RegistradorDeAjuste $ajustes,
    ) {}

    /**
     * @throws AjusteException
     */
    public function deshacer(AjusteLinea $linea, Decimal $cantidad, string $porQue, ?string $clave = null): Ajuste
    {
        $porQue = trim($porQue);

        if (mb_strlen($porQue) < 10) {
            throw AjusteException::faltaElMotivo();
        }

        $baja = Ajuste::query()->findOrFail($linea->ajuste_id);
        $bajado = Decimal::de($linea->cantidad)->por('-1');

        if (! self::esUnaBaja($baja, $linea)) {
            throw AjusteException::noSeDeshace();
        }

        if (self::yaSeDeshizo($linea)) {
            throw AjusteException::yaSeDeshizo();
        }

        if (! self::puedeDeshacerla($baja)) {
            throw AjusteException::soloQuienLaHizo();
        }

        if ($cantidad->esCero() || $cantidad->esNegativo() || $cantidad->mayorQue($bajado)) {
            throw AjusteException::deshacerMasDeLoBajado($bajado->redondeado(2));
        }

        $item = Item::query()->findOrFail($linea->item_id);
        $almacen = Almacen::query()->deTodasLasSedes()->findOrFail($baja->almacen_id);
        $lote = $linea->lote_id === null ? null : Lote::query()->find($linea->lote_id);

        return $this->ajustes->registrar(
            almacen: $almacen,
            tipo: TipoDeAjuste::Correccion,
            lineas: [new LineaAjustada(
                item: $item,
                lote: $lote,
                motivo: MotivoDeAjuste::ErrorDeRegistro,
                cantidad: $cantidad,
                esEntrada: true,
                texto: mb_strtoupper('DESHACE LA BAJA DEL '.$baja->ocurrido_en->format('d/m/Y H:i').' · '.$porQue),
            )],
            motivo: mb_strtoupper('CORRIGE UNA BAJA MAL REGISTRADA · '.$porQue),
            referencia: self::referencia($linea),
            notas: mb_strtoupper($porQue),
            claveIdempotencia: $clave,
        );
    }

    /**
     * ¿Se dibuja «Deshacer» en esta línea? Lo mismo que se exige al
     * guardar, para no ofrecer un botón que después dice que no.
     */
    public static function sePuedeDeshacer(Ajuste $baja, AjusteLinea $linea): bool
    {
        return self::esUnaBaja($baja, $linea)
            && ! self::yaSeDeshizo($linea)
            && self::puedeDeshacerla($baja);
    }

    /**
     * Lo que se escribe en la corrección para saber a cuál deshace.
     */
    public static function referencia(AjusteLinea $linea): string
    {
        return self::REFERENCIA.$linea->id;
    }

    private static function esUnaBaja(Ajuste $baja, AjusteLinea $linea): bool
    {
        return in_array($baja->tipo, self::TIPOS, true)
            && Decimal::de($linea->cantidad)->esNegativo()
            && $baja->conteo_id === null;
    }

    private static function yaSeDeshizo(AjusteLinea $linea): bool
    {
        return Ajuste::query()->where('referencia', self::referencia($linea))->exists();
    }

    private static function puedeDeshacerla(Ajuste $baja): bool
    {
        $usuario = Auth::user();

        if (! $usuario instanceof User) {
            return false;
        }

        if ($usuario->hasAnyRole([...RegistradorDeAjuste::rolesQueAutorizan(), Utils::getSuperAdminName()])) {
            return true;
        }

        return $baja->created_by !== null
            && $baja->created_by === UsuarioAutenticado::id()
            && $baja->fecha_operacion->toDateString() === now()->toDateString();
    }
}
