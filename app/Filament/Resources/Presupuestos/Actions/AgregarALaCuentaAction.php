<?php

declare(strict_types=1);

namespace App\Filament\Resources\Presupuestos\Actions;

use App\Domain\Enums\EstadoCuenta;
use App\Domain\Enums\EstadoPresupuesto;
use App\Models\Cuenta;
use App\Models\Presupuesto;
use App\Services\AgregadorDePresupuestoALaCuenta;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Pone el paquete en la cuenta del paciente (ADR-0009).
 *
 * A partir de acá la cuenta muestra «APENDICECTOMIA · L 40,000» y ese
 * monto sigue al presupuesto: cada vez que se toca un renglón, el cargo
 * se vuelve a asentar con el total nuevo.
 *
 * ─────────────────────────────────────────────────────────────────────
 * SIN INGRESO, PIDE LA CUENTA (Mauricio, 3-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * La cotización que se hizo a nombre de alguien —nombre y teléfono,
 * nada más— llega acá sin paciente. Antes había que volver a «Datos del
 * presupuesto», elegir el paciente y el ingreso, y guardar. Ahora el
 * modal pide la cuenta abierta del paciente y la amarra en el mismo
 * paso (`AgregadorDePresupuestoALaCuenta::agregarEn()`).
 *
 * El paciente se registra bien donde siempre —«Pacientes», con su
 * buscador de duplicados— y la cuenta se abre en «Cuentas abiertas»:
 * acá solo se elige. Si la cotización ya era de un paciente, la lista
 * trae solo sus cuentas.
 */
class AgregarALaCuentaAction
{
    public static function make(): Action
    {
        return Action::make('agregar_a_la_cuenta')
            ->label(fn (Presupuesto $record): string => $record->estado === EstadoPresupuesto::Borrador
                ? 'Agregar a la cuenta'
                : 'Reponer en la cuenta')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            /*
             * 🔴 LA VERDAD ES EL CARGO, NO EL ESTADO.
             *
             * Preguntar por `estado === Borrador` esconde el botón en dos
             * casos donde SÍ hace falta: un presupuesto que quedó marcado
             * como agregado sin que exista el cargo (dato heredado del
             * rename de «emitido»), y uno cuyo cargo alguien anuló.
             *
             * En los dos, la cuenta no tiene el paquete y no habría forma
             * de ponerlo. Se pregunta por lo que se puede verificar: si
             * hay un cargo vivo de este presupuesto.
             */
            ->visible(fn (Presupuesto $record): bool => $record->estado->esEditable()
                && app(AgregadorDePresupuestoALaCuenta::class)->cargoVigente($record) === null)
            ->modalHeading(fn (Presupuesto $record): string => self::pideLaCuenta($record)
                ? '¿A qué cuenta va?'
                : 'Agregar el paquete a la cuenta del paciente')
            ->modalDescription(fn (Presupuesto $record): string => self::pideLaCuenta($record)
                ? 'Elegí la cuenta abierta del paciente. ¿No aparece? Registralo en «Pacientes», abrile la cuenta en «Cuentas abiertas» y volvé acá.'
                : 'La cuenta va a mostrar un solo renglón con el nombre y el total. Lo que se consuma y esté presupuestado no se le vuelve a cobrar; lo que no estaba, se cobra aparte y avisa.')
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->modalWidth('2xl')
            ->modalSubmitActionLabel('Agregar')
            ->schema(fn (Presupuesto $record): array => self::pideLaCuenta($record) ? [
                Select::make('cuenta_id')
                    ->label('Cuenta abierta')
                    ->required()
                    ->searchable()
                    ->native(false)
                    ->placeholder('Buscá por nombre, cuenta o expediente')
                    ->noSearchResultsMessage('No hay una cuenta abierta así.')
                    ->options(fn (): array => self::cuentasAbiertasPara($record))
                    ->in(fn (): array => array_keys(self::cuentasAbiertasPara($record)))
                    ->validationMessages([
                        'required' => 'Elegí la cuenta del paciente.',
                        'in'       => 'Esa cuenta ya no está abierta.',
                    ]),
            ] : [])
            ->action(function (Presupuesto $record, array $data): void {
                abort_unless(Gate::allows('update', $record), 403);

                $agregador = app(AgregadorDePresupuestoALaCuenta::class);

                try {
                    if (self::pideLaCuenta($record)) {
                        $cuenta = Cuenta::query()->find((int) ($data['cuenta_id'] ?? 0));

                        if (! $cuenta instanceof Cuenta) {
                            Notification::make()->warning()->title('Elegí la cuenta del paciente')->send();

                            return;
                        }

                        $cargo = $agregador->agregarEn($record, $cuenta);
                    } else {
                        $cargo = $agregador->sincronizar($record);
                    }
                } catch (Throwable $e) {
                    /*
                     * El mensaje del Service ya dice qué hacer —abrir la
                     * cuenta, elegir otra—. Mostrarlo tal cual es más útil
                     * que un «ocurrió un error».
                     */
                    Notification::make()
                        ->danger()
                        ->title('No se pudo agregar')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();

                    return;
                }

                if ($cargo === null) {
                    Notification::make()
                        ->warning()
                        ->title('El presupuesto no tiene nada que cobrar')
                        ->send();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Agregado a la cuenta')
                    ->body('Desde ahora el monto de la cuenta sigue a este presupuesto: si cambiás un renglón, se actualiza solo.')
                    ->send();
            });
    }

    /**
     * ¿Hay que elegir la cuenta? Cuando el presupuesto no está amarrado a
     * un ingreso con su cuenta abierta: la cotización sin paciente, la del
     * paciente que todavía no estaba internado, o la de un ingreso que ya
     * se cerró.
     */
    private static function pideLaCuenta(Presupuesto $presupuesto): bool
    {
        return app(AgregadorDePresupuestoALaCuenta::class)->cuentaAbiertaDelIngreso($presupuesto) === null;
    }

    /**
     * Las cuentas abiertas de la sede de la cotización —solo las de su
     * paciente, si ya tiene uno—, las más recientes primero. Son pocas
     * (las de quienes están en el hospital ahora), así que van todas y se
     * buscan en el navegador.
     *
     * El rótulo lleva el nombre, la cuenta y el expediente: dos homónimos
     * no se ven iguales (§9.D3).
     *
     * @return array<int, string>
     */
    private static function cuentasAbiertasPara(Presupuesto $presupuesto): array
    {
        $cuentas = Cuenta::query()
            ->where('estado', EstadoCuenta::Abierta->value)
            ->where('sede_id', $presupuesto->sede_id)
            ->when(
                $presupuesto->persona_id !== null,
                fn (Builder $consulta): Builder => $consulta->whereHas(
                    'encuentro',
                    fn (Builder $ingreso): Builder => $ingreso->where('persona_id', $presupuesto->persona_id),
                ),
            )
            /*
             * Con los dados de baja: una fusión de duplicados no puede
             * dejar sin nombre a quien sigue internado (§9.M33).
             */
            ->with([
                'encuentro.persona'    => fn ($relacion) => $relacion->withTrashed(),
                'encuentro.expediente' => fn ($relacion) => $relacion->withTrashed(),
            ])
            ->orderByDesc('abierta_en')
            ->limit(300)
            ->get();

        $opciones = [];

        foreach ($cuentas as $cuenta) {
            $ingreso = $cuenta->encuentro;

            $opciones[(int) $cuenta->id] = $ingreso->persona->nombreCompleto()
                .' · Cuenta '.$cuenta->numero
                .' · Exp. '.$ingreso->expediente->numero;
        }

        return $opciones;
    }
}
