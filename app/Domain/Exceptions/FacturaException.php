<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Lo que impide emitir un documento fiscal.
 *
 * Todos los mensajes dicen qué hacer, porque quien los va a leer tiene a
 * la familia esperando el papel para irse.
 */
final class FacturaException extends SihlaException
{
    public static function laCuentaNoEstaViva(string $numero, string $estado): self
    {
        return new self("La cuenta {$numero} está {$estado}: ya no se factura desde acá.");
    }

    public static function noHayNadaQueFacturar(string $numero): self
    {
        return new self(
            "La cuenta {$numero} no tiene renglones cobrables pendientes. "
            .'Lo incluido en un paquete presupuestado no se factura aparte: ya está adentro del renglón de la cirugía.'
        );
    }

    /**
     * 🔴 Un paquete no puede llevar dos regímenes de ISV.
     *
     * Hoy no puede pasar: lo gravado nunca entra a un paquete. Si algún
     * día pasa, el prorrateo repartiría el impuesto entre renglones que
     * no lo causan y la factura saldría con el ISV mal atribuido — un
     * hallazgo que nadie vería hasta la auditoría del SAR. Antes de
     * emitir eso, no se emite.
     */
    public static function elPaqueteMezclaRegimenes(string $cirugia, string $renglon): self
    {
        return new self(
            "No se puede desglosar «{$cirugia}»: el renglón «{$renglon}» tiene otro régimen de ISV "
            .'que el paquete. Emitila sin desglose, o corregí el régimen del renglón en el presupuesto.'
        );
    }

    /**
     * 🔴 La regla del hospital: primero se salda, después se factura.
     */
    public static function laCuentaTieneSaldo(string $numero, string $saldo): self
    {
        return new self(
            "La cuenta {$numero} debe L {$saldo}. Recibí el abono que falta y volvé a facturar: "
            .'acá la factura se emite con la cuenta saldada.'
        );
    }

    /**
     * Falta lo del PACIENTE. Lo del seguro no traba la factura: se
     * factura y se cobra después, que es de lo que vive un convenio.
     */
    public static function alPacienteLeFalta(string $numero, string $saldo): self
    {
        return new self(
            "En la cuenta {$numero} el paciente todavía debe L {$saldo} de su parte. Recibí ese "
            .'abono y volvé a facturar. Lo que cubre el seguro no hace falta cobrarlo antes: eso '
            .'se factura y queda por cobrar.'
        );
    }

    public static function faltaElDocumento(string $umbral): self
    {
        return new self(
            "Arriba de L {$umbral} el SAR exige los datos del cliente: no se puede facturar a CONSUMIDOR FINAL. "
            .'Pedile el RTN, y si no tiene, su identidad o pasaporte.'
        );
    }

    public static function faltaElRtnDelPagador(string $pagador): self
    {
        return new self(
            "Con seguro, la factura sale con el RTN de {$pagador}, y no está cargado. "
            .'Cargalo en Seguros y convenios y volvé a emitir: es una sola vez.'
        );
    }

    public static function faltaElTipoDeDocumento(): self
    {
        return new self('Decí qué documento es: RTN, identidad o pasaporte. El papel imprime la etiqueta que corresponde.');
    }

    public static function eseDocumentoNoIdentificaAlCliente(string $tipo): self
    {
        return new self(
            "En la factura no se puede usar «{$tipo}» para identificar al cliente. "
            .'Sirven el RTN, la identidad y el pasaporte.'
        );
    }

    public static function elDocumentoNoTieneFormato(string $tipo): self
    {
        return new self(
            "Ese número no tiene forma de {$tipo}. El RTN y la identidad son solo dígitos, sin guiones ni espacios; "
            .'copialo del documento del cliente.'
        );
    }

    public static function noHayCaiVigente(string $tipo): self
    {
        return new self(
            "No hay ningún rango de CAI activo para {$tipo} en esta sede. "
            .'Dirección tiene que cargar la resolución del SAR en «Rangos de CAI» antes de facturar.'
        );
    }

    /**
     * 🔴 Emitir con el CAI vencido es emitir un documento que no vale.
     *
     * No es una advertencia: la factura no le sirve al cliente para nada
     * y al hospital le cuesta una multa.
     */
    public static function elCaiVencio(string $cai, string $fecha): self
    {
        return new self(
            "El CAI {$cai} venció el {$fecha}. Ningún documento emitido con él tiene validez. "
            .'Dirección tiene que cargar el rango nuevo que autorizó el SAR.'
        );
    }

    public static function elRangoSeAgoto(string $cai, string $hasta): self
    {
        return new self(
            "El rango del CAI {$cai} llegó a su último número ({$hasta}). "
            .'Dirección tiene que cargar el rango siguiente: los números no se reutilizan.'
        );
    }

    public static function faltaElNombreDelCliente(): self
    {
        return new self('Escribí a nombre de quién va la factura.');
    }

