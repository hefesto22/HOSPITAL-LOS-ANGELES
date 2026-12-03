<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

final class CargoException extends SihlaException
{
    public static function cantidadInvalida(string $item): self
    {
        return new self(
            "La cantidad de «{$item}» tiene que ser mayor que cero. "
            .'Para quitar algo que se cargó de más, anulá el cargo: así queda el rastro de los dos hechos.'
        );
    }

    public static function sinClaveDeIdempotencia(): self
    {
        return new self(
            'Falta la clave que distingue «lo volví a hacer» de «apreté dos veces». '
            .'Es un defecto del código que llama, no del usuario.'
        );
    }

    /**
     * Un honorario sin número: ni lo que cobra el médico, ni el pactado
     * del seguro, ni una lista real. Cobrar «lo que diga el tarifario»
     * sería cobrar el L 10 de relleno (Mauricio, 6-nov-2026).
     */
    public static function honorarioSinPrecio(string $item): self
    {
        return new self(
            "Escribí cuánto se cobra por «{$item}». Este honorario no tiene precio propio del médico "
            .'ni en el tarifario, así que el número lo pone quien lo carga.'
        );
    }

    /**
     * El precio de lista que se puede subir al cargar se sube, no se baja
     * (Mauricio, 16-nov-2026): cobrar menos es un descuento, y el
     * descuento va con su motivo en la banda de arriba.
     */
    public static function debajoDeLaLista(string $item, string $lista): self
    {
        return new self(
            "«{$item}» se puede cobrar a más de {$lista}, no a menos. Si va con rebaja, ponele el "
            .'descuento con su motivo.'
        );
    }

    /**
     * El honorario médico sin médico no le dice a nadie de quién es: ni
     * al paciente en la factura ni a la liquidación de fin de mes.
     */
    public static function honorarioSinMedico(): self
    {
        return new self(
            'Elegí de qué médico es el honorario. Escribí su nombre en el buscador o en «¿De quién es el honorario?».'
        );
    }

    /**
     * ⚠️ El mensaje NO pide autorización de nadie, y eso es a propósito.
     *
     * Decía «y quién lo autoriza», y quien lo leía entendía que había que
     * ir a buscar a un médico. No hay tal cosa: el descuento lo da quien
     * cobra. Lo único obligatorio es la razón, y el sistema guarda solo
     * quién la escribió. Un mensaje que manda a pedir un permiso que no
     * existe frena la atención y termina en que nadie da el descuento.
     */
    public static function descuentoSinMotivo(): self
    {
        return new self(
            'Escribí por qué se da el descuento, en al menos diez caracteres. '
            .'Lo puede dar cualquiera que cobre —no hace falta buscar al médico—, pero la razón queda '
            .'guardada con tu nombre, y es la única respuesta cuando alguien pregunte dentro de seis meses.'
        );
    }

    public static function descuentoEnDosFormas(string $item): self
    {
        return new self(
            "El descuento sobre «{$item}» viene como monto y como porcentaje a la vez. "
            .'Es uno u otro: con los dos, cuál manda lo decidiría el orden del código.'
        );
    }

    public static function porcentajeDeDescuentoInvalido(string $item): self
    {
        return new self(
            "El porcentaje de descuento sobre «{$item}» tiene que estar entre 0 y 100 %."
        );
    }

    /**
     * 🔴 El tope que mantiene el esquema del lado legal.
     *
     * El descuento total de una línea —el de ley más el del hospital— no
     * puede pasar del descuento de ley MÁXIMO de esa categoría. Dos
     * cosas dependen de eso, y las dos importan:
     *
     *   · **Legal.** Si un paciente sin derecho recibiera más que el
     *     adulto mayor de cuarta edad, el beneficio del Artículo 30 se
     *     invertiría: el que la ley protege pagaría más que el resto.
     *   · **Económica.** El precio de lista se calculó dividiendo por
     *     ese mismo máximo, así que cualquier descuento por debajo del
     *     tope respeta el piso de margen, y cualquiera por encima lo
     *     rompe. Es la misma cuenta vista al revés.
     */
    public static function descuentoSuperaElTopeDeLey(
        string $item,
        string $total,
        string $tope,
    ): self {
        return new self(
            "El descuento sobre «{$item}» llega a {$total} y el máximo es {$tope}. "
            .'Ese tope es el descuento de ley más alto de esta categoría: pasarlo dejaría al '
            .'paciente sin derecho pagando menos que el adulto mayor, y rompería el piso de margen.'
        );
    }

