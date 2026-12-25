<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Enums\FormaDePago;
use App\Domain\Enums\Genero;
use App\Domain\Enums\RubroDeDescuento;
use App\Domain\Enums\SexoBiologico;
use App\Domain\Enums\TipoEncuentro;
use App\Domain\Enums\TipoIdentificador;
use App\Domain\Enums\TipoItem;
use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\ClienteDeFactura;
use App\Domain\ValueObjects\DatosDePaciente;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\DocumentoDeIdentidad;
use App\Domain\ValueObjects\LineaDeCargo;
use App\Domain\ValueObjects\MedioDePago;
use App\Domain\ValueObjects\RenglonDeCuenta;
use App\Models\Convenio;
use App\Models\Cuenta;
use App\Models\Factura;
use App\Models\Item;
use App\Models\Medico;
use App\Models\Persona;
use App\Models\PersonaIdentificador;
use App\Models\Sede;
use App\Models\Tarifario;
use App\Models\TurnoDeCaja;
use App\Models\User;
use App\Services\AbridorDeEncuentro;
use App\Services\AbridorDeTurnoDeCaja;
use App\Services\AnuladorDeCargo;
use App\Services\AplicadorDeDescuentoDeFarmacia;
use App\Services\AplicadorDeDescuentoDeLaCuenta;
use App\Services\EmisorDeFactura;
use App\Services\ReceptorDeAbono;
use App\Services\RegistradorDeAutorizacion;
use App\Services\RegistradorDeCargo;
use App\Services\RegistradorDePacientes;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as ColeccionDeModelos;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Nueve facturas del 3, 4 y 5 de diciembre de 2026, para probar la
 * edición de las de seguro (ADR-0010): cada día una del Hospital Militar,
 * una de PALIG y una de contado, con edades y descuentos distintos.
 *
 * Y seis de seguro con fecha de hoy, como salen en la vida real: unas
 * cosas las cubre el seguro y otras —medicamentos, materiales, lo que no
 * está en su lista— las paga el paciente como copago.
 *
 * Y otras seis iguales que ya salieron con descuento: de farmacia, de
 * servicios, de honorarios o de los tres, solos o encima del de ley.
 *
 *     php artisan db:seed --class=FacturasDePruebaSeeder
 *
 * 🔴 NUNCA EN PRODUCCIÓN: son pacientes inventados y facturas con fecha
 * atrasada. Se niega solo, y exige el rango de CAI de prueba.
 *
 * Pasa por los mismos servicios que la pantalla, con el reloj puesto en
 * ese día. Se puede correr de nuevo: al paciente que ya tiene factura no
 * se le hace otra, así que lo que se haya corregido queda como está.
 */
class FacturasDePruebaSeeder extends Seeder
{
    private const SEDE = 'HLA';

    /** El de `RangoCaiDePruebaSeeder`: con cualquier otro, no se emite nada. */
    private const CAI_DE_PRUEBA = 'AAAAAA-BBBBBB-CCCCCC-DDDDDD-EEEEEE-FF';

    private const CONTADO = Convenio::CODIGO_CONTADO;

