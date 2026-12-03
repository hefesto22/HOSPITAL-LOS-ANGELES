<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Enums\TipoItem;

/**
 * Los insumos de la lista del hospital (pestaña «Insumos» de la hoja
 * «Farmacia HLA Medicamentos», copiada el 2-dic-2026 en
 * `database/data/lista-de-insumos-2026-12-02.txt`).
 *
 * Cómo se carga —por la misma puerta que el alta en pantalla, con
 * `--revisar`, sin duplicar lo que ya está— vive en
 * `CargaDeLaListaDeFarmacia`, que comparte con la pestaña de
 * medicamentos (`catalogo:medicamentos`). Acá queda lo de esta pestaña:
 *
 *   · Tipo INSUMO, ISV EXENTO (Mauricio, 1-dic-2026: «todo eso es
 *     exento», agua, biberones, pañal y oxímetros incluidos).
 *   · Lo que la hoja trae mal, corregido con su porqué.
 */
class CargarInsumos extends CargaDeLaListaDeFarmacia
{
    protected $signature = 'catalogo:insumos
        {--revisar : Muestra lo que se crearía, sin escribir nada}
        {--archivo= : Otra copia de la lista (las pruebas usan una chica)}';

    protected $description = 'Crea los insumos de la lista del hospital (2-dic-2026) con sus formas de venta y su precio.';

    private const ARCHIVO = 'data/lista-de-insumos-2026-12-02.txt';

    private const MOTIVO = 'LISTA DE INSUMOS DEL HOSPITAL (2-DIC-2026)';

    /**
     * Lo que la hoja trae mal escrito: como viene => como queda.
     *
     * @var array<string, string>
     */
    private const NOMBRES = [
        'AJUGA PARA ANESTESIA 27 SPINOCAN' => 'AGUJA PARA ANESTESIA 27 SPINOCAN',
        'CATETER CENTRAL DULTO'            => 'CATETER CENTRAL ADULTO',
        'CEPILLO Y ESPONJA QUIRURJICA'     => 'CEPILLO Y ESPONJA QUIRURGICA',
        'STOKINETTE DE 2 PULGADAS'         => 'STOCKINETTE DE 2 PULGADAS', // la de 4 pulgadas viene bien escrita
    ];

    /**
     * Categoría corregida: es la única aguja que vino en MEDICAMENTOS; las
     * demás agujas están en DESCARTABLES.
     *
     * @var array<string, string>
     */
    private const CATEGORIAS = [
        'AGUJA 18G ROSADA' => 'DESCARTABLES',
    ];

    /**
     * Renglones cuyos envases la hoja deja en «trae 1» porque nadie sabe
     * cuántas salen (Mauricio, 2-dic-2026: «no hay manera de medir cuántas
     * bolitas salen de un rollo»). Son UN producto con varias formas
     * —«ambas son algodón, solo que tiene dos presentaciones, rollo y
     * bolita»—, cada una con su propio precio de la hoja. El inventario sí
     * necesita saber cuántas trae cada envase (vender un rollo descuenta
     * esas bolitas), así que se despacha la unidad y cada envase trae lo
     * que vale en unidades:
     *
     *   · ALGODON: la bolita a L 1 y el ROLLO X 286 a L 286 (Mauricio).
     *   · GASA HOSPITALARIA: la unidad a L 4.50, el PAQUETE X 10 a L 45 y
     *     el ROLLO X 289 a L 1,298. 289 y no 288: con 288 la unidad del
     *     rollo saldría a más de L 4.50, y la suelta no puede salir más
     *     barata que la principal (`PreciosDesdeLosMinimos::recargos()`).
     *
     * El rollo es el principal (es el más grande) y las demás formas
     * llevan su precio escrito. Cuando se sepa cuántas salen de verdad, el
     * número se cambia en la ficha. Hasta el 2-dic-2026 eran productos
     * separados; Mauricio los quiso juntos.
     *
     * Renglón de la hoja => cómo se llama el producto, en qué se despacha
     * y cuántas unidades trae cada envase.
     *
     * @var array<string, array{nombre: string, despacho: string, envases: array<string, string>}>
     */
    private const SIN_PROPORCION = [
        'ALGODON EN ROLLO' => [
            'nombre'   => 'ALGODON',
            'despacho' => 'UNIDAD',
            'envases'  => ['ROLLO' => '286'],
        ],
        'GASA HOSPITALARIA' => [
            'nombre'   => 'GASA HOSPITALARIA',
            'despacho' => 'UNIDAD',
            'envases'  => ['PAQUETE' => '10', 'ROLLO' => '289'],
        ],
    ];

    /**
     * Precio corregido de lo que se despacha. COTONOIDE 1/2 X 1 1/2 venía a
     * L 2.20 el paquete, y los otros cotonoides a L 426.80, L 440 y L 473.
     * Mauricio (2-dic-2026): «tú ve qué precio se le pone». Va el de los
     * cotonoides de 1/2 X 1/2 y 1/4 X 1/4; es justo L 2.20 × 200, así que
     * la hoja quizá traía el de cada pieza. El hospital lo cambia cuando
     * quiera con «Cambiar el precio».
     *
     * @var array<string, string>
     */
    private const PRECIOS = [
        'COTONOIDE 1/2 X 1 1/2' => 'L 440.00',
    ];

    protected function tipo(): TipoItem
    {
        return TipoItem::Insumo;
    }

    protected function archivo(): string
    {
        return self::ARCHIVO;
    }

    protected function motivo(): string
    {
        return self::MOTIVO;
    }

    protected function enPlural(): string
    {
        return 'insumo(s)';
    }

    protected function encabezado(): string
    {
        return 'Insumo';
    }

    protected function nombres(): array
    {
        return self::NOMBRES;
    }

    protected function categoriasCorregidas(): array
    {
        return self::CATEGORIAS;
    }

    protected function preciosCorregidos(): array
    {
        return self::PRECIOS;
    }

    protected function sinProporcion(): array
    {
        return self::SIN_PROPORCION;
    }
}