    public static function faltaElMotivo(): self
    {
        return new self('Escribí por qué se anula, con al menos diez caracteres. Una factura anulada sin motivo es lo primero que pregunta una auditoría.');
    }

    /**
     * 🔴 Anular sin autor no existe.
     *
     * Lo exige el CHECK `facturas_anulacion_completa` de la base, y con
     * razón: una factura anulada es lo primero que pregunta una
     * auditoría, y «no se sabe quién» no es una respuesta.
     */
    public static function sinQuienAnula(): self
    {
        return new self('No se pudo identificar quién anula la factura. Volvé a entrar al sistema e intentá de nuevo.');
    }

    /**
     * El período ya se declaró: la factura quedó firme.
     *
     * ⚠️ No es un permiso que le falte a quien anula. Es que el número
     * ya viajó en la declaración del mes, y moverlo después es una
     * inconsistencia entre lo declarado y lo emitido — de las que se
     * explican con una rectificativa, no con un botón.
     */
    public static function elPeriodoYaSeDeclaro(string $numero, string $mes, string $limite): self
    {
        return new self(
            'La factura '.$numero.' es de '.$mes.' y ese mes ya se declaró: el plazo para anularla '
            .'venció el '.$limite.'. Lo que corresponde ahora es una nota de crédito, no una anulación.'
        );
    }

    public static function laFacturaYaEstaAnulada(string $numero): self
    {
        return new self("La factura {$numero} ya está anulada.");
    }

    // ── Borradores de factura (ADR-0010) ──────────────────────────────

    public static function terminoElPlazoDeLosBorradores(string $hasta): self
    {
        return new self(
            "Los borradores de factura se podían usar hasta el {$hasta}. Para corregir una factura, anulala y "
            .'emití otra desde la cuenta del paciente.'
        );
    }

    public static function soloSeCorrigenFacturas(): self
    {
        return new self('El borrador solo se hace a partir de una factura, no de una nota de crédito o de débito.');
    }

    public static function eseBorradorYaNoEsta(): self
    {
        return new self('Ese borrador ya se emitió o se descartó. Buscá la factura en la lista.');
    }

    public static function laCuentaCambioDespuesDelBorrador(string $numero): self
    {
        return new self(
            "La cuenta {$numero} cambió después de guardar este borrador. Volvé a abrirlo, revisá los "
            .'renglones y guardalo otra vez.'
        );
    }

    public static function laCuentaDelBorradorNoSeAbre(string $numero, string $estado): self
    {
        return new self(
            "La cuenta {$numero} quedaría {$estado} y no se puede facturar otra vez. Si el paciente tiene otra "
            .'cuenta abierta en esta atención, cerrala o facturala primero.'
        );
    }

    public static function unRenglonSinCargo(string $descripcion): self
    {
        return new self("El renglón «{$descripcion}» no tiene su cargo en la cuenta: esta factura se corrige anulándola a mano.");
    }

    public static function eseRenglonNoSeCorrige(): self
    {
        return new self(
            'Uno de los renglones no es de esta cuenta, o es de una cirugía presupuestada. El paquete se '
            .'corrige en su presupuesto.'
        );
    }

    public static function quedariaSinRenglones(): self
    {
        return new self('La factura quedaría sin renglones. Dejá al menos uno.');
    }

    public static function faltaLaConstancia(): self
    {
        return new self('Hay un renglón exonerado: escribí el número de constancia de exonerado del cliente.');
    }

    public static function alEmitirElBorradorFaltaCobrar(string $saldo): self
    {
        return new self("Al paciente le falta pagar L {$saldo}. Elegí con qué lo paga; no se emite con saldo del paciente.");
    }

    public static function noSeEntiendeElNumero(string $deQue): self
    {
        return new self("No se entiende {$deQue} de uno de los renglones. Escribí solo números, con punto o coma para los decimales.");
    }

    public static function faltaElProductoDelRenglon(): self
    {
        return new self('Hay un renglón nuevo sin producto. Elegilo, o quitá ese renglón.');
    }

    /**
     * @param string $que «elegí de qué estante sale»
     */
    public static function leFaltaAlRenglon(string $producto, string $que): self
    {
        return new self("{$producto}: {$que}.");
    }

    public static function noPuedeRebajarHonorarios(): self
    {
        return new self('Rebajar un honorario es rebajarle al médico: solo lo hace dirección.');
    }

    public static function faltaElPorqueDelDescuento(string $deQue): self
    {
        return new self("Falta decir por qué se le rebaja en {$deQue}, con diez letras o más. Mientras tanto, ese descuento no se aplica.");
    }

    public static function elSaldoCambio(string $ahora): self
    {
        return new self("El saldo del paciente cambió: ahora le falta pagar L {$ahora}. Volvé a revisar y emití otra vez.");
    }
}
