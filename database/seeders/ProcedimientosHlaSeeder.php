<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Enums\AmbitoCatalogo;
use App\Domain\Enums\CategoriaLegalDeDescuento as Legal;
use App\Domain\Enums\PoliticaCargo;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoItem;
use App\Models\CategoriaItem;
use App\Models\Item;
use App\Models\Unidad;
use App\Services\AsignadorDeCodigoDeItem;
use Database\Seeders\Support\ListaPendiente;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * La lista de procedimientos del hospital (Procedimientos.xlsx, Mauricio,
 * 4-dic-2026): 29 renglones PDT-001 a PDT-029 con su precio de venta.
 *
 * Van a una categoría propia, PROCEDIMIENTOS (código PDT), con el mismo
 * código de la hoja cuando está libre. Lo que ya existe con el mismo
 * nombre —sin mirar tildes— no se vuelve a crear ni se le cambia el
 * precio: se avisa. Y de cada uno nuevo se avisa si hay otro parecido
 * en el catálogo (un «ELECTROCARDIOGRAMA POR USO», por ejemplo), para
 * revisarlo a ojo.
 *
 * Todo exento de ISV, como el resto del catálogo de servicios (Art. 15
 * inciso d). Gastos administrativos, deducible y daños al inmueble no
 * llevan descuento de adulto mayor: no son servicios de salud del Art.
 * 30.
 */
final class ProcedimientosHlaSeeder extends Seeder
{
    private const VIGENCIA_DESDE = '2026-12-04';

    private const MOTIVO = 'Lista de procedimientos del hospital (Procedimientos.xlsx, 4-dic-2026).';

    /**
     * Código de la hoja, nombre, precio, tipo y descuento de ley.
     *
     * @var list<array{0: string, 1: string, 2: numeric-string, 3: TipoItem, 4: Legal}>
     */
    private const LISTA = [
        ['PDT-001', 'ULTRASONIDO GINECOLOGICO', '800.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-002', 'CITOLOGIA - PAPANICOLAU', '700.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-003', 'ELECTROCARDIOGRAMA', '500.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-004', 'GLUCOMETRIA', '80.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-005', 'NEBULIZACION', '100.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-006', 'MONITOREO FETAL', '500.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-007', 'GASTOS ADMINISTRATIVOS', '600.0000', TipoItem::Otro, Legal::SinDescuentoLegal],
        ['PDT-008', 'LAVADO DE OIDOS', '500.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-009', 'CANALIZACION', '300.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-010', 'PROCEDIMIENTO ORTOPEDICO', '500.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-011', 'SUTURA SENCILLA 1-5 PUNTOS', '500.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-012', 'SUTURA DE 5 O MAS PUNTOS', '800.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-013', 'SERVICIO DE AMBULANCIA', '800.0000', TipoItem::Servicio, Legal::ServicioHospitalario],
        ['PDT-014', 'DEDUCIBLE SEGURO', '1500.0000', TipoItem::Otro, Legal::SinDescuentoLegal],
        ['PDT-015', 'RETIRO DE YESO', '500.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-016', 'ESTERILIZACION', '500.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-017', 'COLOCACION SONDA FOLEY', '300.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-018', 'INFILTRACION', '500.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-019', 'ULTRASONIDO VARIOS', '500.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-020', 'DRENAJE DE ABSCESO', '500.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-021', 'REPORTE DE RADIOGRAFIA', '200.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-022', 'BIOPSIA', '1500.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-023', 'APLICACIÓN INTRAMUSCULAR', '70.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-024', 'APLICACIÓN INTRAVENOSA', '130.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-025', 'RETIRO DE UÑA', '500.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-026', 'LAVADO DE OJOS', '500.0000', TipoItem::Procedimiento, Legal::ServicioHospitalario],
        ['PDT-027', 'HOLTER 24 HORAS', '4000.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-028', 'ECOCARDIOGRAMA', '3500.0000', TipoItem::Procedimiento, Legal::RadiologiaYLaboratorio],
        ['PDT-029', 'DAÑOS AL INMUEBLE', '1000.0000', TipoItem::Otro, Legal::SinDescuentoLegal],
    ];

