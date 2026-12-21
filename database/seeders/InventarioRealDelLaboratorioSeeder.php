<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Exceptions\SihlaException;
use App\Domain\ValueObjects\Decimal;
use App\Domain\ValueObjects\LoteContado;
use App\Models\Almacen;
use App\Models\Item;
use App\Models\User;
use App\Services\CambiadorDeStockInfinito;
use App\Services\CargadorDeInventarioInicial;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Ramsey\Uuid\Uuid;

/**
 * El inventario REAL del laboratorio, contado el 21-dic-2026.
 *
 * ─────────────────────────────────────────────────────────────────────
 * 🔴 SALE DE LA HOJA «Inventario Lab HLA» Y DEL CONTEO DE PRUEBAS
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio (21-dic-2026): registrar la hoja del laboratorio, y los tubos
 * y láminas que se contaron en pruebas, «con stock real», en un seeder
 * para subirlo a producción: «ese inventario sería el real».
 *
 *   · Lo que tiene cantidad entra como **inventario inicial** —el mismo
 *     ajuste del botón de Existencias—, lote por lote, con su apertura y
 *     su vencimiento. El vencimiento «09/2027» de la hoja es el último
 *     día de ese mes.
 *   · Lo que la hoja dice **0** pasa a stock real vacío. Con eso el
 *     examen interno deja de poder cargarse hasta que entre un kit: es la
 *     regla del 16-nov-2026.
 *   · Lo que la hoja no nombra se queda como está.
 *   · LIPASA entra VENCIDA (11/2026), como está en el estante: aparece en
 *     «Vencido» para bajarla con su motivo.
 *
 * Cada producto va por su lado: si uno falla —ya se le cargó antes, ya
 * le entró mercadería— se avisa y sigue con los demás. La clave de cada
 * carga es fija, así que correrlo dos veces no carga dos veces.
 *
 * Primero corre `InsumosDelLaboratorioSeeder`: los tubos pasan a
 * laboratorio con stock real y se crean las láminas.
 */
final class InventarioRealDelLaboratorioSeeder extends Seeder
{
    private const HOJA = 'inventario-lab-hla-2026-12-21';

    private const NOTA = 'CONTEO FÍSICO DE LABORATORIO DEL 21/12/2026';

    /**
     * Producto (código o nombre) => sus lotes: [lote, cantidad, apertura, vence].
     */
    private const CONTEO = [
        // Pruebas químicas
        'KIT GLUCOSA'            => [['115805', '15', '2026-12-11', '2027-09-30']],
        'KIT TRIGLICÉRIDOS'      => [['208205', '22', '2026-12-18', '2027-11-30']],
        'KIT ÁCIDO ÚRICO'        => [['309210', '21', '2026-12-15', '2027-09-30']],
        'KIT ELECTROLITOS'       => [['183213', '2', '2026-12-04', '2027-09-30']],
        'KIT BUN'                => [['306707', '14', '2026-12-11', '2027-09-30']],
        'KIT CREATININA'         => [['302002', '13', '2026-12-11', '2027-11-30']],
        'KIT PROTEÍNAS TOTALES'  => [['405311', '21', '2026-12-04', '2027-02-28']],
        'KIT ALBÚMINA'           => [['104503', '11', '2026-07-03', '2027-03-31']],
        'KIT AMILASA'            => [['104003', '11', '2026-07-23', '2026-12-31']],
        'KIT LIPASA'             => [['102210', '5', '2025-09-17', '2026-11-30']],
        'KIT FOSFATASA ALCALINA' => [['105604', '23', '2026-12-16', '2027-10-31']],

        // Pruebas especiales y otras
        'KIT PROTEÍNA C REACTIVA'            => [['CRWAX12', '1', '2026-11-01', '2027-09-22']],
        'KIT PROCALCITONINA'                 => [['PWWDG03EX', '10', null, '2027-12-09']],
        'KIT HEMOGLOBINA GLICOSILADA'        => [['AAWCT03EX', '13', '2026-11-17', '2027-11-15']],
        'KIT NT PROBNP'                      => [['NBWAH06E', '14', '2026-11-06', '2027-09-20']],
        'KIT PSA TOTAL'                      => [['PSVGS02', '4', '2026-07-18', '2027-03-16']],
        'KIT GENERAL DE ORINA'               => [['25K03220', '43', '2026-07-19', '2027-11-30']],
        'KIT DENGUE NS1 + DENGUE IGG/IGM'    => [['DEC26090007', '21', '2026-12-13', '2028-08-31']],
        'KIT AG HELICOBACTER PYLORI'         => [['20260312', '14', '2026-09-04', '2028-03-11']],
        'KIT SANGRE OCULTA EN HECES'         => [['FOB26010022', '20', null, '2027-12-31']],
        'KIT PRUEBA DE EMBARAZO'             => [['HCG25020132', '12', '2025-06-09', '2027-01-31']],
        'KIT HISOPADO COVID/INFLUENZA A + B' => [['20260409', '1', '2026-11-04', '2028-04-08']],

        // Tubos y láminas, como se contaron en pruebas el 21-dic-2026
        'DES-0208'             => [['20250906', '16', '2026-10-11', '2028-09-05']],
        'DES-0209'             => [['20250115', '70', '2026-10-11', '2029-01-15'], ['250508', '200', null, '2027-04-01']],
        'DES-0211'             => [['20250117', '131', '2026-10-11', '2028-01-16'], ['20251210', '100', null, '2029-12-09']],
        'LAMINA PORTA OBJETOS' => [['20240819', '80', '2026-10-11', '2029-07-01']],
        'LAMINA CUBRE OBJETOS' => [['A109948', '125', '2026-10-11', '2027-12-22']],
    ];

