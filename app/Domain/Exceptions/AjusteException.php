<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Lo que impide asentar un ajuste.
 *
 * Casi todas estas negativas existen para que el ajuste no se convierta
 * en lo que es en la mayoría de los sistemas: el lugar donde un faltante
 * desaparece sin que nadie tenga que explicarlo.
 */
final class AjusteException extends SihlaException
{
    public static function sinLineas(): self
    {
        return new self(
            'Un ajuste sin productos no ajusta nada. Agregá al menos una línea con su cantidad '
            .'y su motivo.'
        );
    }

    public static function faltaElMotivo(): self
    {
        return new self(
            'Falta explicar qué pasó, con al menos diez caracteres. El motivo tipificado dice la '
            .'categoría —rotura, derrame, vencido—; esto es el caso concreto, y es lo único que '
            .'va a quedar para entenderlo dentro de un año.'
        );
    }

    public static function laCantidadDebeSerPositiva(string $item): self
    {
        return new self(
            "La cantidad de {$item} tiene que ser mayor que cero. El signo lo pone el motivo, no "
            .'el número: para que sume se elige un motivo de entrada.'
        );
    }

    public static function elMotivoNoAdmiteEsaDireccion(string $motivo, bool $esEntrada): self
    {
        $direccion = $esEntrada ? 'sumar' : 'restar';

        return new self(
            "El motivo «{$motivo}» no puede {$direccion} existencia. Dejar que cualquier motivo "
            .'vaya en cualquier dirección es cómo un faltante se asienta como sobrante y '
            .'desaparece del reporte.'
        );
    }

    public static function elMotivoNoEsDeEseTipo(string $motivo, string $tipo): self
    {
        return new self(
            "El motivo «{$motivo}» no corresponde a un ajuste de tipo «{$tipo}». Mezclarlos "
            .'rompe el reporte que separa la merma del vencimiento, que es justamente el que se '
            .'mira para saber si el hospital compra de más.'
        );
    }

    public static function noSeCreaAMano(string $tipo): self
    {
        return new self(
            "Un ajuste de tipo «{$tipo}» no se crea a mano: nace del cierre de un conteo físico, "
            .'con la evidencia de lo que se contó detrás. Poder escribirlo directo sería poder '
            .'declarar un faltante sin haber contado nada.'
        );
    }

    /**
     * 🔴 §9.F11 — el ajuste directo de un controlado no existe.
     */
    public static function esUnControlado(string $item): self
    {
        return new self(
            "{$item} es un medicamento controlado y su existencia NO se ajusta directamente. "
            .'Toda entrada y toda salida de un controlado pasa por el libro de estupefacientes '
            .'y psicotrópicos, con folio, saldo corrido y doble firma. El ajuste libre de un '
            .'controlado es el mecanismo por el cual desaparece el fentanilo y el hospital '
            .'pierde la licencia.'
        );
    }

    public static function exigeAutorizacion(string $valor, string $tope): self
    {
        return new self(
            "Este ajuste vale L {$valor} al costo y el tope sin autorización es L {$tope}. "
            .'Necesita que lo autorice alguien de dirección; el nombre queda guardado en el '
            .'documento.'
        );
    }

    public static function elAutorizadorNoPuede(string $nombre): self
    {
        return new self(
            "{$nombre} no tiene rol para autorizar ajustes por encima del tope. Quien autoriza "
            .'es quien responde por la pérdida, y por eso no es el mismo que la registra.'
        );
    }

    public static function noSeAutorizaUnoMismo(): self
    {
        return new self(
            'No podés autorizar tu propio ajuste. Un tope que se levanta uno mismo no es un tope.'
        );
    }

    /**
     * Quién maneja el inventario de cada producto (21-dic-2026).
     */
    public static function noLoManejaSuArea(string $item, string $quienes): self
    {
        return new self(
            "{$item} no lo maneja tu área: su inventario es de {$quienes}. Lo recibe, lo mueve, lo "
            .'cuenta y lo ajusta quien lo maneja.'
        );
    }

    public static function noEsSuAlmacen(string $almacen): self
    {
        return new self(
            "No podés contar ni ajustar en {$almacen}: no es un almacén de tu área. Bodega "
            .'responde por la bodega central y los stocks de servicio; farmacia, por la '
            .'farmacia. Quien responde por el estante es quien lo cuenta.'
        );
    }

    public static function faltaQuienAjusta(): self
    {
        return new self(
            'No hay usuario autenticado. Un ajuste sin responsable es exactamente lo que este '
            .'documento existe para impedir.'
        );
    }

    public static function elLoteNoEsDelItem(string $item, string $lote): self
    {
        return new self(
            "El lote {$lote} no es de {$item}. Ajustar con el lote de otro producto deja los dos "
            .'kardex mal a la vez.'
        );
    }

    public static function faltaElLote(string $item): self
    {
        return new self(
            "{$item} se maneja por lote, así que hay que decir cuál se está ajustando. Sin lote "
            .'no hay forma de saber qué vencimiento se perdió ni de rastrear el producto hasta '
            .'el paciente si el laboratorio manda a retirarlo.'
        );
    }

