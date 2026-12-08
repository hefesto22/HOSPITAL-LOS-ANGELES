<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Los roles que se SUMAN encima de otro, como «reportes» (7-dic-2026).
 *
 * ─────────────────────────────────────────────────────────────────────
 * POR QUÉ HACE FALTA
 * ─────────────────────────────────────────────────────────────────────
 *
 * `CatalogoDelRol` y `AlmacenesDelUsuario` deciden con «gana el permiso
 * más amplio»: un rol que no está en sus mapas es un rol SIN restricción,
 * y si la persona tiene uno, queda sin restricción (la cajera que además
 * es dirección). Eso está bien para un rol de trabajo, pero «reportes»
 * no está en los mapas porque no carga nada ni trabaja en ningún estante:
 * sumárselo a un laboratorista le abría todo el catálogo y todos los
 * estantes.
 *
 * Un rol de esta lista no cuenta para esa pregunta: suma pantallas y no
 * amplía lo que el otro rol puede hacer. La lista es configuración
 * (`sihla.inventario.roles_que_se_suman`, §1.1).
 */
final class RolesQueSeSuman
{
    public static function esUno(mixed $rol): bool
    {
        $lista = config('sihla.inventario.roles_que_se_suman', []);

        return is_string($rol) && is_array($lista) && in_array($rol, $lista, true);
    }
}
