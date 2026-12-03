<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Enums\AmbitoCatalogo;
use App\Domain\Enums\CategoriaLegalDeDescuento;
use App\Domain\Enums\MagnitudDeMedida;
use App\Domain\Enums\PoliticaCargo;
use App\Domain\Enums\RegimenIsv;
use App\Domain\Enums\TipoItem;
use App\Models\CategoriaItem;
use App\Models\ConsumoDeServicio;
use App\Models\Item;
use App\Models\Unidad;
use App\Services\AsignadorDeCodigoDeItem;
use App\Services\SincronizadorDeFormasDeVenta;
use App\Services\UbicadorDeProducto;
use Database\Seeders\Support\ListaPendiente;
use Illuminate\Database\Seeder;

/**
 * ─────────────────────────────────────────────────────────────────────
 * EL OXÍGENO: UN TANQUE Y UNA HORA POR FLUJO (2-dic-2026)
 * ─────────────────────────────────────────────────────────────────────
 *
 * Mauricio, con la lista del sistema viejo a la vista: el oxígeno se
 * cobra por HORA según el flujo —«OXIGENO A 3 LITROS POR HORA», L 90— y
 * «cada flujo se resta del mismo producto, los tanques, sin importar si
 * es 10, 20 o 30 litros». Al llegar la factura se registran los tanques:
 * 10 tanques de 5.9 m³ son 59,000 litros.
 *
 * Tres cosas, y ninguna es código:
 *
 *   · OXIGENO MEDICO — el producto que se compra: insumo en LITRO, con
 *     TANQUE X 5900 para recibir las recargas. Sin precio y como «gasto
 *     del servicio»: no se le cobra a nadie directo, como un kit.
 *   · OXIGENO A N LITROS POR HORA — nueve servicios que se cobran por
 *     HORA con el precio de la lista del hospital. Cada uno dice en «Qué
 *     gasta» cuántos litros saca del tanque por hora: el flujo × 60,
 *     porque el dial del flujómetro marca litros por minuto.
 *   · USO DE OXIGENOTERAPIA DE ALTO FLUJO — el equipo, L 1,200 por uso.
 *     No gasta del tanque: eso lo hace la hora del flujo que se le pone.
 *
 * Por ahora el tanque va en stock infinito (Mauricio): nada se bloquea y
 * queda anotado cuánto se usó. Cuando se pase a existencia real, la
 * recarga entra por Recibir mercadería en TANQUE.
 *
 * Se puede correr de nuevo: lo que ya existe —por nombre— no se toca, ni
 * su precio ni lo que gasta.
 */
final class OxigenoSeeder extends Seeder
{
    private const VIGENCIA_DESDE = '2026-12-02';

    private const TANQUE = 'OXIGENO MEDICO';

    /** Litros de gas de un tanque: 5.9 m³ (rótulo «220M · 5.9 M3 · 225 PC»). */
    private const LITROS_POR_TANQUE = '5900';

    /**
     * Flujo (litros por minuto en el dial) => precio de la hora, de la
     * lista del sistema viejo (OXI-001 … OXI-070).
     */
    private const FLUJOS = [
        1  => '30.0000',
        3  => '90.0000',
        5  => '110.0000',
        10 => '220.0000',
        20 => '230.0000',
        30 => '240.0000',
        40 => '250.0000',
        50 => '260.0000',
        60 => '270.0000',
    ];

    private const ALTO_FLUJO = 'USO DE OXIGENOTERAPIA DE ALTO FLUJO';

    private const PRECIO_DEL_ALTO_FLUJO = '1200.0000';

