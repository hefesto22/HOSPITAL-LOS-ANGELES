<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoTurnoDeCaja;
use App\Domain\Enums\TipoCorrelativo;
use App\Domain\Exceptions\CajaException;
use App\Domain\ValueObjects\Decimal;
use App\Models\Sede;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Support\NombresDeTurno;
use App\Support\TextoCanonico;
use BezhanSalleh\FilamentShield\Support\Utils as ShieldUtils;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Abre y cierra el turno de caja de una persona.
 *
 * ─────────────────────────────────────────────────────────────────────
 * EL ARQUEO ES LO QUE LE DA SENTIDO A TODO ESTO
 * ─────────────────────────────────────────────────────────────────────
 *
 * Abrir es declarar con cuánto se arranca. Cerrar es contar lo que hay y
 * compararlo con lo que tendría que haber:
 *
 *     esperado   = fondo inicial + efectivo recibido en el turno
 *     diferencia = contado − esperado
 *
 * Un turno que cierra sin contar no sirve para nada, y por eso la base
 * rechaza un cierre sin las cuatro columnas del arqueo.
 *
 * 🔴 EL ESPERADO SE CONGELA. Se calcula en el momento del cierre y se
 * guarda. Recalcularlo después haría que anular un recibo mañana cambie
 * el arqueo de anoche — y un arqueo que se mueve solo no responsabiliza
 * a nadie.
 *
 * ─────────────────────────────────────────────────────────────────────
 * EL TURNO ES DE LA GAVETA, NO DE QUIEN LO ABRIÓ (13-oct-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio: a veces la administración abre el turno A y lo cierra la
 * cajera del turno A, o al revés; y la administración puede abrir el A,
 * cerrarlo y abrir el B. Así que:
 *
 *   · Hay UN turno abierto por sede —una gaveta—, se llame como se llame.
 *   · Lo opera (cobra en él, factura con él, lo cierra) quien tiene ese
 *     turno asignado en su usuario y los roles de
 *     `sihla.caja.operan_cualquier_turno`. Ver `puedeOperar()`.
 *   · La cajera abre solo SU turno; la administración, cualquiera. Al
 *     abrir, el nombre ya viene: el suyo para la cajera, y para la
 *     administración el que sigue al último en el orden de
 *     `sihla.caja.turnos`. Ver `puedeAbrir()` y `elQueAbre()`.
 *
 * Lo que responsabiliza sigue escrito: `usuario_id` es quién abrió,
 * `cerrado_por` quién contó, y cada recibo dice quién lo cobró.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 ABRIRLO NO LO HACE TUYO (Mauricio, 31-oct-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Hasta el 31-oct el turno también lo operaba quien lo abrió, y la
 * cajera del turno A abría el C y lo cerraba ella: firmaba el arqueo de
 * una gaveta que no era la suya. Mauricio: cada cajera abre y cierra
 * solo su turno; el de otra lo cierran las de ese turno, la dirección o
 * el super administrador.
 *
 * Por eso quien abrió ya no cuenta para operar. La única excepción es el
 * hospital sin turnos configurados: ahí no hay a quién más asignárselo,
 * y el turno lo trabaja quien lo abrió.
 *
 * ─────────────────────────────────────────────────────────────────────
 * EL FIN DE SEMANA, CUALQUIERA (Mauricio, 5-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * «Los fines de semana cualquiera puede abrir o cerrar el turno, ya que a
 * veces solo está una persona… siguiendo el orden: si cerró el C, sigue
 * el A». El sábado y el domingo —`sihla.caja.dias_de_fin_de_semana`—
 * quien puede abrir caja abre el turno que SIGUE, no el que elija, y
 * cualquiera cobra en el que esté abierto y lo cierra. Entre semana
 * vuelve la regla del 31-oct. Ver `esFinDeSemana()`.
 */
final class AbridorDeTurnoDeCaja
{
    public function __construct(
        private readonly AsignadorDeCorrelativo $correlativos,
    ) {}

    /**
     * Abre la gaveta de la sede.
     *
     * Sin nombre, toma el que le toca a quien abre (`elQueAbre()`): el
     * suyo para la cajera, el que sigue para la administración. Nadie
     * teclea nada con el primer paciente enfrente.
     */
    public function abrir(
        User $usuario,
        Sede $sede,
        Decimal $fondoInicial,
        ?string $nombre = null,
    ): TurnoDeCaja {
        if ($fondoInicial->esNegativo()) {
            throw CajaException::elEfectivoContadoEsInvalido();
        }

        return DB::transaction(function () use ($usuario, $sede, $fondoInicial, $nombre): TurnoDeCaja {
            /*
             * ─────────────────────────────────────────────────────────
             * 🔴 LA FILA DE LA SEDE ES LA GAVETA
             * ─────────────────────────────────────────────────────────
             *
             * Dos personas que abren a la vez pasarían las dos la
             * pregunta de abajo y quedarían dos turnos abiertos sobre un
             * solo montón de billetes. Bloquear la sede las pone en fila:
             * la segunda espera, mira, y encuentra el turno de la
             * primera.
             *
             * ⚠️ Se verifica en el servicio y no con un índice único por
             * sede a propósito: el día que el hospital abra una segunda
             * ventanilla con su propia gaveta, esto es una condición que
             * se afloja; un índice sería una migración con datos vivos.
             */
            Sede::query()->whereKey($sede->id)->lockForUpdate()->first();

            $abierto = $this->abiertoEn($sede);

            if ($abierto instanceof TurnoDeCaja) {
                throw CajaException::laGavetaYaEstaAbierta(
                    $abierto->etiquetaCorta(),
                    /* `->` y no `?->`: el `??` ya atrapa el nulo solo. */
                    $abierto->usuario->name ?? 'Otra persona',
                    $abierto->abierto_en->format('H:i'),
                    $this->puedeOperar($usuario, $abierto),
                );
            }

            /*
             * El índice parcial `turnos_de_caja_uno_abierto_por_usuario`
             * sigue en pie: quien ya tiene un turno abierto en OTRA sede
             * no abre un segundo. La pregunta atrapa el caso normal con
             * un mensaje que se entiende; el índice, la carrera.
             */
            $propio = $this->abiertoPor($usuario);

            if ($propio instanceof TurnoDeCaja) {
                throw CajaException::yaTenesUnTurnoAbierto($propio->numero);
            }

            /*
             * 🔴 La cajera abre SU turno, no el que le parezca: abrir el
             * de otra es dejarle a otra persona una gaveta que no contó,
             * o quedarse con un arqueo que no es suyo. Se pregunta antes
             * de pedir el correlativo, para no gastar un número en un
             * turno que no se abre.
             */
            $nombre = TextoCanonico::mayusculas($nombre) ?? $this->elQueAbre($usuario, $sede);

            if (! $this->puedeAbrir($usuario, $nombre, $sede)) {
                throw CajaException::soloAbrisTuTurno($nombre, $usuario->turno);
            }

            $ahora = now();

            return TurnoDeCaja::query()->create([
                'sede_id'    => $sede->id,
                'numero'     => $this->correlativos->siguiente($sede, TipoCorrelativo::TurnoDeCaja),
                'nombre'     => $nombre,
                'usuario_id' => $usuario->id,
                'estado'     => EstadoTurnoDeCaja::Abierto->value,

                'fondo_inicial' => $fondoInicial->redondeado(2),
                'abierto_en'    => $ahora,

                /*
                 * ⚠️ La fecha de operación la pone PHP, no Postgres: el
                 * servidor puede estar en UTC y el turno que abre a las
                 * 11 de la noche caería en el día siguiente.
                 */
                'fecha_operacion' => $ahora->toDateString(),
            ]);
        });
    }

    /**
     * Cerrar el turno: el arqueo de la gaveta y el cierre del POS.
     *
     * El POS (Mauricio, 8-dic-2026: «que marque con cuánto cierra el POS,
     * en cada turno»): el TOTAL del papel del cierre del lote, contra lo
     * cobrado con tarjeta en el turno. Obligatorio siempre —cero si no
     * hubo tarjeta— y, como el efectivo, si no cuadra pide explicación;
     * los centavos no. Va al final y con nulo por defecto solo para no
     * dejar un parámetro obligatorio detrás de uno opcional: nulo es «no
     * lo escribieron» y no cierra.
     *
     * @throws CajaException
     */
    public function cerrar(
        TurnoDeCaja $turno,
        Decimal $efectivoContado,
        ?string $notas = null,
        ?int $cerradoPor = null,
        ?Decimal $cierreDelPos = null,
    ): TurnoDeCaja {
        if ($efectivoContado->esNegativo()) {
            throw CajaException::elEfectivoContadoEsInvalido();
        }

        if (! $cierreDelPos instanceof Decimal) {
            throw CajaException::faltaElCierreDelPos();
        }

        if ($cierreDelPos->esNegativo()) {
            throw CajaException::elCierreDelPosEsInvalido();
        }

        return DB::transaction(function () use ($turno, $efectivoContado, $notas, $cerradoPor, $cierreDelPos): TurnoDeCaja {
            /** @var TurnoDeCaja $bloqueado */
            $bloqueado = TurnoDeCaja::query()->whereKey($turno->id)->lockForUpdate()->firstOrFail();

            if (! $bloqueado->estaAbierto()) {
                throw CajaException::elTurnoYaEstaCerrado($bloqueado->numero);
            }

            /*
             * 🔴 Cuenta la gaveta quien responde por ella: quien es de ese
             * turno o la administración. La cajera del turno B no cierra
             * el A — firmaría un arqueo de plata que no pasó por sus
             * manos—, y tampoco lo cierra por haberlo abierto ella.
             */
            $quienCierra = $cerradoPor === null ? null : User::query()->find($cerradoPor);

            if ($quienCierra instanceof User && ! $this->puedeOperar($quienCierra, $bloqueado)) {
                throw CajaException::noEsTuTurno($bloqueado->etiquetaCorta(), $quienCierra->turno);
            }

            $esperado = $bloqueado->efectivoEsperado();
            $diferencia = $efectivoContado->restar($esperado);

            /*
             * 🔴 Sobrante o faltante SIN explicación no se guarda. Es la
             * razón de ser del arqueo: si los billetes no cuadran,
             * alguien escribe por qué esa misma noche.
             *
             * Salvo los centavos (Mauricio, 3-dic-2026): en efectivo no se
             * cobran, y una diferencia menor a
             * `sihla.caja.diferencia_sin_explicacion` cierra sin nota. Se
             * guarda igual, al centavo.
             */
            $sinNotas = $notas === null || mb_strlen(trim($notas)) < 10;

            if (self::pideExplicacion($diferencia) && $sinNotas) {
                throw CajaException::laDiferenciaExigeExplicacion($diferencia->redondeado(2));
            }

            /*
             * El POS se cuadra igual: lo que dice su papel contra lo que
             * se cobró con tarjeta, con la misma nota y la misma
             * tolerancia de centavos.
             */
            $tarjeta = $bloqueado->tarjetaEsperada();
            $diferenciaDelPos = $cierreDelPos->restar($tarjeta);

            if (self::pideExplicacion($diferenciaDelPos) && $sinNotas) {
                throw CajaException::elPosExigeExplicacion($diferenciaDelPos->redondeado(2));
            }

            $bloqueado->update([
                'estado'            => EstadoTurnoDeCaja::Cerrado->value,
                'cerrado_en'        => now(),
                'cerrado_por'       => $cerradoPor,
                'efectivo_esperado' => $esperado->redondeado(2),
                'efectivo_contado'  => $efectivoContado->redondeado(2),
                'diferencia'        => $diferencia->redondeado(2),
                'notas_cierre'      => $notas === null || trim($notas) === '' ? null : trim($notas),

                'tarjeta_esperada'   => $tarjeta->redondeado(2),
                'tarjeta_pos'        => $cierreDelPos->redondeado(2),
                'tarjeta_diferencia' => $diferenciaDelPos->redondeado(2),
            ]);

            return $bloqueado->refresh();
        });
    }

    /**
     * ¿Esta diferencia del arqueo tiene que llevar explicación? Toda la
     * que no es de centavos: desde `sihla.caja.diferencia_sin_explicacion`
     * para arriba, sobre o falte. La usa también la ventana de cierre,
     * para no pedir la nota que el cierre no va a exigir.
     */
    public static function pideExplicacion(Decimal $diferencia): bool
    {
        if ($diferencia->esCero()) {
            return false;
        }

        $tope = config('sihla.caja.diferencia_sin_explicacion', '1.00');
        $tope = is_numeric($tope) ? Decimal::de((string) $tope) : Decimal::de('1.00');
        $monto = $diferencia->esNegativo() ? Decimal::cero()->restar($diferencia) : $diferencia;

        return ! $monto->menorQue($tope);
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * CORREGIR EL FONDO CON QUE SE ABRIÓ (Mauricio, 4-dic-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * «Se les olvidó colocarlo»: el turno quedó abierto con L 0.00 y en
     * la gaveta había L 1,000. Lo corrige el super administrador, con
     * motivo, y queda en el registro de actividad con el antes y el
     * después.
     *
     * Con el turno cerrado, el arqueo se rehace con la misma resta: el
     * esperado congelado cambia en lo mismo que cambió el fondo y la
     * diferencia vuelve a ser contado − esperado (el CHECK
     * `turnos_de_caja_diferencia_cuadra` lo exige). Lo que se contó no
     * se toca: eso lo contó una persona.
     *
     * @throws CajaException
     */
    public function corregirFondo(TurnoDeCaja $turno, Decimal $fondo, ?string $motivo, ?int $quien = null): TurnoDeCaja
    {
        if ($fondo->esNegativo()) {
            throw CajaException::elEfectivoContadoEsInvalido();
        }

        $motivo = TextoCanonico::mayusculas($motivo);

        if ($motivo === null || mb_strlen($motivo) < 10) {
            throw CajaException::laCorreccionDelFondoExigeMotivo();
        }

        return DB::transaction(function () use ($turno, $fondo, $motivo, $quien): TurnoDeCaja {
            $bloqueado = TurnoDeCaja::query()->whereKey($turno->id)->lockForUpdate()->firstOrFail();

            $antes = Decimal::de($bloqueado->fondo_inicial);
            $cambios = ['fondo_inicial' => $fondo->redondeado(2)];

            if ($bloqueado->estado === EstadoTurnoDeCaja::Cerrado) {
                $esperado = Decimal::de($bloqueado->efectivo_esperado ?? '0')->restar($antes)->sumar($fondo);

                $cambios['efectivo_esperado'] = $esperado->redondeado(2);
                $cambios['diferencia'] = Decimal::de($bloqueado->efectivo_contado ?? '0')->restar($esperado)->redondeado(2);
            }

            $bloqueado->update($cambios);

            activity('caja')
                ->performedOn($bloqueado)
                ->causedBy($quien)
                ->event('corregir_fondo')
                ->withProperties([
                    'antes'   => $antes->redondeado(2),
                    'despues' => $fondo->redondeado(2),
                    'motivo'  => $motivo,
                ])
                ->log('FONDO DEL '.$bloqueado->numero.' CORREGIDO DE L '.$antes->redondeado(2)
                    .' A L '.$fondo->redondeado(2).': '.$motivo);

            return $bloqueado;
        });
    }

    /**
     * El turno abierto de la gaveta de esa sede, sea de quien sea.
     */
    public function abiertoEn(Sede|int $sede): ?TurnoDeCaja
    {
        $sedeId = $sede instanceof Sede ? $sede->id : $sede;

        return TurnoDeCaja::query()
            ->with('usuario:id,name')
            ->where('sede_id', $sedeId)
            ->where('estado', EstadoTurnoDeCaja::Abierto->value)
            ->orderBy('id')
            ->first();
    }

    /**
     * El turno abierto en el que esta persona trabaja: el de la gaveta de
     * la sede, cuando le toca operarlo.
     *
     * Es lo que pregunta todo lo que mueve plata —recibir un abono,
     * facturar, cerrar—. Sin sede (no se sabe dónde está parada) se mira
     * el que abrió ella, y también tiene que poder operarlo: haberlo
     * abierto no alcanza (31-oct-2026).
     */
    public function elQueOpera(User $usuario, Sede|int|null $sede = null): ?TurnoDeCaja
    {
        $sedeId = $sede instanceof Sede ? $sede->id : $sede;

        $turno = $sedeId === null ? $this->abiertoPor($usuario) : $this->abiertoEn($sedeId);

        return $turno instanceof TurnoDeCaja && $this->puedeOperar($usuario, $turno) ? $turno : null;
    }

    /**
     * ─────────────────────────────────────────────────────────────────
     * QUIÉN PUEDE TRABAJAR EN UN TURNO (31-oct-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Quien tiene ese turno asignado en su usuario y los roles de
     * `sihla.caja.operan_cualquier_turno` (más el super administrador).
     * Quien lo abrió NO, por haberlo abierto: si es de otro turno, el
     * arqueo lo cuentan las de este o la administración.
     *
     * El permiso de cobrar o de cerrar se pide aparte: esto dice EN QUÉ
     * turno, no SI puede.
     */
    public function puedeOperar(User $usuario, TurnoDeCaja $turno): bool
    {
        /*
         * Sin turnos configurados no hay a quién más asignárselo: lo
         * trabaja quien lo abrió. Es la clínica de una sola cajera, y
         * abrirle la caja no debería pedir tocar código (§1.1).
         */
        $esSuyo = NombresDeTurno::enOrden() === []
            ? $turno->usuario_id === $usuario->id
            : NombresDeTurno::mismo($usuario->turno, $turno->nombre);

        return $esSuyo || $this->operaCualquierTurno($usuario) || $this->esFinDeSemana($turno);
    }

    /**
     * Si esta persona puede abrir la gaveta en ese turno: el suyo, y
     * cualquiera para la administración (Mauricio, 31-oct-2026).
     *
     * Quien no tiene turno asignado no abre: abriría una gaveta que
     * después no puede cobrar ni cerrar. Para preguntar si puede abrir
     * alguno, se le pasa el turno de su usuario.
     *
     * El fin de semana cualquiera abre además el que sigue en esa sede
     * (5-dic-2026): el que sigue y no otro, para no romper el orden.
     */
    public function puedeAbrir(User $usuario, ?string $nombre, Sede|int|null $sede = null): bool
    {
        if (NombresDeTurno::enOrden() === [] || NombresDeTurno::mismo($usuario->turno, $nombre)) {
            return true;
        }

        if ($this->operaCualquierTurno($usuario)) {
            return true;
        }

        return $sede !== null
            && $this->esFinDeSemana()
            && NombresDeTurno::mismo($this->siguienteEn($sede), $nombre);
    }

    /**
     * El turno que viene marcado al abrir: el suyo para la cajera, el que
     * sigue al último para la administración —que abre el que toque— y
     * para todos el fin de semana.
     */
    public function elQueAbre(User $usuario, Sede|int $sede): ?string
    {
        $suyo = TextoCanonico::mayusculas($usuario->turno);

        if ($suyo !== null
            && NombresDeTurno::enOrden() !== []
            && ! $this->operaCualquierTurno($usuario)
            && ! $this->esFinDeSemana()) {
            return $suyo;
        }

        return $this->siguienteEn($sede);
    }

    /**
     * La administración: los roles de `sihla.caja.operan_cualquier_turno`
     * y el super administrador. Abren, cobran y cierran cualquier turno.
     */
    public function operaCualquierTurno(User $usuario): bool
    {
        return $usuario->hasAnyRole([...self::rolesQueOperanCualquierTurno(), ShieldUtils::getSuperAdminName()]);
    }

    /**
     * Si hoy es fin de semana: uno de los días de
     * `sihla.caja.dias_de_fin_de_semana`. Ahí cualquiera abre el turno que
     * sigue y cualquiera cobra y cierra el que esté abierto, porque a veces
     * hay una sola persona (5-dic-2026).
     *
     * Con un turno, cuenta también el día en que se abrió: el C que se
     * abrió el domingo a las 10 de la noche se cierra el lunes a las 6, y
     * el lunes ya no es fin de semana.
     */
    public function esFinDeSemana(?TurnoDeCaja $turno = null): bool
    {
        return self::caeEnFinDeSemana(now())
            || ($turno instanceof TurnoDeCaja && self::caeEnFinDeSemana($turno->abierto_en));
    }

    /**
     * Días de la semana ISO: 1 es lunes, 7 es domingo.
     */
    private static function caeEnFinDeSemana(CarbonInterface $cuando): bool
    {
        $dias = config('sihla.caja.dias_de_fin_de_semana', [6, 7]);

        if (! is_array($dias)) {
            return false;
        }

        return in_array($cuando->dayOfWeekIso, array_map(intval(...), $dias), true);
    }

    /**
     * El turno que toca abrir en esa sede: el que sigue al último que se
     * abrió, en el orden de `sihla.caja.turnos`.
     */
    public function siguienteEn(Sede|int $sede): ?string
    {
        return NombresDeTurno::siguienteDe($this->ultimoEn($sede)?->nombre);
    }

    /**
     * El último turno que se abrió en esa sede, abierto o cerrado.
     */
    public function ultimoEn(Sede|int $sede): ?TurnoDeCaja
    {
        $sedeId = $sede instanceof Sede ? $sede->id : $sede;

        return TurnoDeCaja::query()
            ->with(['usuario:id,name', 'cerradoPor:id,name'])
            ->where('sede_id', $sedeId)
            ->orderByDesc('abierto_en')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Quiénes son de cada turno en esa sede, por nombre en mayúsculas.
     * Lo usa la pantalla de abrir: quien abre ve quién va a cerrar.
     *
     * @return array<string, list<string>>
     */
    public function asignadosEn(Sede|int $sede): array
    {
        $sedeId = $sede instanceof Sede ? $sede->id : $sede;

        $usuarios = User::query()
            ->where('is_active', true)
            ->whereNotNull('turno')
            ->where(fn (Builder $consulta): Builder => $consulta->where('sede_id', $sedeId)->orWhereNull('sede_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'turno']);

        $porTurno = [];

        foreach ($usuarios as $usuario) {
            $turno = TextoCanonico::mayusculas($usuario->turno);

            if ($turno !== null) {
                $porTurno[$turno][] = $usuario->name;
            }
        }

        return $porTurno;
    }

    /**
     * El turno abierto que abrió esta persona, si tiene uno.
     */
    private function abiertoPor(User $usuario, ?int $sedeId = null): ?TurnoDeCaja
    {
        return TurnoDeCaja::query()
            ->with('usuario:id,name')
            ->where('usuario_id', $usuario->id)
            ->where('estado', EstadoTurnoDeCaja::Abierto->value)
            ->when($sedeId !== null, fn (Builder $consulta): Builder => $consulta->where('sede_id', $sedeId))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return list<string>
     */
    private static function rolesQueOperanCualquierTurno(): array
    {
        $roles = config('sihla.caja.operan_cualquier_turno', []);

        return is_array($roles) ? array_values(array_filter($roles, 'is_string')) : [];
    }
}