    /**
     * Cuándo, quién paga, DNI, nombre, nacimiento, sexo, renglones y qué
     * descuento de servicios lleva: «10%», «L50» o ninguno.
     *
     * Los DNI usan el correlativo 9100N, que no choca con los 9000N de
     * `CuentasDePruebaSeeder` ni con uno real.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: SexoBiologico, 6: int, 7: string|null}>
     */
    private const FACTURAS = [
        ['2026-12-03 09:20', 'MILITAR', '0401198891001', 'KAREN|SOFIA|ALVARADO|MEJIA', '1988-02-11', SexoBiologico::Femenino, 3, null],
        ['2026-12-03 11:45', 'PALIG', '0401195791002', 'OSCAR|RENE|PORTILLO|CHINCHILLA', '1957-06-24', SexoBiologico::Masculino, 4, null],
        ['2026-12-03 15:10', self::CONTADO, '0401199591003', 'DANIELA|MARIA|ROSA|ZALDIVAR', '1995-09-03', SexoBiologico::Femenino, 2, '10%'],

        ['2026-12-04 08:35', 'MILITAR', '0401195391004', 'JULIO|CESAR|CABALLERO|LARA', '1953-04-17', SexoBiologico::Masculino, 4, '10%'],
        ['2026-12-04 12:05', 'PALIG', '0401199091005', 'PATRICIA|ISABEL|MURILLO|DUBON', '1990-12-29', SexoBiologico::Femenino, 3, 'L50'],
        ['2026-12-04 17:25', self::CONTADO, '0401194091006', 'TOMAS|ALBERTO|ERAZO|VASQUEZ', '1940-01-08', SexoBiologico::Masculino, 3, null],

        ['2026-12-05 09:50', 'MILITAR', '0401200191007', 'EDWIN|JOSUE|TROCHEZ|RIVERA', '2001-08-19', SexoBiologico::Masculino, 2, null],
        ['2026-12-05 13:30', 'PALIG', '0401193891008', 'BLANCA|ROSA|SANTOS|FAJARDO', '1938-10-05', SexoBiologico::Femenino, 5, null],
        ['2026-12-05 16:15', self::CONTADO, '0401197991009', 'MARVIN|LEONEL|PAZ|AGUILAR', '1979-03-30', SexoBiologico::Masculino, 3, 'L50'],
    ];

    /**
     * Las mezcladas: quién paga, DNI, nombre, nacimiento, sexo, cuántos
     * renglones cubre el seguro, cuántos no, cuánto autorizó de lo suyo,
     * los descuentos y cuántos honorarios lleva aparte.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: SexoBiologico, 5: int, 6: int, 7: string, 8: array<string, string>, 9: int}>
     */
    private const MEZCLADAS = [
        ['MILITAR', '0401199191010', 'WENDY|CAROLINA|PINEDA|ORELLANA', '1991-05-12', SexoBiologico::Femenino, 3, 2, '1', [], 0],
        ['PALIG', '0401198291011', 'HECTOR|MANUEL|DUARTE|SAGASTUME', '1982-11-02', SexoBiologico::Masculino, 3, 3, '1', [], 0],
        ['MILITAR', '0401195591012', 'RAMON|ANTONIO|CHINCHILLA|PERDOMO', '1955-03-21', SexoBiologico::Masculino, 4, 2, '1', [], 0],
        ['PALIG', '0401199791013', 'ANDREA|NICOLE|BUESO|TABORA', '1997-07-30', SexoBiologico::Femenino, 2, 2, '0.80', [], 0],
        ['MILITAR', '0401197491014', 'GLADIS|MARINA|VILLEDA|ROBLES', '1974-01-16', SexoBiologico::Femenino, 1, 4, '1', [], 0],
        ['PALIG', '0401194391015', 'ERNESTO|JAVIER|MEJIA|AREVALO', '1943-09-08', SexoBiologico::Masculino, 3, 2, '1', ['servicios' => '10%'], 0],

        /* Con descuento: uno solo, en porcentaje o en lempiras; los tres; y encima del de tercera y cuarta edad. */
        ['MILITAR', '0401198891016', 'LILIAN|PATRICIA|GUERRA|ESPINOZA', '1988-04-09', SexoBiologico::Femenino, 3, 3, '1', ['farmacia' => '15%'], 0],
        ['PALIG', '0401198191017', 'CARLOS|EDUARDO|RAPALO|LEIVA', '1981-10-27', SexoBiologico::Masculino, 3, 3, '1', ['servicios' => 'L100'], 0],
        ['MILITAR', '0401197691018', 'NORMA|LETICIA|CALIX|FUNES', '1976-06-14', SexoBiologico::Femenino, 2, 3, '1', ['farmacia' => '10%', 'servicios' => '15%', 'honorarios' => '5%'], 1],
        ['PALIG', '0401195891019', 'JOSE|HUMBERTO|TEJADA|PINTO', '1958-02-03', SexoBiologico::Masculino, 3, 3, '1', ['servicios' => '10%'], 0],
        ['MILITAR', '0401194291020', 'ROSA|EMILIA|BARAHONA|DIAZ', '1942-12-18', SexoBiologico::Femenino, 2, 3, '1', ['servicios' => '5%', 'honorarios' => 'L50'], 1],
        ['PALIG', '0401199391021', 'KEVIN|ALEXANDER|MADRID|SOLIS', '1993-08-22', SexoBiologico::Masculino, 2, 3, '0.80', ['farmacia' => '20%', 'servicios' => 'L50'], 0],
    ];

