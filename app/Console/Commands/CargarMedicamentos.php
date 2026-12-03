<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Enums\TipoItem;

/**
 * Los medicamentos de la lista del hospital (pestaña «Productos» de la
 * hoja «Farmacia HLA Medicamentos», copiada el 3-dic-2026 en
 * `database/data/lista-de-medicamentos-2026-12-03.txt`).
 *
 * Cómo se carga —por la misma puerta que el alta en pantalla, con
 * `--revisar`, sin duplicar lo que ya está— vive en
 * `CargaDeLaListaDeFarmacia`, igual que los insumos. Acá queda lo de esta
 * pestaña:
 *
 *   · Tipo MEDICAMENTO, ISV EXENTO (Ley del ISV, Art. 15 inciso b:
 *     productos farmacéuticos de uso humano).
 *   · Ninguno se marca controlado todavía (Mauricio, 3-dic-2026: «normales
 *     por ahora»). Fentanilo, midazolam, clonazepam y tramadol lo son ante
 *     ARSA; marcados, no podrían ir en stock infinito y no se cobrarían
 *     hasta recibir su existencia. Se marcan cuando exista el libro de
 *     controlados.
 *   · Lo que la hoja trae mal, corregido con su porqué.
 */
class CargarMedicamentos extends CargaDeLaListaDeFarmacia
{
    protected $signature = 'catalogo:medicamentos
        {--revisar : Muestra lo que se crearía, sin escribir nada}
        {--archivo= : Otra copia de la lista (las pruebas usan una chica)}';

    protected $description = 'Crea los medicamentos de la lista del hospital (3-dic-2026) con sus formas de venta y su precio.';

    private const ARCHIVO = 'data/lista-de-medicamentos-2026-12-03.txt';

    private const MOTIVO = 'LISTA DE MEDICAMENTOS DEL HOSPITAL (3-DIC-2026)';

    /**
     * Lo que la hoja trae mal escrito: como viene => como queda. Solo
     * errores de letra; las grafías del fabricante («AMLODIPINA-FS»,
     * «BILAXTEN 20 MG») se dejan como vienen.
     *
     * @var array<string, string>
     */
    private const NOMBRES = [
        'ATORVASTAINA 40MG'              => 'ATORVASTATINA 40MG',
        'ASPIRINA100MG'                  => 'ASPIRINA 100MG',
        'ACIDO TRANEXAMINO 100MG/ML AMP' => 'ACIDO TRANEXAMICO 100MG/ML AMP',
        'ONDASETRON 8MG'                 => 'ONDANSETRON 8MG',
        'ONDASETRON 4MG'                 => 'ONDANSETRON 4MG',
        'ENGERIX-B 1O PEDIATRICA'        => 'ENGERIX-B 10 PEDIATRICA', // una «O» donde va un cero
        'SENOSIAN PEDIATRICO'            => 'SENOSIAIN PEDIATRICO', // como el de adulto
    ];

    /**
     * 🔴 EL FENTANILO 0.05MG/ML SON DOS PRODUCTOS (Mauricio, 3-dic-2026).
     *
     * «El frasco trae 10 ml y el ml se vende a 106.70, y la ampolla trae
     * 10 ml y cuesta 1980, pero solo se vende completa.» La hoja lo trae en
     * un renglón, con la ampolla como envase que «trae 1».
     *
     * En un producto no cabe: el precio de cada envase sale del de la
     * unidad, y 10 ml del frasco y 10 ml de la ampolla serían el mismo
     * precio. Separada, la ampolla se despacha entera a L 1,980 —abrirla es
     * cobrarla toda—, y el frasco se sigue cobrando por mililitro.
     *
     * @var array<string, array{envase: string, nombre: string}>
     */
    private const SEPARADOS = [
        'FENTANILO 0.05MG/ML' => ['envase' => 'AMPOLLA', 'nombre' => 'FENTANILO 0.05MG/ML AMPOLLA 10ML'],
    ];

    protected function tipo(): TipoItem
    {
        return TipoItem::Medicamento;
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
        return 'medicamento(s)';
    }

    protected function encabezado(): string
    {
        return 'Medicamento';
    }

    protected function nombres(): array
    {
        return self::NOMBRES;
    }

    protected function separados(): array
    {
        return self::SEPARADOS;
    }
}
