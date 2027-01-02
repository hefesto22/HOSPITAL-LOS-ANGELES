<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Enums\EstadoTurnoDeCaja;
use App\Domain\Enums\RevisionDelCierre;
use App\Domain\Exceptions\CajaException;
use App\Domain\ValueObjects\Decimal;
use App\Filament\Resources\TurnosDeCaja\TurnoDeCajaResource;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Support\TextoCanonico;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ─────────────────────────────────────────────────────────────────────
 * ¿ESTE CORTE ESTÁ BIEN O ESTÁ MAL? (Mauricio, 2-ene-2027)
 * ─────────────────────────────────────────────────────────────────────
 *
 * La administración mira cada cierre y dice si está bien. Si está mal
 * escribe qué, y a quien lo cerró le llega el aviso; esa persona corrige
 * y el corte vuelve a la administración como «Corregido».
 *
 * QUÉ SE CORRIGE: lo que escribió una persona al cerrar —lo que contó, el
 * total del papel del POS y la explicación—. Lo que el sistema calculó
 * (`efectivo_esperado`, `tarjeta_esperada`) sigue congelado: sale de los
 * recibos, y un corte que se cuadra moviendo lo esperado no cuadra nada.
 *
 * Cada marca y cada corrección dejan el antes y el después en el registro
 * de actividad, como la del fondo.
 */
final class RevisorDeCierres
{
    /**
     * @throws CajaException
     */
    public function marcarBien(TurnoDeCaja $turno, User $quien): TurnoDeCaja
    {
        $marcado = DB::transaction(function () use ($turno, $quien): TurnoDeCaja {
            $bloqueado = self::cerradoYBloqueado($turno);

            $bloqueado->update([
                'revision'      => RevisionDelCierre::Bien,
                'revision_nota' => null,
                'revisado_por'  => $quien->id,
                'revisado_en'   => now(),
            ]);

            activity('caja')->performedOn($bloqueado)->causedBy($quien)->event('cierre_bien')
                ->log('CIERRE '.$bloqueado->numero.' REVISADO: ESTÁ BIEN');

            return $bloqueado;
        });

        self::quitarElAviso($marcado);

        return $marcado;
    }

    /**
     * De un solo, los que nadie ha revisado y cuadraron exacto: la gaveta
     * y el POS. Los corregidos no entran: esos hay que verlos.
     *
     * @return int cuántos se marcaron
     */
    public function marcarBienLosQueCuadran(User $quien): int
    {
        return DB::transaction(function () use ($quien): int {
            $turnos = self::sinRevisarYCuadrados()->lockForUpdate()->get(['id', 'numero']);

            if ($turnos->isEmpty()) {
                return 0;
            }

            TurnoDeCaja::query()->whereKey($turnos->modelKeys())->update([
                'revision'     => RevisionDelCierre::Bien->value,
                'revisado_por' => $quien->id,
                'revisado_en'  => now(),
                'updated_by'   => $quien->id,
            ]);

            activity('caja')->causedBy($quien)->event('cierre_bien')
                ->withProperties(['turnos' => $turnos->pluck('numero')->all()])
                ->log($turnos->count().' CIERRES QUE CUADRAN REVISADOS: ESTÁN BIEN');

            return $turnos->count();
        });
    }

    /**
     * @return Builder<TurnoDeCaja>
     */
    public static function sinRevisarYCuadrados(): Builder
    {
        return TurnoDeCaja::query()
            ->where('estado', EstadoTurnoDeCaja::Cerrado->value)
            ->whereNull('revision')
            ->where('diferencia', 0)
            ->where(fn (Builder $pos): Builder => $pos->whereNull('tarjeta_diferencia')->orWhere('tarjeta_diferencia', 0));
    }

    /**
     * @throws CajaException
     */
    public function marcarMal(TurnoDeCaja $turno, ?string $queEstaMal, User $quien): TurnoDeCaja
    {
        $nota = TextoCanonico::parrafoEnMayusculas($queEstaMal);

        if ($nota === null || mb_strlen($nota) < 10) {
            throw CajaException::faltaDecirQueEstaMal();
        }

        $marcado = DB::transaction(function () use ($turno, $nota, $quien): TurnoDeCaja {
            $bloqueado = self::cerradoYBloqueado($turno);

            $bloqueado->update([
                'revision'      => RevisionDelCierre::Mal,
                'revision_nota' => mb_substr($nota, 0, 300),
                'revisado_por'  => $quien->id,
                'revisado_en'   => now(),
            ]);

            activity('caja')->performedOn($bloqueado)->causedBy($quien)->event('cierre_mal')
                ->withProperties(['nota' => $nota])
                ->log('CIERRE '.$bloqueado->numero.' REVISADO: ESTÁ MAL. '.$nota);

            return $bloqueado;
        });

        /*
         * Después de guardar y con `notifyNow`: el aviso encolado no sale
         * si no hay quien atienda la cola (§9.A4).
         */
        $marcado->cerradoPor?->notifyNow(
            Notification::make()
                ->danger()
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->title('Revisá tu cierre del '.self::cual($marcado))
                ->body(e($marcado->revision_nota).' — '.e($quien->name))
                ->viewData(['turno' => $marcado->id])
                ->actions([
                    Action::make('corregir')
                        ->label('Corregir el cierre')
                        ->button()
                        ->url(self::enlace($marcado, 'corregirCierre'))
                        ->markAsRead(),
                ])
                ->toDatabase(),
        );

        return $marcado;
    }

