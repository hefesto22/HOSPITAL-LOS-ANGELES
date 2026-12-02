<?php

declare(strict_types=1);

namespace App\Filament\Resources\MargenesObjetivo\Actions;

use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\MargenNoFijableException;
use App\Domain\ValueObjects\Decimal;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\MargenObjetivo;
use App\Services\FijadorDeMargenObjetivo;
use App\Services\ResolutorDeMargenObjetivo;
use App\Support\LoQueCubreElPrecio;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * «Fijar un margen nuevo» — la única forma de cambiar el margen.
 *
 * ─────────────────────────────────────────────────────────────────────
 * SE ESCRIBE EN PORCENTAJE, SE GUARDA EN FRACCIÓN
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio dice «120 %», la base guarda `1.2000`. La conversión se hace
 * en un solo lugar —acá— y con `Decimal`, no con `/ 100` en punto
 * flotante: 12.5 % dividido en float es 0.125000000000000006, y ese
 * arrastre termina en el precio de cada producto del catálogo (§8.6.2).
 */
final class FijarMargenAction
{
    public static function make(): Action
    {
        return Action::make('fijarMargen')
            ->label('Fijar un margen nuevo')
            ->icon(Heroicon::OutlinedPlus)
            ->modalHeading('Fijar un margen nuevo')
            ->modalDescription(
                'El margen vigente se cierra el día anterior y este arranca en la fecha que elijas. '
                .'El margen y los recargos aplican a los precios que se fijen de acá en adelante. Si '
                .'cambia el descuento de ley dentro del precio, los precios de farmacia de ese tipo se '
                .'recalculan solos.'
            )
            ->modalSubmitActionLabel('Fijar')
            ->modalWidth('lg')
            ->schema([
                /*
                 * El desplegable ofrece SOLO medicamentos e insumos, y no
                 * es un recorte de la pantalla: son los dos únicos tipos
                 * que la calculadora acepta. Lo demás lleva su precio de
                 * lista escrito a mano en el tarifario y ningún margen lo
                 * toca.
                 *
                 * ⚠️ El texto de ayuda decía «tiene que existir siempre
                 * uno así» del default, y era falso: con esos dos tipos
                 * cubiertos, una fila sin tipo no la alcanza nadie —
                 * solo tarifaría EN SILENCIO un tipo futuro, que es el
                 * default silencioso que el §9 prohíbe.
                 */
                Select::make('tipo_item')
                    ->label('Se aplica a')
                    ->options(self::tiposQueSeCompran())
                    ->placeholder('Todo lo demás (no hace falta)')
                    ->native(false)
                    /*
                     * Al elegir el tipo se trae su margen de hoy: quien
                     * viene a cambiar solo los recargos o el descuento de
                     * ley no tiene que volver a escribir el 120.
                     */
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Set $set): void {
                        $tipo = is_string($state) ? TipoItem::tryFrom($state) : null;
                        $vigente = $tipo instanceof TipoItem ? app(ResolutorDeMargenObjetivo::class)->para($tipo, now()) : null;

                        if ($vigente instanceof MargenObjetivo) {
                            $set('porcentaje', self::porciento($vigente->fraccion()));
                        }
                    })
                    ->helperText(
                        'Medicamentos e insumos son los únicos tipos que se compran, y ya tienen el '
                        .'suyo. Dejarlo vacío solo serviría para tarifar un tipo futuro sin que nadie '
                        .'lo decida: mejor que la calculadora falle y se fije el número a propósito.'
                    ),

                TextInput::make('porcentaje')
                    ->label('Margen sobre el costo')
                    ->suffix('%')
                    ->required()
                    ->live(onBlur: true)
                    /*
                     * `regex` y no `numeric`: `numeric` acepta "1e3" y
                     * "0x1A", y los dos entran a bcmath como cero.
                     */
                    ->rule('regex:/^\d{1,4}(\.\d{1,2})?$/')
                    ->validationMessages([
                        'regex' => 'Escribí solo el número, con hasta dos decimales: 120, o 87.5.',
                    ])
                    ->helperText(fn (Get $get): string => self::ejemplo($get('porcentaje'))),

                /*
                 * ─────────────────────────────────────────────────────
                 * LOS RECARGOS POR FRACCIONAR (Mauricio, 11-oct-2026)
                 * ─────────────────────────────────────────────────────
                 *
                 * «Por defecto +10 % el blíster y +25 % la suelta, pero
                 * que se pueda cambiar.» Acá se cambia para todo el tipo;
                 * al fijar el precio de un producto se puede cambiar solo
                 * para él. Vacío = se quedan los que ya tiene el tipo.
                 */
                TextInput::make('recargo_envase')
                    ->label('Recargo del envase más chico')
                    ->suffix('%')
                    ->placeholder('Igual que ahora')
                    ->rule('regex:/^\d{1,3}(\.\d{1,2})?$/')
                    ->validationMessages(['regex' => 'Solo el número: 10, o 12.5.'])
                    ->helperText('El blíster sacado de la caja: cuánto más se cobra por tableta que en la caja.'),

                TextInput::make('recargo_suelta')
                    ->label('Recargo de lo suelto')
                    ->suffix('%')
                    ->placeholder('Igual que ahora')
                    ->rule('regex:/^\d{1,3}(\.\d{1,2})?$/')
                    ->validationMessages(['regex' => 'Solo el número: 25, o 22.5.'])
                    ->helperText('La tableta suelta: cuánto más que en el envase principal.'),

                /*
                 * ─────────────────────────────────────────────────────
                 * EL DESCUENTO DE LEY DENTRO DEL PRECIO (2-dic-2026)
                 * ─────────────────────────────────────────────────────
                 *
                 * La doctora: descuento real para la tercera y la cuarta
                 * edad. Mauricio: «si es 0, son precios y descuentos
                 * reales; si es otro número, ahí cambian los precios».
                 * «Todo el de ley» es lo de antes: la cuarta edad paga lo
                 * escrito y el precio sigue a la ley si cambia.
                 */
                ToggleButtons::make('cubre_modo')
                    ->label('Descuento de ley dentro del precio')
                    ->options([
                        'igual' => 'Igual que ahora',
                        'fijo'  => 'Un porcentaje',
                        'todo'  => 'Todo el de ley',
                    ])
                    ->default('igual')
                    ->inline()
                    ->live()
                    ->helperText(
                        'Cuánto se sube el precio escrito para que el descuento de ley quepa adentro. También '
                        .'achica en la misma proporción el descuento que el hospital puede dar en farmacia.'
                    ),

                TextInput::make('cubre')
                    ->label('Porcentaje del descuento de ley dentro del precio')
                    ->suffix('%')
                    ->visible(fn (Get $get): bool => $get('cubre_modo') === 'fijo')
                    ->required(fn (Get $get): bool => $get('cubre_modo') === 'fijo')
                    ->rule('regex:/^\d{1,2}(\.\d{1,2})?$/')
                    ->validationMessages(['regex' => 'Solo el número, de 0 a 99: 0, 20 o 25.5.'])
                    ->helperText('0 = precios y descuentos reales: lo escrito es el precio de todos, y la tercera y la cuarta edad reciben su descuento encima.'),

                DatePicker::make('vigencia_desde')
                    ->label('Vigente desde')
                    ->required()
                    ->default(now())
                    ->native(false)
                    ->displayFormat('d/m/Y')
                    ->helperText('Tiene que ser posterior a todos los márgenes que ya existen para ese tipo.'),

                CampoMayusculas::area('motivo')
                    ->label('Por qué')
                    ->required()
                    ->minLength(10)
                    ->rows(3)
                    ->helperText(
                        'Un margen sin explicación es un margen que nadie se anima a cambiar dos años '
                        .'después. Quedan los dos: el número y la razón.'
                    ),
            ])
            ->action(function (array $data, Action $action, FijadorDeMargenObjetivo $fijador): void {
                /** @var string $porcentaje */
                $porcentaje = $data['porcentaje'];

                /** @var string $motivo */
                $motivo = $data['motivo'];

                /** @var string|null $tipo */
                $tipo = $data['tipo_item'] ?? null;

                /** @var string $desde */
                $desde = $data['vigencia_desde'];

                try {
                    $margen = $fijador->fijar(
                        tipo: $tipo === null || $tipo === '' ? null : TipoItem::from($tipo),
                        fraccion: Decimal::de($porcentaje)->entre('100'),
                        motivo: $motivo,
                        desde: Carbon::parse($desde),
                        recargoEnvase: self::fraccionONula($data['recargo_envase'] ?? null),
                        recargoSuelta: self::fraccionONula($data['recargo_suelta'] ?? null),
                        cubreDescuento: match ($data['cubre_modo'] ?? 'igual') {
                            'todo'  => null,
                            'fijo'  => self::fraccionONula($data['cubre'] ?? null) ?? false,
                            default => false,
                        },
                    );
                } catch (MargenNoFijableException $e) {
                    Notification::make()
                        ->danger()
                        ->title('No se pudo fijar el margen')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();

                    /*
                     * `halt()` lanza una excepción de Filament, pero está
                     * declarado `void`: el `return` explícito es para que
                     * quede claro —al analizador y a quien lea— que abajo
                     * no se sigue.
                     */
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Margen fijado en '.$margen->fraccion()->comoPorcentaje())
                    ->body('Envase más chico +'.$margen->recargoEnvase()->comoPorcentaje()
                        .' · suelta +'.$margen->recargoSuelta()->comoPorcentaje()
                        .' · descuento de ley dentro del precio: '.LoQueCubreElPrecio::rotulo($margen->cubreDescuento())
                        .'. Rige desde el '.$margen->vigencia_desde->format('d/m/Y').'.')
                    ->send();
            });
    }

    /**
     * «Cambiar» en la fila de cada tipo: un solo porcentaje, en su lugar
     * (2-dic-2026).
     *
     * Mauricio: «no debe crearse uno nuevo, debe reemplazarse el
     * existente» y «solo debe haber un porcentaje; el resto no se ve
     * afectado por esto». La ventana pide únicamente cuánto del descuento
     * de ley va dentro del precio; el margen, los recargos y el porqué de
     * la fila quedan como estaban (`FijadorDeMargenObjetivo::cambiarLoQueCubre`).
     * Lo que explica cada precio de ayer ya está escrito en el precio mismo.
     */
    public static function cambiar(): Action
    {
        return Action::make('cambiarMargen')
            ->label('Cambiar')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->button()
            ->size('sm')
            ->modalHeading(fn (MargenObjetivo $record): string => $record->tipo_item?->etiqueta() ?? 'Todo lo demás')
            ->modalDescription('Rige desde ya. Los precios de farmacia de este tipo se recalculan solos en unos segundos.')
            ->modalWidth('md')
            ->modalSubmitActionLabel('Guardar')
            ->fillForm(function (MargenObjetivo $record): array {
                $cubre = $record->cubreDescuento();

                return ['cubre' => $cubre instanceof Decimal ? self::porciento($cubre) : null];
            })
            ->schema([
                TextInput::make('cubre')
                    ->label('Descuento de ley dentro del precio')
                    ->suffix('%')
                    ->placeholder('Todo el de ley')
                    ->autofocus()
                    ->rule('regex:/^\d{1,2}(\.\d{1,2})?$/')
                    ->validationMessages(['regex' => 'Solo el número, de 0 a 99: 0, 20 o 25.5.'])
                    ->helperText(
                        '0 = lo escrito en cada producto es el precio de todos, y la tercera y la cuarta edad '
                        .'reciben su descuento de verdad. Vacío = el precio sube para cubrir todo el descuento de ley.'
                    ),
            ])
            ->action(function (array $data, Action $action, MargenObjetivo $record, FijadorDeMargenObjetivo $fijador): void {
                try {
                    $margen = $fijador->cambiarLoQueCubre($record, self::fraccionONula($data['cubre'] ?? null));
                } catch (MargenNoFijableException $e) {
                    Notification::make()
                        ->danger()
                        ->title('No se guardó')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Descuento de ley dentro del precio: '.LoQueCubreElPrecio::rotulo($margen->cubreDescuento()))
                    ->body(LoQueCubreElPrecio::explicacion($margen->cubreDescuento()))
                    ->send();
            })
            ->visible(fn (MargenObjetivo $record): bool => $record->vigencia_hasta === null
                && Gate::allows('create', MargenObjetivo::class));
    }

    /**
     * Solo los tipos cuyo precio SE DERIVA del costo. Un honorario o una
     * estancia no se compran, así que un margen ahí no significa nada:
     * su precio se fija a mano en el tarifario (Ruta B del §4.1).
     *
     * @return array<string, string>
     */
    private static function tiposQueSeCompran(): array
    {
        return collect(TipoItem::cases())
            ->filter(fn (TipoItem $tipo): bool => $tipo->precioDerivadoDelCosto())
            ->mapWithKeys(fn (TipoItem $tipo): array => [$tipo->value => $tipo->etiqueta()])
            ->all();
    }

    private static function ejemplo(mixed $porcentaje): string
    {
        if (! is_string($porcentaje) || preg_match('/^\d{1,4}(\.\d{1,2})?$/', $porcentaje) !== 1) {
            return 'Es margen SOBRE EL COSTO: 120 % quiere decir que lo que costó L 10.00 tiene que dejar L 12.00.';
        }

        $ganancia = Decimal::de($porcentaje)->entre('100')->por('100')->redondeado(2);

        return "Lo que costó L 100.00 tendría que dejar L {$ganancia} de ganancia.";
    }

    /**
     * 1.2 → «120», para volver a poner un margen en el campo.
     */
    private static function porciento(Decimal $fraccion): string
    {
        $texto = $fraccion->por('100')->redondeado(2);

        return str_contains($texto, '.') ? rtrim(rtrim($texto, '0'), '.') : $texto;
    }

    /**
     * El porcentaje escrito, como fracción, o nulo si quedó vacío: nulo
     * le dice al fijador que conserve el recargo que ya tiene el tipo.
     */
    private static function fraccionONula(mixed $porcentaje): ?Decimal
    {
        if (! is_string($porcentaje) || preg_match('/^\d{1,3}(\.\d{1,2})?$/', $porcentaje) !== 1) {
            return null;
        }

        return Decimal::de($porcentaje)->entre('100');
    }
}