    public function run(): void
    {
        if (App::isProduction()) {
            $this->command?->error('✗ No. Son facturas inventadas con fecha atrasada, y esto es producción.');

            return;
        }

        $sede = Sede::query()->where('codigo', self::SEDE)->first();
        $quien = $this->quienFactura();

        if (! $sede instanceof Sede || ! $quien instanceof User) {
            $this->command?->error('✗ Falta la sede HLA o un usuario super admin activo.');

            return;
        }

        $this->call(RangoCaiDePruebaSeeder::class);

        if (! $this->elRangoEsDePrueba($sede)) {
            $this->command?->error('✗ El rango de CAI activo no es el de prueba: no se emite nada con uno que puede ser real.');

            return;
        }

        $relojDeAntes = Carbon::getTestNow();

        try {
            foreach (self::FACTURAS as $i => $caso) {
                Carbon::setTestNow(Carbon::parse($caso[0], config('app.timezone')));
                $this->facturar($caso, $i, $sede, $quien);
            }
        } finally {
            Carbon::setTestNow($relojDeAntes);
        }

        $this->soloLoDeSuLista();

        foreach (self::MEZCLADAS as $i => $caso) {
            $this->facturarMezclada($caso, count(self::FACTURAS) + $i, $sede, $quien);
        }
    }

    /**
     * El seguro cubre lo que está en su lista de precios. Con «Cubre lo
     * que no tiene precio propio» encendido, todo sale como cubierto y no
     * hay nada que mezclar.
     */
    private function soloLoDeSuLista(): void
    {
        $encendidos = Convenio::query()
            ->whereIn('codigo', array_unique(array_column(self::MEZCLADAS, 0)))
            ->where('cubre_por_defecto', true)
            ->get();

        foreach ($encendidos as $convenio) {
            $convenio->update(['cubre_por_defecto' => false]);
            $this->command?->warn("  · {$convenio->nombre}: se apagó «Cubre lo que no tiene precio propio». Lo que no está en su lista lo paga el paciente.");
        }
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: string, 4: SexoBiologico, 5: int, 6: int, 7: string, 8: array<string, string>, 9: int} $caso
     */
    private function facturarMezclada(array $caso, int $i, Sede $sede, User $quien): void
    {
        [$pagador, $dni, $nombres, $nacimiento, $sexo, $cubiertos, $sinCubrir, $autoriza, $descuentos, $honorarios] = $caso;

        $fuera = $this->loQueNoEstaEnLaListaDe($pagador);

        /* Sin nada que mezclar no se hace: con el catálogo cargado, se corre de nuevo. */
        if ($fuera->isEmpty()) {
            $this->command?->warn('  ⚠ '.str_replace('|', ' ', $nombres).": no se facturó — en el catálogo no hay nada con precio fuera de la lista de {$pagador}.");

            return;
        }

        $this->hacerla($pagador, $dni, $nombres, function (?Persona $persona, Convenio $convenio) use ($fuera, $dni, $nombres, $nacimiento, $sexo, $cubiertos, $sinCubrir, $autoriza, $descuentos, $honorarios, $i, $sede, $quien): Factura {
            $cuenta = $this->abrirLaCuenta($persona, $dni, $nombres, $nacimiento, $sexo, $convenio, $i, $sede);
            $this->poner($cuenta, $this->loQueCobra($convenio, now(), '50')->where('tipo', TipoItem::Honorario)->values(), $honorarios, $i, loCubre: true);
            $this->cargarle($cuenta, $convenio, $cubiertos, $i);
            $this->cargarleLoQueNoCubre($cuenta, $fuera, $sinCubrir, $i);
            $this->descontarle($cuenta->refresh(), $descuentos, $quien);

            return $this->conSeguro($cuenta->refresh(), $convenio, $quien, $autoriza, $sede);
        });
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string, 5: SexoBiologico, 6: int, 7: string|null} $caso
     */
    private function facturar(array $caso, int $i, Sede $sede, User $quien): void
    {
        [, $pagador, $dni, $nombres, $nacimiento, $sexo, $renglones, $descuento] = $caso;

        $this->hacerla($pagador, $dni, $nombres, function (?Persona $persona, Convenio $convenio) use ($dni, $nombres, $nacimiento, $sexo, $renglones, $descuento, $i, $sede, $quien): Factura {
            $cuenta = $this->abrirLaCuenta($persona, $dni, $nombres, $nacimiento, $sexo, $convenio, $i, $sede);
            $this->cargarle($cuenta, $convenio, $renglones, $i);
            $this->descontarle($cuenta->refresh(), $descuento === null ? [] : ['servicios' => $descuento], $quien);

            return $convenio->tipo->pagaUnTercero()
                ? $this->conSeguro($cuenta->refresh(), $convenio, $quien, '1', $sede)
                : $this->deContado($cuenta->refresh(), $sede, $quien);
        });
    }