    /**
     * El tope de adentro: el que puso la dirección, no la ley.
     *
     * Se verifica ANTES que el techo legal porque es el más estricto de
     * los dos y el que el mostrador puede entender: «para este paciente
     * el máximo es 10 %» es accionable, «el descuento total no puede
     * pasar del máximo de la categoría» no lo es.
     */
    public static function descuentoComercialSuperaLaPolitica(
        string $item,
        string $aplicado,
        string $tope,
        string $aQuien,
    ): self {
        return new self(
            "El descuento del hospital sobre «{$item}» es de {$aplicado}, y para {$aQuien} el máximo es {$tope}. "
            .'Ese límite lo puso la dirección, no la ley: cambiarlo se decide arriba, no en el mostrador.'
        );
    }

    public static function sinMargenParaDescuentoComercial(string $item, string $aQuien): self
    {
        return new self(
            "Sobre «{$item}» no se le agrega descuento del hospital a {$aQuien}: ya lleva el descuento de "
            .'ley más alto de la categoría, que es el mismo techo con el que se calculó el precio de lista. '
            .'Un punto más no saldría del precio, saldría del margen.'
        );
    }

    /**
     * El precio de farmacia no cubre nada del descuento de ley (2-dic-2026):
     * ya es el precio real, y la dirección no dejó espacio para rebajarlo.
     */
    public static function sinDescuentoDelHospitalEnFarmacia(string $item): self
    {
        return new self(
            "Sobre «{$item}» no hay descuento del hospital: en «Márgenes y recargos» el precio de farmacia "
            .'no cubre nada del descuento de ley, así que ya es el precio real. El de ley se aplica igual.'
        );
    }

    public static function sinDescuentoDelHospitalEnServicios(string $item, string $aQuien): self
    {
        return new self(
            "Sobre «{$item}» no se le agrega descuento del hospital a {$aQuien}: en servicios lleva solo el de "
            .'ley. El descuento del hospital en servicios es para quien no tiene el de ley, y siempre por debajo de él.'
        );
    }

    public static function descuentoEnServiciosSuperaElTope(
        string $item,
        string $aplicado,
        string $tope,
        string $aQuien,
    ): self {
        return new self(
            "El descuento del hospital sobre «{$item}» es de {$aplicado}, y para {$aQuien} el máximo es {$tope}. "
            .'En servicios el tope sale de la ley: queda debajo de lo que la ley le da a la tercera edad, para que '
            .'nadie más joven pague menos que un adulto mayor.'
        );
    }

    public static function descuentoDeLaCuentaSuperaElTope(string $item, string $aplicado, string $tope): self
    {
        return new self(
            "El descuento de la cuenta sobre «{$item}» es de {$aplicado}, y en porcentaje llega hasta {$tope}."
        );
    }

    public static function descuentoMayorQueElCargo(string $item): self
    {
        return new self(
            "El descuento sobre «{$item}» es mayor que el cargo. "
            .'Revisá el monto: un descuento que deja el total en negativo sería el hospital pagándole al paciente.'
        );
    }

    public static function sinPrecio(string $item, string $convenio, string $fecha): self
    {
        return new self(
            "«{$item}» no tiene precio definido para {$convenio} al {$fecha}. "
            .'Cargalo en el tarifario antes de cobrarlo — o si es una cortesía, dale precio cero y dejalo escrito.'
        );
    }

    /**
     * @param numeric-string $pedido
     * @param numeric-string $hay
     */
    public static function sinExistenciaSuficiente(
        string $item,
        string $almacen,
        string $pedido,
        string $hay,
    ): self {
        return new self(
            "No hay suficiente «{$item}» en {$almacen}: se piden {$pedido} y hay {$hay}. "
            .'No se cargó nada. Buscalo en otro almacén, pedí un traslado, o si de verdad se '
            .'consumió lo que no estaba registrado, hay que ajustar el inventario primero — con motivo.'
        );
    }