    public function run(): void
    {
        $unidad = Unidad::query()->where('codigo', 'UND')->first();

        if (! $unidad instanceof Unidad) {
            $this->command?->error('Falta la unidad UND. Corré UnidadesSeeder antes que este seeder.');

            return;
        }

        /** @var array<string, string> $existentes nombre sin tildes => «código nombre» */
        $existentes = [];

        foreach (Item::query()->withTrashed()->get(['codigo', 'nombre']) as $item) {
            $existentes[self::comparable($item->nombre)] = $item->codigo.' '.$item->nombre;
        }

        $creados = 0;
        $avisos = [];

        DB::transaction(function () use ($unidad, $existentes, &$creados, &$avisos): void {
            $categoria = CategoriaItem::query()->firstOrCreate(['codigo' => 'PDT'], [
                'nombre'         => 'PROCEDIMIENTOS',
                'ambito'         => AmbitoCatalogo::Servicios,
                'orden'          => 35,
                'vigencia_desde' => self::VIGENCIA_DESDE,
            ]);

            foreach (self::LISTA as [$codigo, $nombre, $precio, $tipo, $legal]) {
                $clave = self::comparable($nombre);

                if (isset($existentes[$clave])) {
                    $avisos[] = "  · {$codigo} {$nombre}: ya estaba como {$existentes[$clave]}. No se tocó.";

                    continue;
                }

                $libre = ! Item::query()->withTrashed()->where('codigo', $codigo)->exists();

                $item = Item::query()->create([
                    'codigo'                    => $libre ? $codigo : app(AsignadorDeCodigoDeItem::class)->siguiente($categoria),
                    'nombre'                    => $nombre,
                    'tipo'                      => $tipo,
                    'se_almacena'               => false,
                    'categoria_id'              => $categoria->id,
                    'regimen_isv'               => RegimenIsv::Exento,
                    'politica_cargo'            => PoliticaCargo::Cobrable,
                    'categoria_legal_descuento' => $legal,
                    'unidad_dispensacion_id'    => $unidad->id,
                    'requiere_lote'             => false,
                    'requiere_receta'           => false,
                    'es_controlado'             => false,
                    'vigencia_desde'            => self::VIGENCIA_DESDE,
                ]);

                ListaPendiente::precioReal(
                    item: $item,
                    precio: $precio,
                    motivo: self::MOTIVO,
                    vigenciaDesde: self::VIGENCIA_DESDE,
                );

                $creados++;

                foreach (self::parecidos($nombre, $existentes) as $parecido) {
                    $avisos[] = "  · {$item->codigo} {$nombre}: hay uno parecido, {$parecido}. Revisalo.";
                }
            }
        });

        $this->command?->info("✓ {$creados} procedimientos nuevos en PROCEDIMIENTOS, con su precio de lista.");

        foreach ($avisos as $aviso) {
            $this->command?->warn($aviso);
        }
    }

    /**
     * El nombre para comparar: mayúsculas, sin tildes y sin espacios de
     * más. «APLICACIÓN» y «APLICACION» son el mismo servicio.
     */
    private static function comparable(string $nombre): string
    {
        $sinTildes = strtr(mb_strtoupper(trim($nombre), 'UTF-8'), [
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U',
        ]);

        return (string) preg_replace('/\s+/', ' ', $sinTildes);
    }

    /**
     * Los del catálogo que comparten la primera palabra larga del nombre
     * (ULTRASONIDO, ELECTROCARDIOGRAMA, SUTURA…). Como mucho tres.
     *
     * @param array<string, string> $existentes
     *
     * @return list<string>
     */
    private static function parecidos(string $nombre, array $existentes): array
    {
        $palabra = null;

        foreach (explode(' ', self::comparable($nombre)) as $parte) {
            if (mb_strlen($parte) >= 6) {
                $palabra = $parte;

                break;
            }
        }

        if ($palabra === null) {
            return [];
        }

        $encontrados = [];

        foreach ($existentes as $clave => $rotulo) {
            if (str_contains($clave, $palabra)) {
                $encontrados[] = $rotulo;
            }

            if (count($encontrados) === 3) {
                break;
            }
        }

        return $encontrados;
    }
}