    /**
     * @param Closure(?Persona, Convenio): Factura $como
     */
    private function hacerla(string $pagador, string $dni, string $nombres, Closure $como): void
    {
        $nombre = str_replace('|', ' ', $nombres);
        $persona = $this->personaConDni($dni);

        if ($persona instanceof Persona && Factura::query()->deTodasLasSedes()->where('persona_id', $persona->id)->exists()) {
            $this->command?->comment("  · {$nombre}: ya tiene su factura, se deja como está.");

            return;
        }

        $convenio = Convenio::query()->where('codigo', $pagador)->first();

        if (! $convenio instanceof Convenio) {
            $this->command?->warn("  ⚠ {$nombre}: falta el convenio {$pagador}.");

            return;
        }

        try {
            $factura = DB::transaction(static fn (): Factura => $como($persona, $convenio));
        } catch (SihlaException $e) {
            $this->command?->warn("  ⚠ {$nombre} ({$convenio->nombre}): no se facturó — {$e->getMessage()}");

            return;
        }

        $total = Decimal::de($factura->total);
        $delSeguro = Decimal::de($factura->a_cargo_del_seguro);
        $copago = $total->restar($delSeguro);

        $this->command?->info(
            "  ✓ {$factura->numero} · {$factura->emitida_en->format('d/m/Y H:i')} · {$nombre} · {$convenio->nombre} · L "
            .number_format((float) $total->redondeado(2), 2)
            .($delSeguro->mayorQue('0') && $copago->mayorQue('0')
                ? ' (seguro L '.number_format((float) $delSeguro->redondeado(2), 2).', copago L '.number_format((float) $copago->redondeado(2), 2).')'
                : '')
        );
    }

