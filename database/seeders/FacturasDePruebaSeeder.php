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
use App\Services\AplicadorDeDescuentoDeLaCuenta;
use App\Services\EmisorDeFactura;
use App\Services\ReceptorDeAbono;
use App\Services\RegistradorDeAutorizacion;
use App\Services\RegistradorDeCargo;
use App\Services\RegistradorDePacientes;
use Carbon\CarbonInterface;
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
    }

    /**
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string, 5: SexoBiologico, 6: int, 7: string|null} $caso
     */
    private function facturar(array $caso, int $i, Sede $sede, User $quien): void
    {
        [, $pagador, $dni, $nombres, $nacimiento, $sexo, $renglones, $descuento] = $caso;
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
            $factura = DB::transaction(function () use ($persona, $dni, $nombres, $nacimiento, $sexo, $renglones, $descuento, $convenio, $i, $sede, $quien): Factura {
                $cuenta = $this->abrirLaCuenta($persona, $dni, $nombres, $nacimiento, $sexo, $convenio, $i, $sede);
                $this->cargarle($cuenta, $convenio, $renglones, $i);
                $this->descontarle($cuenta->refresh(), $descuento, $quien);

                return $convenio->tipo->pagaUnTercero()
                    ? $this->conSeguro($cuenta->refresh(), $convenio, $quien)
                    : $this->deContado($cuenta->refresh(), $sede, $quien);
            });
        } catch (SihlaException $e) {
            $this->command?->warn("  ⚠ {$nombre} ({$convenio->nombre}): no se facturó — {$e->getMessage()}");

            return;
        }

        $this->command?->info(
            "  ✓ {$factura->numero} · {$factura->emitida_en->format('d/m/Y H:i')} · {$nombre} · {$convenio->nombre} · L "
            .number_format((float) $factura->total, 2)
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
     * se carga: habría que cobrárselo al paciente, y acá paga todo el
     * seguro. Sin farmacia: el estante no se toca.
     */
    private function cargarle(Cuenta $cuenta, Convenio $convenio, int $cuantos, int $i): void
    {
        /*
         * De L 50 para arriba si alcanza: los de L 10 son el precio de
         * lista sin definir. De contado puede no haber otros.
         */
        $items = $this->loQueCobra($convenio, now(), '50');
        $items = $items->count() < $cuantos ? $this->loQueCobra($convenio, now(), '1') : $items;
        $total = $items->count();
        $medico = Medico::query()->vigentes()->orderBy('id')->first();
        $puestos = 0;

        for ($paso = 0; $paso < $total && $puestos < $cuantos; $paso++) {
            /* Cada factura arranca en otro punto del catálogo: que no digan todas lo mismo. */
            $item = $items->get(($i * 7 + $paso * 3) % $total);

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

            if ($convenio->tipo->pagaUnTercero() && RenglonDeCuenta::de($cargos)->noLoCubreElSeguro()) {
                foreach ($cargos as $cargo) {
                    app(AnuladorDeCargo::class)->anular($cargo, 'No lo cubre el seguro de la prueba');
                }

                continue;
            }

            $puestos++;
        }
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

    private function descontarle(Cuenta $cuenta, ?string $descuento, User $quien): void
    {
        $aplicador = app(AplicadorDeDescuentoDeLaCuenta::class);

        if ($descuento === null || $aplicador->lineasDe($cuenta, RubroDeDescuento::Servicios)->isEmpty()) {
            return;
        }

        $enPorcentaje = str_ends_with($descuento, '%');
        $numero = Decimal::de(trim($descuento, 'L%'));

        if (! $enPorcentaje && ! $aplicador->maximoEnLempiras($cuenta, RubroDeDescuento::Servicios)->mayorQue($numero)) {
            return;
        }

        $aplicador->fijar(
            cuenta: $cuenta,
            rubro: RubroDeDescuento::Servicios,
            fraccion: $enPorcentaje ? $numero->entre('100') : null,
            monto: $enPorcentaje ? null : $numero,
            motivo: 'DESCUENTO DE PRUEBA',
            quien: $quien->id,
        );
    }

    private function conSeguro(Cuenta $cuenta, Convenio $convenio, User $quien): Factura
    {
        app(RegistradorDeAutorizacion::class)->registrar($cuenta, Decimal::de('1'), null, $quien);

        return app(EmisorDeFactura::class)->emitir(
            cuenta: $cuenta->refresh(),
            cliente: new ClienteDeFactura($convenio->nombre, $convenio->rtn, $convenio->rtn === null ? null : TipoIdentificador::Rtn),
            quien: $quien->id,
        );
    }

    /**
     * Con su propio turno, que se abre y se cierra ahí mismo: la caja de
     * hoy no recibe plata de hace semanas. Si hay una abierta, la de
     * contado no se hace y se dice.
     */
    private function deContado(Cuenta $cuenta, Sede $sede, User $quien): Factura
    {
        $turnos = app(AbridorDeTurnoDeCaja::class);
        $turno = $turnos->abrir($quien, $sede, Decimal::de('500'));

        app(ReceptorDeAbono::class)->recibir(
            cuenta: $cuenta,
            medios: [new MedioDePago(FormaDePago::Efectivo, $cuenta->saldoPendienteDelPaciente())],
            quienRecibe: $quien,
        );

        $factura = app(EmisorDeFactura::class)->emitir($cuenta->refresh(), ClienteDeFactura::consumidorFinal(), $quien->id);

        $turno = TurnoDeCaja::query()->findOrFail($turno->id);
        $turnos->cerrar($turno, $turno->efectivoEsperado(), 'TURNO DE PRUEBA', $quien->id, Decimal::cero());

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