    /**
     * El examen de adentro gasta pruebas de un kit y en el laboratorio ya
     * no hay (Mauricio, 16-nov-2026: «cuando el stock es 0 no se pueden
     * agregar más de esos exámenes en el hospital, pero sí de laboratorio
     * externo»).
     */
    public static function sinPruebas(string $examen, string $insumo, string $almacen, string $hacen, string $hay): self
    {
        return new self(
            "No quedan pruebas de «{$insumo}» en {$almacen} para «{$examen}»: hacen falta {$hacen} y hay {$hay}. "
            .'No se cargó. Si la muestra se manda afuera, cargá el examen de laboratorio externo; '
            .'si llegó un kit nuevo, recibilo primero en Recibir mercadería.'
        );
    }

    /**
     * El examen gasta reactivos y la sede no tiene dónde guardarlos.
     */
    public static function sinAlmacenDelLaboratorio(string $examen): self
    {
        return new self(
            "«{$examen}» gasta reactivos, pero esta sede no tiene almacén de laboratorio. Se crea en "
            .'Hospital → Almacenes (stock del servicio, del servicio de laboratorio), o se le quita lo que '
            .'gasta en su ficha.'
        );
    }

    /**
     * Un servicio que gasta un insumo —la hora de oxígeno, que se resta
     * del tanque (2-dic-2026)— y no alcanza en el almacén donde está.
     */
    public static function noAlcanzaElInsumo(string $servicio, string $insumo, string $almacen, string $hacen, string $hay): self
    {
        return new self(
            "No alcanza «{$insumo}» en {$almacen} para «{$servicio}»: hacen falta {$hacen} y hay {$hay}. "
            .'No se cargó. Si llegó una recarga, recibila primero en Recibir mercadería.'
        );
    }

    /**
     * El servicio gasta un insumo y la sede no tiene ningún almacén donde
     * anotarlo.
     */
    public static function insumoSinAlmacen(string $servicio, string $insumo): self
    {
        return new self(
            "«{$servicio}» gasta «{$insumo}», pero esta sede no tiene almacenes. Se crean en Hospital → "
            .'Almacenes, o se le quita lo que gasta en su ficha.'
        );
    }

    /**
     * Quien carga tiene permiso para cargar, pero no para cargar ESTO.
     *
     * El caso es el del laboratorio: registra al paciente ambulatorio y
     * le carga sus exámenes, pero el catálogo entero está a un clic y
     * una noche de hospitalización cargada desde ahí no la corrige
     * nadie — se descubre en la factura, con el paciente ya en la puerta.
     */
    public static function noEsDeSuArea(string $item, string $tipo): self
    {
        return new self(
            "«{$item}» es {$tipo}, y desde tu área solo se cargan las tuyas. Si de verdad hay que "
            .'agregarlo a esta cuenta, lo hace caja o admisión — que es quien responde por lo que '
            .'se le cobra al paciente.'
        );
    }

    public static function necesitaAlmacen(string $item): self
    {
        return new self(
            "«{$item}» descuenta existencia, así que hay que decir de qué almacén sale. "
            .'Un consumo sin almacén es inventario que desaparece sin responsable.'
        );
    }

    public static function noEstaEnEseAlmacen(string $item, string $almacen): self
    {
        return new self(
            "«{$item}» no está en {$almacen}. Elija uno de los almacenes donde está, o muévalo "
            .'primero desde Existencias para que quede claro de dónde sale.'
        );
    }

    public static function noHayEseEnvaseEnEseAlmacen(string $item, string $envase, string $almacen): self
    {
        return new self(
            "En {$almacen} no hay {$envase} de «{$item}». Cárguelo como lo que sí hay ahí —el envase "
            .'más chico o la unidad suelta—, o corrija lo que hay en Existencias → Lugares.'
        );
    }

    public static function yaNoSeAnula(string $estado): self
    {
        return new self(
            "Este cargo está {$estado} y ya no se anula directo. "
            .'Un cargo facturado se corrige con nota de crédito, que consume su propio CAI (Acuerdo 481-2017).'
        );
    }

    public static function motivoDeAnulacionCorto(): self
    {
        return new self(
            'El motivo de la anulación tiene que explicar qué pasó, en al menos diez caracteres. '
            .'«Error» no le sirve a nadie dentro de seis meses.'
        );
    }

    public static function itemNoVigente(string $item, string $fecha): self
    {
        return new self(
            "«{$item}» no estaba vigente al {$fecha}. "
            .'Si el servicio se prestó igual, reabrí su vigencia: el catálogo tiene historia, no un interruptor.'
        );
    }
}