    private function abrirLaCuenta(
        ?Persona $persona,
        string $dni,
        string $nombres,
        string $nacimiento,
        SexoBiologico $sexo,
        Convenio $convenio,
        int $i,
        Sede $sede,
    ): Cuenta {
        $pacientes = app(RegistradorDePacientes::class);
        [$primero, $segundo, $apellido, $segundoApellido] = explode('|', $nombres);

        $expediente = $persona instanceof Persona
            ? $pacientes->abrirExpedienteEn($persona, $sede)
            : $pacientes->registrar(new DatosDePaciente(
                primerNombre: $primero,
                primerApellido: $apellido,
                segundoNombre: $segundo,
                segundoApellido: $segundoApellido,
                sexoBiologico: $sexo,
                genero: $sexo === SexoBiologico::Femenino ? Genero::Femenino : Genero::Masculino,
                fechaNacimiento: Carbon::parse($nacimiento),
                documentos: [new DocumentoDeIdentidad(TipoIdentificador::Dni, $dni, 'HN', esPrincipal: true)],
            ), $sede);

        return app(AbridorDeEncuentro::class)->abrir(
            persona: $persona ?? Persona::query()->findOrFail($expediente->persona_id),
            expediente: $expediente,
            tipo: TipoEncuentro::Ambulatorio,
            convenio: $convenio,
            sede: $sede,
            motivo: 'FACTURA DE PRUEBA',
            numeroPoliza: $convenio->tipo->pagaUnTercero() ? 'PRUEBA-2026-9100'.($i + 1) : null,
        );
    }

    /**
     * Servicios del tarifario de ese pagador. Lo que el seguro no cubre no
     * se carga acá: eso lo pone `cargarleLoQueNoCubre()`.
     */
    private function cargarle(Cuenta $cuenta, Convenio $convenio, int $cuantos, int $i): void
    {
        /*
         * De L 50 para arriba si alcanza: los de L 10 son el precio de
         * lista sin definir. De contado puede no haber otros.
         */
        $items = $this->loQueCobra($convenio, now(), '50');
        $items = $items->count() < $cuantos ? $this->loQueCobra($convenio, now(), '1') : $items;
        $this->poner($cuenta, $items, $cuantos, $i, loCubre: true);
    }

    /**
     * Lo que sí tiene precio en el hospital y no en la lista del seguro.
     * De farmacia solo con stock infinito: el estante no se toca.
     *
     * @return ColeccionDeModelos<int, Item>
     */
    private function loQueNoEstaEnLaListaDe(string $pagador): ColeccionDeModelos
    {
        $suLista = Tarifario::query()
            ->vigentesEn(now())
            ->whereIn('convenio_id', Convenio::query()->where('codigo', $pagador)->select('id'))
            ->select('item_id');

        return Item::query()
            ->vigentesEn(now())
            ->whereNotIn('tipo', [TipoItem::Paquete->value, TipoItem::Honorario->value])
            ->where(static fn (Builder $consulta): Builder => $consulta->where('se_almacena', false)->orWhere('stock_infinito', true))
            ->whereIn('id', Tarifario::query()->vigentesEn(now())->whereNull('convenio_id')->whereBetween('precio', ['1', '3000'])->select('item_id'))
            ->whereNotIn('id', $suLista)
            ->orderBy('codigo')
            ->get();
    }

    /**
     * Primero medicamentos y materiales, que es lo que más pasa, y
     * después servicios.
     *
     * @param ColeccionDeModelos<int, Item> $fuera
     */
    private function cargarleLoQueNoCubre(Cuenta $cuenta, ColeccionDeModelos $fuera, int $cuantos, int $i): void
    {
        [$farmacia, $servicios] = $fuera->partition(static fn (Item $item): bool => $item->se_almacena);

        $puestos = $this->poner($cuenta, $farmacia->values(), max(1, $cuantos - 1), $i, loCubre: false);
        $puestos += $this->poner($cuenta, $servicios->values(), $cuantos - $puestos, $i, loCubre: false);
        $this->poner($cuenta, $farmacia->values(), $cuantos - $puestos, $i, loCubre: false);
    }