    /** Lo que la hoja dice 0: stock real, vacío. */
    private const EN_CERO = [
        'KIT COLESTEROL TOTAL',
        'KIT COLESTEROL HDL',
        'KIT TGO',
        'KIT TGP',
        'KIT CALCIO',
        'KIT LDH',
        'KIT BILIRRUBINA TOTAL',
        'KIT BILIRRUBINA DIRECTA',
    ];

    public function run(): void
    {
        $this->call(InsumosDelLaboratorioSeeder::class);
        $this->losKitsSonDelLaboratorio();

        $estante = Almacen::query()->deTodasLasSedes()->delLaboratorio()->orderBy('id')->first();

        if (! $estante instanceof Almacen) {
            $this->command?->error('No hay almacén de LABORATORIO: corré primero ReactivosDeLaboratorioSeeder.');

            return;
        }

        /*
         * Lo carga el laboratorio, que es quien contó, y lo aprueba
         * dirección si el valor pasa el tope de los ajustes.
         */
        $quien = $this->alguienCon(['laboratorio']);
        $autorizador = $this->alguienCon(self::rolesQueAutorizan(), $quien);

        if ($quien instanceof User) {
            Auth::setUser($quien);
        }

        $cargados = 0;
        $avisos = [];

        foreach (self::CONTEO as $producto => $lotes) {
            $item = $this->producto($producto);

            if (! $item instanceof Item) {
                $avisos[] = $producto.': no está en el catálogo.';

                continue;
            }

            try {
                $contados = [];

                foreach ($lotes as [$numero, $cantidad, $apertura, $vence]) {
                    $contados[] = new LoteContado(
                        item: $item,
                        numero: $numero,
                        cantidad: Decimal::de($cantidad),
                        vencimiento: CarbonImmutable::parse($vence),
                        apertura: $apertura === null ? null : CarbonImmutable::parse($apertura),
                    );
                }

                app(CargadorDeInventarioInicial::class)->cargar(
                    item: $item,
                    almacen: $estante,
                    contados: $contados,
                    nota: self::NOTA,
                    claveIdempotencia: Uuid::uuid5(Uuid::NAMESPACE_URL, 'sihla:'.self::HOJA.':'.$item->codigo)->toString(),
                    autorizador: $autorizador,
                );

                $cargados++;
            } catch (SihlaException $e) {
                $avisos[] = $item->etiqueta().': '.$e->getMessage();
            }
        }

        $enCero = [];

        foreach (self::EN_CERO as $producto) {
            $item = $this->producto($producto);

            if (! $item instanceof Item) {
                $avisos[] = $producto.': no está en el catálogo.';

                continue;
            }

            if ($item->tieneStockInfinito()) {
                $enCero[] = $item;
            }
        }

        if ($enCero !== []) {
            app(CambiadorDeStockInfinito::class)->cambiar($enCero, false);
        }

        $this->command?->info("✓ {$cargados} productos con su inventario real; ".count($enCero).' en cero (stock real, vacío).');

        foreach ($avisos as $aviso) {
            $this->command?->warn('  '.$aviso);
        }
    }

    /**
     * Los kits se crearon el 16-nov-2026, antes de que cada producto dijera
     * quién maneja su inventario: en producción quedaron con lo de siempre
     * (farmacia y bodega), y el laboratorio no los podría contar. Todos
     * los kits son del laboratorio (16-nov-2026).
     */
    private function losKitsSonDelLaboratorio(): void
    {
        $cambiados = 0;

        $kits = Item::query()
            ->whereHas('categoria', fn ($consulta) => $consulta->where('codigo', 'REA'))
            ->orderBy('id')
            ->get();

        foreach ($kits as $kit) {
            if ($kit->areasQueManejan() === ['laboratorio']) {
                continue;
            }

            $kit->manejan_inventario = ['laboratorio'];
            $kit->save();
            $cambiados++;
        }

        $this->command?->info("✓ {$cambiados} kits pasan a manejarlos laboratorio.");
    }

    /** Por código (DES-0208) o por nombre (KIT GLUCOSA). */
    private function producto(string $producto): ?Item
    {
        $columna = preg_match('/^[A-Z]{2,}-\d{4}$/', $producto) === 1 ? 'codigo' : 'nombre';

        $item = Item::query()->where($columna, $producto)->orderBy('id')->first();

        return $item instanceof Item ? $item : null;
    }

    /**
     * @param list<string> $roles
     */
    private function alguienCon(array $roles, ?User $menos = null): ?User
    {
        if ($roles === []) {
            return null;
        }

        $usuario = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($consulta) => $consulta->whereIn('name', $roles))
            ->when($menos instanceof User, fn ($consulta) => $consulta->whereKeyNot($menos?->id))
            ->orderBy('id')
            ->first();

        return $usuario instanceof User ? $usuario : null;
    }

    /**
     * @return list<string>
     */
    private static function rolesQueAutorizan(): array
    {
        $roles = config('sihla.inventario.roles_que_autorizan_ajuste', []);

        return is_array($roles) ? array_values(array_filter($roles, 'is_string')) : [];
    }
}
