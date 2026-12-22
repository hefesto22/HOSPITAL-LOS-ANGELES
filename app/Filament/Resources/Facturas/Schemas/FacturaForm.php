<?php

declare(strict_types=1);

namespace App\Filament\Resources\Facturas\Schemas;

use App\Domain\Enums\FormaDePago;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\Decimal;
use App\Filament\Schemas\Components\CampoMayusculas;
use App\Models\Convenio;
use App\Models\Factura;
use App\Services\FormasDeCobro;
use App\Support\FormularioDeCorreccion;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

/**
 * El formulario de «Editar factura» (ADR-0010).
 *
 * ⚠️ Ningún campo está atado a una relación: guardar no es un UPDATE de la
 * factura y sus renglones, es corregir los cargos de la cuenta. Lo llena y
 * lo lee `FormularioDeCorreccion`; lo aplica `EditorDeFactura`.
 */
final class FacturaForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            self::cliente(),
            self::renglones(),
            self::nuevos(),
            self::pago(),
            self::porQue(),
        ]);
    }

    private static function cliente(): Section
    {
        $tipos = [];

        foreach (ClienteDeFactura::tiposAceptados() as $tipo) {
            $tipos[$tipo->value] = $tipo->etiqueta();
        }

        return Section::make('A nombre de quién')
            ->columns(3)
            ->schema([
                CampoMayusculas::make('cliente_nombre')
                    ->label('Cliente')
                    ->required()
                    ->minLength(3)
                    ->maxLength(200),

                /*
                 * Con seguro, el RTN sale de «Seguros y convenios» y no se
                 * teclea: lo pone el motor, igual que al emitir.
                 */
                Select::make('cliente_documento_tipo')
                    ->label('Documento')
                    ->options($tipos)
                    ->native(false)
                    ->requiredWith('cliente_documento')
                    ->disabled(fn (Factura $record): bool => self::esDelSeguro($record))
                    ->dehydrated(),

                TextInput::make('cliente_documento')
                    ->label('Número')
                    ->maxLength(20)
                    ->disabled(fn (Factura $record): bool => self::esDelSeguro($record))
                    ->dehydrated()
                    ->helperText(fn (Factura $record): ?string => self::esDelSeguro($record)
                        ? 'Es el RTN del seguro. Si está mal, corregilo en Seguros y convenios.'
                        : null),

                CampoMayusculas::make('cliente_direccion')->label('Dirección')->maxLength(250)->columnSpan(2),
                TextInput::make('cliente_telefono')->label('Teléfono')->maxLength(30),

                CampoMayusculas::make('cliente_orden_exenta')->label('Orden de compra exenta')->maxLength(40),
                CampoMayusculas::make('cliente_constancia_exonerado')->label('Constancia de exonerado')->maxLength(40),
                CampoMayusculas::make('cliente_registro_sag')->label('Registro SAG')->maxLength(40),
            ]);
    }

    private static function renglones(): Section
    {
        return Section::make('Lo que ya está en la factura')
            ->description('Quitar o cambiar un renglón también corrige la cuenta del paciente, la existencia y el honorario del médico.')
            ->schema([
                TextEntry::make('paquetes')
                    ->label('Cirugía presupuestada')
                    ->state(fn (Factura $record): array => FormularioDeCorreccion::paquetes($record))
                    ->listWithLineBreaks()
                    ->helperText('No se cambia desde acá: su precio sale del presupuesto.')
                    ->visible(fn (Factura $record): bool => FormularioDeCorreccion::paquetes($record) !== []),

                Repeater::make('renglones')
                    ->hiddenLabel()
                    ->addable(false)
                    ->reorderable(false)
                    ->table([
                        TableColumn::make('Renglón')->width('30%'),
                        TableColumn::make('Cantidad')->width('11%')->markAsRequired(),
                        TableColumn::make('Precio')->width('15%')->markAsRequired(),
                        TableColumn::make('Descuento')->width('14%'),
                        TableColumn::make('Impuesto')->width('16%')->markAsRequired(),
                        TableColumn::make('Total')->width('14%'),
                    ])
                    ->schema([
                        Hidden::make('cargo_id'),
                        Hidden::make('ley'),

                        TextEntry::make('descripcion')->hiddenLabel(),

                        self::numero('cantidad')
                            ->afterStateUpdated(fn (Get $get, Set $set, mixed $state, mixed $old): mixed => self::moverLaRebaja($get, $set, $old, $state)),

                        self::numero('precio')
                            ->prefix('L')
                            ->afterStateUpdated(fn (Get $get, Set $set, mixed $state, mixed $old): mixed => self::moverLaRebaja($get, $set, $old, $state)),

                        self::numero('descuento')->prefix('L')->required(false),

                        Select::make('regimen_isv')
                            ->hiddenLabel()
                            ->options(FormularioDeCorreccion::regimenes())
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->live(),

                        TextEntry::make('importe')
                            ->hiddenLabel()
                            ->state(fn (Get $get): string => self::lempiras(FormularioDeCorreccion::importe(
                                $get('cantidad'),
                                $get('precio'),
                                $get('descuento'),
                                $get('ley'),
                                $get('regimen_isv'),
                            )))
                            ->belowContent(fn (Get $get): ?string => is_numeric($get('ley')) && (float) $get('ley') > 0
                                ? 'con el descuento de ley'
                                : null),
                    ]),
            ]);
    }

    private static function nuevos(): Section
    {
        return Section::make('Agregar renglones')
            ->description('Entran con la fecha de la factura, y salen del estante si son de farmacia.')
            ->schema([
                Repeater::make('nuevos')
                    ->hiddenLabel()
                    ->defaultItems(0)
                    ->addActionLabel('Agregar un renglón')
                    ->reorderable(false)
                    ->columns(6)
                    ->schema([
                        Select::make('item_id')
                            ->label('Producto o servicio')
                            ->required()
                            ->native(false)
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => FormularioDeCorreccion::buscarItems($search))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => FormularioDeCorreccion::item($value)?->etiqueta())
                            ->live()
                            ->afterStateUpdated(function (Set $set, mixed $state): void {
                                $item = FormularioDeCorreccion::item($state);

                                $set('forma', $item === null ? null : FormasDeCobro::SUELTA);
                                $set('regimen_isv', $item?->regimen_isv->value);
                                $set('almacen_id', null);
                                $set('medico_id', null);
                                $set('precio', null);
                            })
                            ->columnSpan(3),

                        Select::make('forma')
                            ->label('¿Cómo se le agrega?')
                            ->options(fn (Get $get): array => FormularioDeCorreccion::formas(FormularioDeCorreccion::item($get('item_id'))))
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->visible(fn (Get $get): bool => count(FormularioDeCorreccion::formas(FormularioDeCorreccion::item($get('item_id')))) > 1),

                        Select::make('almacen_id')
                            ->label('¿De qué estante?')
                            ->options(fn (Get $get, Factura $record): array => FormularioDeCorreccion::estantes(
                                FormularioDeCorreccion::item($get('item_id')),
                                $record->sede_id,
                            ))
                            ->native(false)
                            ->placeholder('Elegí')
                            ->required(fn (Get $get): bool => FormularioDeCorreccion::item($get('item_id'))?->tieneStockInfinito() === false)
                            ->visible(fn (Get $get): bool => FormularioDeCorreccion::item($get('item_id'))?->mueveInventario() === true)
                            ->columnSpan(2),

                        Select::make('medico_id')
                            ->label('¿De qué médico es?')
                            ->options(fn (): array => FormularioDeCorreccion::medicos())
                            ->native(false)
                            ->searchable()
                            ->required(fn (Get $get): bool => FormularioDeCorreccion::item($get('item_id'))?->aceptaSinMedico() === false)
                            ->visible(fn (Get $get): bool => FormularioDeCorreccion::pideMedico(FormularioDeCorreccion::item($get('item_id'))))
                            ->columnSpan(3),

                        self::numero('cantidad')->hiddenLabel(false)->label('Cantidad')->default('1'),

                        self::numero('precio')
                            ->hiddenLabel(false)
                            ->label('Precio')
                            ->prefix('L')
                            ->required(false)
                            ->placeholder('El del tarifario'),

                        self::numero('descuento')->hiddenLabel(false)->label('Descuento')->prefix('L')->required(false),

                        Select::make('regimen_isv')
                            ->label('Impuesto')
                            ->options(FormularioDeCorreccion::regimenes())
                            ->native(false)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->columnSpan(2),
                    ]),
            ]);
    }

    private static function pago(): Section
    {
        return Section::make('Quién paga la diferencia')
            ->description('Solo si el total cambió. Apretá «Calcular» para ver cuánto falta o sobra.')
            ->columns(3)
            ->schema([
                TextInput::make('cubre_el_seguro')
                    ->label('El seguro cubre')
                    ->prefix('L')
                    ->inputMode('decimal')
                    ->placeholder('Como estaba')
                    ->helperText('Todo lo que pone en esta factura. Vacío, se reparte como hasta ahora.')
                    ->visible(fn (Factura $record): bool => self::pagador($record)?->tipo->pagaUnTercero() === true),

                Select::make('cobrar_con')
                    ->label('El paciente paga la diferencia con')
                    ->options(FormaDePago::paraSelector())
                    ->native(false)
                    ->placeholder('No hay diferencia')
                    ->helperText('Deja un recibo en el turno de caja abierto.')
                    ->live(),

                Select::make('banco')
                    ->label('¿A qué banco?')
                    ->options(FormularioDeCorreccion::bancos())
                    ->native(false)
                    ->required()
                    ->visible(fn (Get $get): bool => $get('cobrar_con') === FormaDePago::Transferencia->value),
            ]);
    }

    private static function porQue(): Section
    {
        return Section::make('Por qué se corrige')
            ->schema([
                CampoMayusculas::area('nota')
                    ->label('Nota que se imprime en la factura')
                    ->rows(2)
                    ->maxLength(200),

                CampoMayusculas::area('motivo')
                    ->label('Motivo de la corrección')
                    ->helperText('Queda en el historial con tu nombre. No se imprime.')
                    ->required()
                    ->minLength(10)
                    ->maxLength(300)
                    ->rows(2),

                Checkbox::make('papel_en_el_hospital')
                    ->label('Esta factura no se le ha entregado a nadie, o recuperé el papel y lo voy a destruir')
                    ->accepted()
                    ->validationMessages([
                        'accepted' => 'Si el papel ya está afuera, no se edita: habría dos facturas distintas con el mismo número.',
                    ]),
            ]);
    }

    private static function numero(string $nombre): TextInput
    {
        return TextInput::make($nombre)
            ->hiddenLabel()
            ->inputMode('decimal')
            ->required()
            ->live(onBlur: true);
    }

    private static function moverLaRebaja(Get $get, Set $set, mixed $antes, mixed $ahora): mixed
    {
        $rebaja = FormularioDeCorreccion::rebajaEnProporcion($get('descuento'), $antes, $ahora);

        if ($rebaja !== null) {
            $set('descuento', $rebaja);
        }

        return null;
    }

    private static function pagador(Factura $factura): ?Convenio
    {
        return $factura->convenio_id === null ? null : $factura->convenio;
    }

    private static function esDelSeguro(Factura $factura): bool
    {
        return self::pagador($factura)?->tipo->facturaANombreDelSeguro() === true;
    }

    private static function lempiras(?Decimal $monto): string
    {
        return $monto === null ? '—' : 'L '.number_format((float) $monto->redondeado(2), 2);
    }
}