    /**
     * @param ColeccionDeModelos<int, Item> $items
     *
     * @return int cuántos renglones puso
     */
    private function poner(Cuenta $cuenta, ColeccionDeModelos $items, int $cuantos, int $i, bool $loCubre): int
    {
        $convenio = $cuenta->convenio;
        $total = $items->count();
        $medico = Medico::query()->vigentes()->orderBy('id')->first();
        $puestos = 0;

        /* De tres en tres; si el total es múltiplo de tres, cada vuelta arranca uno más allá, o repetiría siempre los mismos. */
        $corrido = $total % 3 === 0 ? 1 : 0;

        for ($paso = 0; $paso < $total && $puestos < $cuantos; $paso++) {
            /* Cada factura arranca en otro punto del catálogo: que no digan todas lo mismo. */
            $item = $items->get(($i * 7 + $paso * 3 + $corrido * intdiv($paso * 3, $total)) % $total);

            if (! $item instanceof Item || $cuenta->cargos()->where('item_id', $item->id)->exists()) {
                continue;
            }

            try {
                $cargos = app(RegistradorDeCargo::class)->registrar($cuenta, new LineaDeCargo(
                    item: $item,
                    cantidad: Decimal::de($puestos === 0 && $item->tipo !== TipoItem::Honorario ? '2' : '1'),
                    claveIdempotencia: (string) Str::uuid(),
                    medicoId: $item->tipo === TipoItem::Honorario && ! $item->esHonorarioDelPersonal() ? $medico?->id : null,
                ));
            } catch (SihlaException) {
                continue;
            }

            if ($convenio->tipo->pagaUnTercero() && RenglonDeCuenta::de($cargos)->noLoCubreElSeguro() === $loCubre) {
                foreach ($cargos as $cargo) {
                    app(AnuladorDeCargo::class)->anular($cargo, 'No es de los de esta factura de prueba');
                }

                continue;
            }

            $puestos++;
        }

        return $puestos;
    }

    /**
     * @return ColeccionDeModelos<int, Item>
     */
    private function loQueCobra(Convenio $convenio, CarbonInterface $fecha, string $desde): ColeccionDeModelos
    {
        $conPrecio = Tarifario::query()
            ->vigentesEn($fecha)
            ->where(static function (Builder $consulta) use ($convenio): void {
                $consulta->where('convenio_id', $convenio->id);

                if (! $convenio->tipo->pagaUnTercero()) {
                    $consulta->orWhereNull('convenio_id');
                }
            })
            ->whereBetween('precio', [$desde, '3000'])
            ->select('item_id');

        return Item::query()
            ->vigentesEn($fecha)
            ->where('se_almacena', false)
            ->where('tipo', '<>', TipoItem::Paquete->value)
            ->whereIn('id', $conPrecio)
            ->orderBy('codigo')
            ->get();
    }

    /**
     * Los mismos tres de la cuenta, por los mismos servicios. Lo que pase
     * del tope queda en el tope.
     *
     * @param array<string, string> $descuentos de qué y cuánto: «10%» o «L50»
     */
    private function descontarle(Cuenta $cuenta, array $descuentos, User $quien): void
    {
        foreach ($descuentos as $deQue => $cuanto) {
            $enPorcentaje = str_ends_with($cuanto, '%');
            $numero = Decimal::de(trim($cuanto, 'L%'));
            $numero = $enPorcentaje ? $numero->entre('100') : $numero;

            $rubro = RubroDeDescuento::tryFrom($deQue);

            $rubro instanceof RubroDeDescuento
                ? $this->descontarleElRubro($cuenta, $rubro, $numero, $enPorcentaje, $quien)
                : $this->descontarleLoDeFarmacia($cuenta, $numero, $quien);

            $cuenta->refresh();
        }
    }

    private function descontarleElRubro(Cuenta $cuenta, RubroDeDescuento $rubro, Decimal $numero, bool $enPorcentaje, User $quien): void
    {
        $aplicador = app(AplicadorDeDescuentoDeLaCuenta::class);

        if ($aplicador->lineasDe($cuenta, $rubro)->isEmpty()
            || (! $enPorcentaje && ! $aplicador->maximoEnLempiras($cuenta, $rubro)->mayorQue($numero))) {
            return;
        }

        $aplicador->fijar(
            cuenta: $cuenta,
            rubro: $rubro,
            fraccion: $enPorcentaje ? $numero : null,
            monto: $enPorcentaje ? null : $numero,
            motivo: 'DESCUENTO DE PRUEBA',
            quien: $quien->id,
        );
    }