    public function run(): void
    {
        $litro = Unidad::query()->where('codigo', 'L')->first();
        $hora = Unidad::query()->where('codigo', 'HORA')->first();
        $unidad = Unidad::query()->where('codigo', 'UND')->first();

        if (! $litro instanceof Unidad || ! $hora instanceof Unidad || ! $unidad instanceof Unidad) {
            $this->command?->error('Faltan las unidades L, HORA o UND. Corré UnidadesSeeder antes que este seeder.');

            return;
        }

        $insumos = CategoriaItem::query()->where('codigo', 'INS')->first();

        if (! $insumos instanceof CategoriaItem) {
            $this->command?->error('Falta la categoría INS (OTROS INSUMOS). Corré CategoriasDelCatalogoSeeder antes.');

            return;
        }

        $oxigeno = CategoriaItem::query()->firstOrCreate(['codigo' => 'OXI'], [
            'nombre'         => 'OXIGENO',
            'ambito'         => AmbitoCatalogo::Servicios,
            'orden'          => 60,
            'vigencia_desde' => self::VIGENCIA_DESDE,
        ]);

        if ($oxigeno->ambito !== AmbitoCatalogo::Servicios) {
            $this->command?->error('La categoría OXI ya existe y no es de servicios: no se cargó nada.');

            return;
        }

        $tanque = $this->elTanque($insumos, $litro);
        $nuevos = 0;

        foreach (self::FLUJOS as $flujo => $precio) {
            $nombre = $flujo === 1
                ? 'OXIGENO A 1 LITRO POR HORA'
                : "OXIGENO A {$flujo} LITROS POR HORA";

            $servicio = $this->elServicio(
                categoria: $oxigeno,
                nombre: $nombre,
                tipo: TipoItem::Servicio,
                unidad: $hora,
                legal: CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico,
                precio: $precio,
                motivo: "Lista del hospital (2-dic-2026): la hora de oxígeno a {$flujo} L/min.",
            );

            if ($servicio->wasRecentlyCreated) {
                $nuevos++;
            }

            ConsumoDeServicio::query()->firstOrCreate(
                ['item_id' => $servicio->id, 'insumo_id' => $tanque->id],
                ['cantidad' => (string) ($flujo * 60)],
            );
        }

        $altoFlujo = $this->elServicio(
            categoria: $oxigeno,
            nombre: self::ALTO_FLUJO,
            tipo: TipoItem::Procedimiento,
            unidad: $unidad,
            legal: CategoriaLegalDeDescuento::ServicioHospitalario,
            precio: self::PRECIO_DEL_ALTO_FLUJO,
            motivo: 'Lista del hospital (PDT-026, 2-dic-2026): el uso del equipo de alto flujo.',
        );

        if ($altoFlujo->wasRecentlyCreated) {
            $nuevos++;
        }

        $this->command?->info("✓ {$nuevos} servicios de oxígeno nuevos; cada flujo gasta de ".self::TANQUE.'.');
    }

    /**
     * El producto de los tanques. Si ya existe con ese nombre, se usa ese
     * tal como está.
     */
    private function elTanque(CategoriaItem $categoria, Unidad $litro): Item
    {
        $existente = Item::query()->withTrashed()->where('nombre', self::TANQUE)->first();

        if ($existente instanceof Item) {
            return $existente;
        }

        $tanque = Item::query()->create([
            'codigo'                    => app(AsignadorDeCodigoDeItem::class)->siguiente($categoria),
            'nombre'                    => self::TANQUE,
            'tipo'                      => TipoItem::Insumo,
            'se_almacena'               => true,
            'stock_infinito'            => true,
            'categoria_id'              => $categoria->id,
            'regimen_isv'               => RegimenIsv::Exento,
            'politica_cargo'            => PoliticaCargo::GastoDelServicio,
            'categoria_legal_descuento' => CategoriaLegalDeDescuento::MedicamentoYMaterialQuirurgico,
            'unidad_dispensacion_id'    => $litro->id,
            'requiere_lote'             => false,
            'requiere_receta'           => false,
            'es_controlado'             => false,
            'vigencia_desde'            => self::VIGENCIA_DESDE,
        ]);

        app(SincronizadorDeFormasDeVenta::class)->sincronizar(
            $tanque,
            [[
                'presentacion_id'           => null,
                'unidad_id'                 => $this->elEnvaseTanque()->id,
                'unidades_por_presentacion' => self::LITROS_POR_TANQUE,
                'principal'                 => false,
            ]],
            sueltaPrincipal: true,
        );

        $ubicador = app(UbicadorDeProducto::class);
        $ubicador->dejarEn($tanque, $ubicador->porDefecto());

        return $tanque;
    }

    /**
     * La unidad TANQUE. Si alguien ya la creó a mano —con otro código—, se
     * usa esa: dos TANQUE en la lista de envases es la mitad de las veces
     * elegir el equivocado.
     */
    private function elEnvaseTanque(): Unidad
    {
        $existente = Unidad::query()->where('nombre', 'TANQUE')->first();

        if ($existente instanceof Unidad) {
            return $existente;
        }

        return Unidad::query()->firstOrCreate(['codigo' => 'TANQUE'], [
            'nombre'           => 'TANQUE',
            'simbolo'          => null,
            'magnitud'         => MagnitudDeMedida::Conteo,
            'permite_fraccion' => false,
            'contiene_envases' => false,
        ]);
    }

    /**
     * Un servicio de oxígeno con su precio de lista. Si ya existe con ese
     * nombre, se devuelve como está: su precio pudo cambiarse en la ficha.
     *
     * @param numeric-string $precio
     */
    private function elServicio(
        CategoriaItem $categoria,
        string $nombre,
        TipoItem $tipo,
        Unidad $unidad,
        CategoriaLegalDeDescuento $legal,
        string $precio,
        string $motivo,
    ): Item {
        $existente = Item::query()->withTrashed()->where('nombre', $nombre)->first();

        if ($existente instanceof Item) {
            return $existente;
        }

        $servicio = Item::query()->create([
            'codigo'                    => app(AsignadorDeCodigoDeItem::class)->siguiente($categoria),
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
            item: $servicio,
            precio: $precio,
            motivo: $motivo,
            vigenciaDesde: self::VIGENCIA_DESDE,
        );

        return $servicio;
    }
}