    public static function motivoRetirado(string $motivo): self
    {
        return new self(
            "El motivo «{$motivo}» ya no se usa. Lo que se entrega a hospitalización y se cobra a la "
            .'cuenta del paciente ya sale del estante al cobrarlo; si además se baja acá, se descuenta '
            .'dos veces. Lo que se entrega y no se cobra va como «Uso en el laboratorio».'
        );
    }

    // ── El estante, desde Existencias (21-dic-2026) ───────────────────

    public static function sinLotesContados(string $item): self
    {
        return new self(
            "Falta anotar cuánto hay de {$item}: al menos un lote con su cantidad."
        );
    }

    public static function aperturaEnElFuturo(string $item): self
    {
        return new self(
            "La fecha de apertura de {$item} está en el futuro. Si el kit todavía no se abrió, dejala vacía."
        );
    }

    public static function aperturaSinLote(string $item): self
    {
        return new self(
            "Para anotar cuándo se abrió {$item} hace falta el número de lote: la apertura es de un lote, "
            .'no del producto.'
        );
    }

    public static function yaTuvoEntradas(string $item, string $almacen): self
    {
        return new self(
            "{$item} ya tuvo entradas en {$almacen}: lo que llega se recibe por Recibir mercadería, y si "
            .'el estante no cuadra con el sistema se corrige con un conteo físico. La carga inicial es '
            .'solo para el día que un producto empieza a llevar existencia.'
        );
    }

    public static function yaSeCargoElInicial(string $item, string $almacen): self
    {
        return new self(
            "El inventario inicial de {$item} en {$almacen} ya se cargó. Se carga una sola vez: lo que "
            .'llega después entra por Recibir mercadería, y si no cuadra se corrige con un conteo físico.'
        );
    }

    public static function yaTieneExistencia(string $item, string $almacen): self
    {
        return new self(
            "{$item} ya tiene existencia en {$almacen}. La carga inicial es para un estante que el sistema "
            .'ve vacío; para corregir lo que ya hay está el conteo físico.'
        );
    }

    public static function noPuedeQuitarleElInfinito(string $item, string $quienes): self
    {
        return new self(
            "{$item} está en stock infinito y también lo maneja {$quienes}. Pasarlo a existencia real "
            .'cambia cómo se cobra en todo el hospital: lo decide dirección desde Productos.'
        );
    }

    public static function noAlcanza(string $item, string $hay, string $pedido): self
    {
        return new self(
            "De {$item} hay {$hay} y anotaste {$pedido}. No se puede bajar más de lo que el sistema tiene: "
            .'si en el estante hay más, entró algo sin recibirse; si hay menos, lo corrige un conteo físico.'
        );
    }

    public static function soloQuedaVencido(string $item, string $sinVencer): self
    {
        return new self(
            "De {$item} sin vencer solo hay {$sinVencer}. Lo vencido no se gasta: se baja con el motivo "
            .'«Vencido», eligiendo su lote.'
        );
    }

    public static function elLoteNoTieneEso(string $item, string $lote, string $hay): self
    {
        return new self(
            "Del lote {$lote} de {$item} quedan {$hay}. Elegí otro lote o bajá menos."
        );
    }

    public static function yaEstaContadoSinCerrar(string $item, int $conteo, bool $seCorrigeContando): self
    {
        return new self(
            "{$item}: ese lote está contado en el conteo físico #{$conteo}, que sigue abierto, y no cuadró. "
            .($seCorrigeContando
                ? 'Usá «Contar»: lo deja en lo que hay y no se suma dos veces.'
                : 'Se corrige al cerrar ese conteo; subirlo ahora lo sumaría dos veces.')
        );
    }

    public static function loCorrigeElConteo(string $almacen): self
    {
        return new self("En {$almacen} lo contado se corrige al cerrar el conteo físico, y lo cierra otra persona.");
    }

    public static function faltaLaExplicacion(string $motivo): self
    {
        return new self(
            "Con el motivo «{$motivo}» hay que escribir qué pasó. El motivo dice la categoría; el texto, "
            .'el caso, y es lo que va a quedar para entenderlo.'
        );
    }

    public static function nadaQueBajar(): self
    {
        return new self(
            'No anotaste ninguna cantidad. Escribí cuánto usaste de lo que corresponda; lo que no usaste '
            .'dejalo vacío.'
        );
    }

    // ── Deshacer una baja (21-dic-2026) ───────────────────────────────

    public static function noSeDeshace(): self
    {
        return new self(
            'Eso no es una baja: una diferencia de conteo se corrige con otro conteo, y una carga inicial '
            .'con un conteo físico.'
        );
    }

    public static function yaSeDeshizo(): self
    {
        return new self(
            'Esa baja ya se deshizo. Mirá el historial del producto: la corrección dice cuándo y quién.'
        );
    }

    public static function soloQuienLaHizo(): self
    {
        return new self(
            'Una baja la deshace quien la hizo, el mismo día, o dirección. Pedíselo a dirección.'
        );
    }

    public static function deshacerMasDeLoBajado(string $bajado): self
    {
        return new self(
            "En esa baja salieron {$bajado}. Se puede devolver hasta eso: si era uno de dos, poné 1."
        );
    }
}