    private function descontarleLoDeFarmacia(Cuenta $cuenta, Decimal $fraccion, User $quien): void
    {
        $aplicador = app(AplicadorDeDescuentoDeFarmacia::class);
        $tope = $aplicador->tope($cuenta);

        if (! $aplicador->alcanzaAAlgo($cuenta) || ! $tope->mayorQue('0')) {
            return;
        }

        $cuenta->forceFill([
            'descuento_hospital'        => ($fraccion->mayorQue($tope) ? $tope : $fraccion)->redondeado(4),
            'motivo_descuento_hospital' => 'DESCUENTO DE PRUEBA',
            'descuento_hospital_por'    => $quien->id,
            'descuento_hospital_en'     => now(),
        ])->save();

        $aplicador->rehacer($cuenta, $aplicador->porRehacer($cuenta));
    }

    /** Si algo queda para el paciente, lo paga antes de que salga la factura. */
    private function conSeguro(Cuenta $cuenta, Convenio $convenio, User $quien, string $autoriza, Sede $sede): Factura
    {
        app(RegistradorDeAutorizacion::class)->registrar($cuenta, Decimal::de($autoriza), null, $quien);

        $cliente = new ClienteDeFactura($convenio->nombre, $convenio->rtn, $convenio->rtn === null ? null : TipoIdentificador::Rtn);

        return $this->cobrarYEmitir($cuenta->refresh(), $cliente, $sede, $quien);
    }

    private function deContado(Cuenta $cuenta, Sede $sede, User $quien): Factura
    {
        return $this->cobrarYEmitir($cuenta, ClienteDeFactura::consumidorFinal(), $sede, $quien);
    }

    /**
     * Si el paciente paga algo, entra en el turno abierto. Si no hay, abre
     * uno y lo cierra ahí mismo. Con fecha atrasada nunca usa el abierto:
     * la caja de hoy no recibe plata de hace semanas, y esa factura no se
     * hace y se dice.
     */
    private function cobrarYEmitir(Cuenta $cuenta, ClienteDeFactura $cliente, Sede $sede, User $quien): Factura
    {
        $debe = $cuenta->saldoPendienteDelPaciente();

        if (! $debe->mayorQue('0')) {
            return app(EmisorDeFactura::class)->emitir($cuenta, $cliente, $quien->id);
        }

        $turnos = app(AbridorDeTurnoDeCaja::class);
        $abierto = Carbon::hasTestNow() ? null : $turnos->elQueOpera($quien, $sede);
        $propio = $abierto instanceof TurnoDeCaja ? null : $turnos->abrir($quien, $sede, Decimal::de('500'));

        app(ReceptorDeAbono::class)->recibir(
            cuenta: $cuenta,
            medios: [new MedioDePago(FormaDePago::Efectivo, $debe)],
            quienRecibe: $quien,
        );

        $factura = app(EmisorDeFactura::class)->emitir($cuenta->refresh(), $cliente, $quien->id);

        if ($propio instanceof TurnoDeCaja) {
            $turno = TurnoDeCaja::query()->findOrFail($propio->id);
            $turnos->cerrar($turno, $turno->efectivoEsperado(), 'TURNO DE PRUEBA', $quien->id, Decimal::cero());
        }

        return $factura;
    }

    private function elRangoEsDePrueba(Sede $sede): bool
    {
        $activos = DB::table('rangos_cai')
            ->where('sede_id', $sede->id)
            ->where('tipo', 'factura')
            ->where('activo', true)
            ->pluck('cai');

        return $activos->count() === 1 && $activos->first() === self::CAI_DE_PRUEBA;
    }

    private function personaConDni(string $dni): ?Persona
    {
        $identificador = PersonaIdentificador::query()->deNumero(TipoIdentificador::Dni, $dni)->first();

        return $identificador instanceof PersonaIdentificador ? $identificador->persona : null;
    }

    private function quienFactura(): ?User
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', static fn (Builder $roles): Builder => $roles->where('name', 'super_admin'))
            ->orderBy('id')
            ->first();
    }
}