    /**
     * Quien lo cerró corrige lo que escribió. Las diferencias se vuelven a
     * sacar contra lo congelado, con la misma regla del cierre: de
     * `sihla.caja.diferencia_sin_explicacion` para arriba, se explica.
     *
     * El POS en nulo es «este turno no lo tiene»: los cerrados antes del
     * 8-dic-2026, a los que no se les inventa uno.
     *
     * @throws CajaException
     */
    public function corregir(TurnoDeCaja $turno, Decimal $contado, ?Decimal $pos, ?string $notas, User $quien): TurnoDeCaja
    {
        if ($contado->esNegativo()) {
            throw CajaException::elEfectivoContadoEsInvalido();
        }

        if ($pos?->esNegativo() ?? false) {
            throw CajaException::elCierreDelPosEsInvalido();
        }

        $notas = TextoCanonico::parrafoEnMayusculas($notas);

        $corregido = DB::transaction(function () use ($turno, $contado, $pos, $notas, $quien): TurnoDeCaja {
            $bloqueado = self::cerradoYBloqueado($turno);

            if ($bloqueado->revision !== RevisionDelCierre::Mal) {
                throw CajaException::elCierreNoEstaPorCorregir($bloqueado->etiquetaCorta());
            }

            $antes = self::loQueEscribio($bloqueado);
            $diferencia = $contado->restar(Decimal::de($bloqueado->efectivo_esperado ?? '0'));

            $cambios = [
                'efectivo_contado' => $contado->redondeado(2),
                'diferencia'       => $diferencia->redondeado(2),
                'notas_cierre'     => $notas,
            ];

            $diferencias = [$diferencia];

            if ($bloqueado->tarjeta_esperada !== null) {
                if (! $pos instanceof Decimal) {
                    throw CajaException::faltaElCierreDelPos();
                }

                $delPos = $pos->restar(Decimal::de($bloqueado->tarjeta_esperada));
                $diferencias[] = $delPos;

                $cambios['tarjeta_pos'] = $pos->redondeado(2);
                $cambios['tarjeta_diferencia'] = $delPos->redondeado(2);
            }

            foreach ($diferencias as $una) {
                if (AbridorDeTurnoDeCaja::pideExplicacion($una) && mb_strlen($notas ?? '') < 10) {
                    throw CajaException::laCorreccionExigeExplicacion($una->redondeado(2));
                }
            }

            $bloqueado->fill($cambios);
            $despues = self::loQueEscribio($bloqueado);

            if ($despues === $antes) {
                throw CajaException::noCorrigioNada();
            }

            $bloqueado->fill([
                'revision'      => RevisionDelCierre::Corregido,
                'corregido_por' => $quien->id,
                'corregido_en'  => now(),
            ])->save();

            activity('caja')->performedOn($bloqueado)->causedBy($quien)->event('corregir_cierre')
                ->withProperties(['antes' => $antes, 'despues' => $despues, 'pedido' => $bloqueado->revision_nota])
                ->log('CIERRE '.$bloqueado->numero.' CORREGIDO');

            return $bloqueado;
        });

        self::quitarElAviso($corregido);

        if ($corregido->revisado_por !== $quien->id) {
            $corregido->revisadoPor?->notifyNow(
                Notification::make()
                    ->success()
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->title('Ya corrigieron el cierre del '.self::cual($corregido))
                    ->body(e($quien->name).' lo corrigió. Falta que digás si ya está bien.')
                    ->actions([
                        Action::make('ver')
                            ->label('Ver el cierre')
                            ->button()
                            ->url(self::enlace($corregido, 'imprimirCierre'))
                            ->markAsRead(),
                    ])
                    ->toDatabase(),
            );
        }

        return $corregido;
    }

    /**
     * «TURNO A del 02/01».
     */
    public static function cual(TurnoDeCaja $turno): string
    {
        return $turno->etiquetaCorta().' del '.$turno->abierto_en->format('d/m');
    }

    /**
     * «Turnos de caja» con esa ventana ya abierta en ese turno.
     */
    public static function enlace(TurnoDeCaja $turno, string $ventana): string
    {
        return TurnoDeCajaResource::getUrl('index', [
            'action'          => $ventana,
            'actionArguments' => ['turno' => $turno->id],
        ]);
    }

    /**
     * El aviso de la campana se da por leído cuando ya no hay nada que
     * corregir, aunque se haya corregido por otro lado.
     */
    private static function quitarElAviso(TurnoDeCaja $turno): void
    {
        $turno->cerradoPor?->unreadNotifications()
            ->where('data->viewData->turno', $turno->id)
            ->update(['read_at' => now()]);
    }

    /**
     * @throws CajaException
     */
    private static function cerradoYBloqueado(TurnoDeCaja $turno): TurnoDeCaja
    {
        $bloqueado = TurnoDeCaja::query()->whereKey($turno->id)->lockForUpdate()->firstOrFail();

        if ($bloqueado->estaAbierto()) {
            throw CajaException::elTurnoSigueAbierto($bloqueado->etiquetaCorta());
        }

        return $bloqueado;
    }

    /**
     * @return array{contado: string|null, pos: string|null, notas: string|null}
     */
    private static function loQueEscribio(TurnoDeCaja $turno): array
    {
        return [
            'contado' => $turno->efectivo_contado,
            'pos'     => $turno->tarjeta_pos,
            'notas'   => $turno->notas_cierre,
        ];
    }
}
