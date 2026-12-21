<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Item;
use App\Services\CambiadorDeStockInfinito;
use Illuminate\Console\Command;

/**
 * Lo que maneja laboratorio, otra vez en cero, para volver a contarlo
 * (21-dic-2026).
 *
 * Mauricio: «dejemos los stock en 0 otra vez para que haga el conteo
 * físico de nuevo, que se equivocó en unos».
 *
 * No borra nada: pasa esos productos a stock infinito con
 * `CambiadorDeStockInfinito`, que da de baja lo que había con su
 * movimiento en el kardex («PASÓ A STOCK INFINITO…»). Así queda escrito
 * qué se sacó y cuándo. En Existencias cada uno vuelve a tener su botón
 * «Inventario inicial», que lo devuelve a stock real con lo que se cuente.
 *
 * Mientras tanto, lo que se use se carga sin descontar, como todo lo que
 * está en infinito: conviene contar justo después de correrlo.
 */
final class LaboratorioACero extends Command
{
    protected $signature = 'sihla:laboratorio-a-cero {--forzar : Correr sin preguntar}';

    protected $description = 'Deja en cero lo que maneja laboratorio para volver a cargar su inventario inicial.';

    public function handle(CambiadorDeStockInfinito $cambiador): int
    {
        $productos = Item::query()
            ->whereJsonContains('manejan_inventario', 'laboratorio')
            ->where('se_almacena', true)
            ->where('es_controlado', false)
            ->orderBy('codigo')
            ->get();

        if ($productos->isEmpty()) {
            $this->info('No hay productos que maneje laboratorio.');

            return self::SUCCESS;
        }

        $this->line($productos->count().' productos de laboratorio: '.$productos->pluck('codigo')->implode(', '));

        if (! $this->option('forzar')
            && ! $this->confirm('¿Dejar en cero su existencia para volver a cargar el inventario inicial?')) {
            $this->warn('No se tocó nada.');

            return self::SUCCESS;
        }

        $resultado = $cambiador->cambiar($productos->all(), true);

        $this->info("✓ {$productos->count()} productos de laboratorio en cero ({$resultado['cambiados']} tenían algo). "
            .'En Existencias, cada uno vuelve a tener «Inventario inicial».');

        return self::SUCCESS;
    }
}
