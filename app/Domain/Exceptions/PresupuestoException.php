<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Lo que el presupuesto no deja hacer.
 *
 * Cada negativa explica qué SÍ se puede hacer: quien la lee está con la
 * familia enfrente, armando el número, y un «no se puede» sin salida lo
 * deja parado.
 */
final class PresupuestoException extends SihlaException
{
    /**
     * Medicamentos y materiales salen con el precio de lista (Mauricio,
     * 12-oct-2026): su precio lo deriva el costo, y lo que se negocia con
     * la familia son los servicios, los honorarios y la holgura.
     */
    public static function precioDeLista(string $texto): self
    {
        return new self(
            "«{$texto}» es medicamento o material: va con el precio de lista y no se cambia en el "
            .'presupuesto. La cantidad sí se puede cambiar; para llegar al monto que se le cobra, '
            .'usá la holgura.'
        );
    }

    public static function elComplementoSeCalculaSolo(): self
    {
        return new self(
            'Esta holgura completa el monto que se le cobra y se calcula sola: baja cuando se agregan '
            .'renglones y sube cuando se quitan. Para cambiarla, cambiá el monto que se le cobra.'
        );
    }

    public static function yaNoSeToca(string $estado): self
    {
        return new self(
            "El presupuesto está «{$estado}» y ya no se toca. Para cambiarlo, usá «Revisar»: crea uno "
            .'nuevo y deja este como sustituido.'
        );
    }

    /**
     * La edad de un paciente registrado sale de su fecha de nacimiento:
     * elegir otra en la cotización adelantaría un descuento que la cuenta
     * no le va a dar (21-dic-2026).
     */
    public static function laEdadEsDelPaciente(): self
    {
        return new self(
            'La edad de este paciente sale de su fecha de nacimiento y no se cambia en la cotización. '
            .'Si está mal, se corrige en su ficha de Pacientes.'
        );
    }

    /**
     * Un presupuesto va a nombre de alguien: del paciente registrado, o
     * de quien solo vino a preguntar, escrito a mano (3-dic-2026).
     */
    public static function faltaANombreDeQuien(): self
    {
        return new self(
            'Falta a nombre de quién va: elegí un paciente registrado, o escribí el nombre de quien pide '
            .'la cotización (por lo menos tres letras).'
        );
    }

    /**
     * Vigente y Enviado son de la cotización que sigue en pie. Una que ya
     * está en la cuenta, o anulada, no se marca.
     */
    public static function soloSeMarcaLoVigente(string $estado): self
    {
        return new self(
            "El presupuesto está «{$estado}»: solo una cotización vigente se puede marcar como enviada o "
            .'volver a vigente.'
        );
    }

    /**
     * La cuenta es de un expediente: lo que está a nombre de alguien sin
     * registrar no tiene a qué cuenta ir.
     */
    public static function sinPacienteParaLaCuenta(string $nombre): self
    {
        return new self(
            "Este presupuesto está a nombre de {$nombre}, que no es un paciente registrado. Registralo en "
            .'«Pacientes», abrile la cuenta en «Cuentas abiertas», y elegila en «Agregar a la cuenta».'
        );
    }

    /**
     * La cuenta elegida para la cotización se cerró o se anuló mientras
     * el modal estaba abierto.
     */
    public static function laCuentaYaNoEstaAbierta(string $numero): self
    {
        return new self("La cuenta {$numero} ya no está abierta. Elegí otra, o abrila de nuevo en «Cuentas abiertas».");
    }

    /**
     * La cotización y la cuenta son de sedes distintas: cada sede cobra
     * con sus precios y sus correlativos (§8.1).
     */
    public static function laCuentaEsDeOtraSede(string $numero): self
    {
        return new self("La cuenta {$numero} es de otra sede. La cotización solo va a una cuenta de su misma sede.");
    }

    /**
     * La cotización ya era de un paciente registrado y la cuenta es de
     * otro: pasarla movería lo cotizado a la persona equivocada.
     */
    public static function laCuentaEsDeOtroPaciente(string $delPresupuesto, string $deLaCuenta): self
    {
        return new self(
            "Esta cotización es de {$delPresupuesto} y la cuenta es de {$deLaCuenta}. Elegí una cuenta de "
            .'ese paciente.'
        );
    }
}
