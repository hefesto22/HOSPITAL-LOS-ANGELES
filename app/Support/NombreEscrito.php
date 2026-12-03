<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Un nombre escrito de corrido, repartido en nombres y apellidos.
 *
 * Lo usan el alta de «Pacientes» —con lo que admisión tecleó en el
 * buscador— y el registro rápido de «Agregar a la cuenta», con el nombre
 * al que se hizo la cotización. Se reparte de la forma más común:
 *
 *   · una palabra: el nombre;
 *   · dos: nombre y apellido;
 *   · tres: nombre y dos apellidos;
 *   · cuatro o más: dos nombres y dos apellidos (el resto, al segundo).
 *
 * Es una PROPUESTA: queda a la vista y se corrige si no era así. Nunca se
 * guarda sin que alguien la vea.
 */
final class NombreEscrito
{
    /**
     * @return array<string, string>
     */
    public static function enPartes(?string $escrito): array
    {
        $limpio = trim(preg_replace('/\s+/u', ' ', (string) $escrito) ?? '');

        if ($limpio === '') {
            return [];
        }

        $palabras = explode(' ', mb_strtoupper($limpio));

        return match (count($palabras)) {
            1       => ['primer_nombre' => $palabras[0]],
            2       => ['primer_nombre' => $palabras[0], 'primer_apellido' => $palabras[1]],
            3       => ['primer_nombre' => $palabras[0], 'primer_apellido' => $palabras[1], 'segundo_apellido' => $palabras[2]],
            default => [
                'primer_nombre'    => $palabras[0],
                'segundo_nombre'   => $palabras[1],
                'primer_apellido'  => $palabras[2],
                'segundo_apellido' => implode(' ', array_slice($palabras, 3)),
            ],
        };
    }
}
