<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| SIHLA — Reglas de negocio configurables
|--------------------------------------------------------------------------
|
| ⚠️ REGLA DE ORO DE ESTE ARCHIVO (§1.1):
|
|    Si un valor necesita HISTORIAL (vigencia) o varía POR SEDE,
|    NO va acá: va en base de datos.
|
| Acá viven los defaults estructurales y las reglas que son iguales para
| toda la instalación y que no hay que poder reconstruir hacia atrás.
|
| Ejemplos de lo que NO va acá, y por qué:
|
|   ✗ Precios              → tarifario con vigencia por convenio (ADR-0003)
|   ✗ % de descuento legal → cambian por ley; hay que saber cuál regía en
|                            la fecha del servicio de una factura de 2027
|   ✗ Márgenes por producto→ por categoría y con vigencia, en base de datos
|   ✗ Rangos de ISV por ítem → atributo del catálogo, por línea (§8.6.1)
|   ✗ % de cobertura de un seguro → columna del convenio, y congelado en
|                            cada cargo: cambia con cada renegociación
|
| Lo que sí va acá son los VALORES POR DEFECTO con los que se siembra la
| base, y las reglas técnicas que no cambian.
|
| Otra clínica cambia este archivo y su .env, y no toca una línea de código.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Identidad de la instalación
    |--------------------------------------------------------------------------
    */

    'organizacion' => [
        'nombre'       => env('SIHLA_ORGANIZACION', 'Hospital Los Ángeles'),
        'pais'         => env('SIHLA_PAIS', 'HN'),
        'moneda'       => env('SIHLA_MONEDA', 'HNL'),
        'zona_horaria' => env('APP_TIMEZONE', 'America/Tegucigalpa'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rangos de edad — DEFAULTS de siembra
    |--------------------------------------------------------------------------
    |
    | ⚠️ Estos son los valores con los que se SIEMBRA la tabla de rangos.
    | Los vigentes se leen de base de datos, porque la ley cambia.
    |
    | EN SALUD EL ÚNICO UMBRAL ES 60 (Art. 30 del Decreto 199-2006). La
    | cuarta edad existe —Decreto 45-2025, La Gaceta 37,047— pero reforma
    | el Art. 31, que es la Sección II de servicios básicos: energía, agua,
    | telecomunicaciones y cable. NO aplica a servicios médicos.
    |
    | Se siembra igual, para que extenderla a salud sea una fila y no un
    | despliegue. Ver docs/dominio-inventario-y-precios.md §4.4.
    |
    | El rango se calcula SIEMPRE contra la fecha del servicio, nunca
    | contra "hoy" ni contra la fecha de facturación (§4.3 de
    | docs/dominio-inventario-y-precios.md).
    |
    */

    'edad' => [
        'rangos_por_defecto' => [
            'normal'  => ['desde' => 0,  'hasta' => 59],
            'tercera' => ['desde' => 60, 'hasta' => 79],
            'cuarta'  => ['desde' => 80, 'hasta' => null],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Precios y márgenes
    |--------------------------------------------------------------------------
    */

    'precios' => [
        /*
         * Piso de margen sobre el costo promedio. 1.20 = 120 %.
         * El precio de lista se deriva del PEOR descuento posible del ítem
         * para que este piso se cumpla en todos los rangos de edad:
         *
         *   lista = costo × (1 + margen) / (1 − descuento_maximo)
         *
         * Es un default: el margen real es por categoría de producto y con
         * vigencia, en base de datos.
         */
        'margen_objetivo_por_defecto' => 1.20,

        /*
         * Si una entrada mueve el costo promedio más que esto, se alerta
         * antes de propagar el precio al mostrador. Un cero de más
         * digitado en el costo de una compra llega a la caja en segundos.
         */
        'umbral_alerta_variacion_costo' => 0.25,

        /*
         * El costo promedio se guarda con MÁS decimales que el dinero.
         * Redondear el promedio a 2 en cada entrada acumula error y a los
         * seis meses el valor de inventario no cuadra con contabilidad.
         */
        'decimales_costo'  => 4,
        'decimales_dinero' => 2,

        /*
         * ─────────────────────────────────────────────────────────────
         * RECARGO POR FRACCIONAR — el default (Mauricio, 11-oct-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * La caja es el precio de promoción; el blíster y la tableta
         * suelta salen más caros por unidad: abrir la caja deja sueltas
         * que se vencen, el blíster reenvasado lleva bolsa y etiqueta, y
         * vender suelto es más trabajo de mostrador.
         *
         * El que manda está en `margenes_objetivo`, por tipo de ítem y con
         * vigencia (pantalla «Márgenes y recargos»). Esto es solo lo que
         * recibe una fila nueva cuando nadie dijo otra cosa.
         */
        'recargo_por_fraccionar' => [
            'envase' => '0.10',
            'suelta' => '0.25',
        ],

        /*
         * ─────────────────────────────────────────────────────────────
         * REDONDEO DE LA LISTA — siempre HACIA ARRIBA (11-oct-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * Precios de mostrador, sin centavos raros: L 1.85 la tableta,
         * L 16.00 el blíster, L 145 la caja. Hacia arriba y nunca al más
         * cercano: redondear hacia abajo dejaría a la cuarta edad pagando
         * menos que el mínimo, que es pérdida.
         *
         * Cada escalón dice hasta dónde vale (sin incluir) y a qué paso
         * se sube. El último no tiene tope.
         */
        'redondeo_de_lista' => [
            ['menor_que' => '10', 'a' => '0.05'],
            ['menor_que' => '100', 'a' => '0.50'],
            ['menor_que' => null, 'a' => '1'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | ISV — Honduras
    |--------------------------------------------------------------------------
    |
    | El régimen es POR LÍNEA de ítem, nunca por factura ni por empresa
    | (Ley del ISV Art. 15 incisos b y d, §8.6.1). Acá solo van las tasas.
    |
    */

    'isv' => [
        'tasa_general'          => 0.15,
        'tasa_especial'         => 0.18,
        'rtn_obligatorio_desde' => 10000.00,
    ],

    /*
    |--------------------------------------------------------------------------
    | Inventario
    |--------------------------------------------------------------------------
    */

    'inventario' => [
        /*
         * Promedio ponderado MÓVIL contra existencia, no histórico.
         * Con existencia 0 o negativa el promedio se reinicia al costo
         * de la entrada.
         */
        'metodo_costeo' => 'promedio_ponderado_movil',

        /*
         * FEFO: sale primero lo que vence primero, no lo que entró primero.
         * En medicamentos, FIFO produce vencimientos en anaquel.
         */
        'politica_salida' => 'fefo',

        'dias_alerta_vencimiento' => [90, 60, 30],

        /*
         * Un envase multidosis abierto suele vencer mucho antes que la
         * fecha impresa. El valor real es por producto; esto es el default.
         */
        'horas_caducidad_post_apertura_por_defecto' => 24,

        /*
         * ¿El producto nuevo arranca con stock infinito? (13-oct-2026)
         *
         * Mauricio: «por defecto que el infinito esté marcado». Mientras
         * el inventario del hospital se cuadra, casi todo lo que se crea
         * todavía no tiene existencia cargada, y olvidarse de marcarlo
         * deja el producto sin poder cargarse a las cuentas.
         *
         * Es configuración y no un `true` en el formulario porque el día
         * que el inventario esté cuadrado esto tiene que pasar a false
         * sin tocar código: desde ahí, lo nuevo entra con stock real.
         * Solo propone el interruptor de la ficha; no cambia los que ya
         * existen.
         */
        'stock_infinito_al_crear' => filter_var(env('SIHLA_STOCK_INFINITO_AL_CREAR', true), FILTER_VALIDATE_BOOL),

        /*
        |----------------------------------------------------------------
        | Conteo físico y ajustes
        |----------------------------------------------------------------
        */

        /*
         * Hasta cuánto puede ajustar bodega o farmacia sin que lo
         * autorice nadie, en lempiras al COSTO PROMEDIO y por documento.
         *
         * ⚠️ Va entre comillas a propósito. Un `1000.00` suelto sería un
         * float, y el §8.6.2 prohíbe el punto flotante para dinero: el
         * tope se lee como texto y entra directo a bcmath.
         *
         * En lempiras y no en unidades porque 500 gasas y 2 ampollas de
         * inmunoglobulina son el mismo número y no son el mismo hecho.
         */
        'tope_ajuste_sin_autorizacion' => env('SIHLA_TOPE_AJUSTE', '1000.00'),

        /*
         * Quién puede autorizar por encima del tope. Nunca el mismo que
         * registra: el servicio lo verifica.
         */
        'roles_que_autorizan_ajuste' => ['direccion'],

        /*
         * ¿El laboratorio controla su estante sin pedirle a nadie?
         * (Mauricio, 23-dic-2026: «laboratorio no le pide a nadie, él
         * controla todo»). En su estante, «Contar» corrige la existencia
         * al guardar y no hay tope en lempiras. En `false` vuelve a la
         * regla de los demás: el conteo lo cierra otra persona y por
         * encima del tope autoriza dirección.
         */
        'laboratorio_controla_su_estante' => true,

        /*
         * A partir de qué diferencia (en unidades de dispensación) una
         * línea de conteo exige que alguien vuelva a contar antes de
         * poder cerrar.
         *
         * Cero = cualquier diferencia exige recuento, que es lo correcto
         * para controlados e implantes caros. Se puede subir por conteo
         * desde la pantalla: contar gasas con tolerancia cero es perder
         * la tarde.
         */
        'tolerancia_recuento_por_defecto' => '0',

        /*
         * Cuántas líneas admite un conteo. No es un capricho de tamaño:
         * cerrarlo bloquea la fila de costo y la de existencia de cada
         * producto que toca, y una transacción larga sobre el inventario
         * frena la farmacia entera (§13.5). Conteos más grandes se parten
         * por sección del estante.
         */
        'maximo_lineas_por_conteo' => 300,

        /*
         * ¿EL HOSPITAL DA DESCUENTOS PROPIOS, ADEMÁS DE LOS DE LEY?
         *
         * Hospital Los Ángeles hoy NO: lo único que descuenta es el
         * Artículo 30, que se aplica solo desde «Descuentos de ley». Con
         * esto en `false` desaparecen la pantalla «Descuentos» y el campo
         * «Descuentos que aplican» de la ficha del ítem.
         *
         * ⚠️ Se esconde, NO se borra, y la diferencia importa:
         *
         *   · La tabla `descuentos` y el paso 3 de `CalculadoraDeCargo`
         *     siguen en pie. Un cargo viejo que hubiera usado un
         *     descuento comercial sigue pudiendo explicar su factura.
         *   · Un hospital termina dando descuentos —a empleados, a un
         *     convenio de cortesía, a una promoción—. El día que pase,
         *     esto se pone en `true` y la pantalla vuelve entera.
         *
         * 🔴 Y esconderla arregla algo concreto: cuando existía, era el
         * primer lugar donde alguien buscaba el descuento del adulto
         * mayor, y ahí NO está. Duplicar la ley con nombre propio hacía
         * que un paciente pudiera recibir 25 % de ley + 25 % comercial.
         */
        'usa_descuentos_propios' => false,

        /*
         * QUÉ CATEGORÍA SE PROPONE AL ELEGIR EL TIPO DE ÍTEM.
         *
         * Un medicamento va a MEDICAMENTOS, un estudio de laboratorio a
         * LABORATORIO. Es evidente para quien carga y por eso mismo no
         * tiene por qué tener que elegirlo dos veces.
         *
         * ⚠️ PROPONE, no impone: se escribe solo si la categoría está
         * vacía, y se puede cambiar. Las gasas son «insumo» pero pueden
         * ir a MATERIAL DE CURACIÓN o a DESCARTABLES según cómo agrupe
         * cada hospital, y esa decisión no la toma un mapa.
         *
         * Los tipos que NO están acá —servicio, procedimiento, paquete,
         * otro— no proponen nada: caben en varias categorías y adivinar
         * mal cuesta más que preguntar.
         *
         * La clave es el `value` del enum `TipoItem`; el valor, el CÓDIGO
         * de la categoría. Si el código no existe, no se propone nada y
         * no pasa nada — por eso la clínica siguiente puede renombrar sus
         * categorías sin que esto reviente.
         */
        /*
         * ─────────────────────────────────────────────────────────────
         * QUÉ PARTE DEL CATÁLOGO PUEDE CARGAR CADA ROL
         * ─────────────────────────────────────────────────────────────
         *
         * `Create:Cargo` contesta «¿puede cargar?». Esto contesta «¿puede
         * cargar QUÉ?», que un permiso de Shield no puede: los permisos
         * son por MODELO, y el mismo `Cargo` sirve para un hemograma y
         * para una cesárea.
         *
         * Laboratorio registra al paciente que llega solo con una orden,
         * le abre la cuenta y le carga los exámenes. Sin este mapa
         * también podría cargarle una noche de hospitalización — no por
         * maldad, sino porque el selector se la ofrece.
         *
         * Un rol que NO aparece acá no tiene restricción: caja, admisión,
         * enfermería y dirección cargan cualquier cosa, que es lo que
         * tienen que poder hacer.
         *
         * Los valores son los del enum `TipoItem`.
         */
        'cargos_por_rol' => [
            'laboratorio' => ['estudio_laboratorio'],
            'imagenes'    => ['estudio_imagen'],

            /*
             * Las consultas son `honorario` en el catálogo (CON-…), y los
             * procedimientos menores —curaciones, inyecciones, sala de
             * procedimientos— son `procedimiento`.
             */
            'consulta_externa' => ['honorario', 'procedimiento'],

            /*
             * Farmacia carga a la cuenta lo que despacha
             * (`MatrizDePermisosSeeder`). Hasta el 21-oct-2026 la pantalla
             * le pedía `Update:Cuenta` para agregar y no lo tiene, así que
             * no cargaba nada; con `CuentaPolicy::cargar()` puede, y esto
             * la deja en lo suyo y no en una noche de hospitalización.
             */
            'farmacia' => ['medicamento', 'insumo'],
        ],

        'categoria_por_tipo' => [
            'medicamento'         => 'MED',
            'insumo'              => 'MTC',
            'estudio_laboratorio' => 'LAB',
            'estudio_imagen'      => 'RX',
            'estancia'            => 'HOS',
            'honorario'           => 'CON',
        ],

        /*
         * 🔴 APAGADO DESDE 2026-08-29: EL HOSPITAL SÍ DIVIDE.
         *
         * Arrancó en modo único —un estante para todo— y dejó de serlo el
         * día que se separó FARMACIA de BODEGA. Son dos lugares físicos
         * distintos, con dos llaves distintas, y desde bodega salen los
         * carros de paro y los carritos de piso.
         *
         * Con esto en `false`, el formulario del almacén vuelve a mostrar
         * «Tipo» y «Servicio dueño», que es lo que permite crear
         * «CARRITO ROJO 1» como stock de un servicio y no como una bodega
         * central más.
         *
         * La migración `2026_08_29_100000_farmacia_y_bodega_son_dos_estantes`
         * reclasificó lo que ya existía: el almacén único pasó a farmacia
         * de venta —que es de donde se venía dispensando— y nació la
         * bodega. El kardex histórico no se tocó: cada movimiento sigue
         * diciendo de qué estante salió.
         *
         * Volver a `true` NO reagrupa nada; solo esconde el campo. La
         * vuelta atrás es reclasificar los almacenes, no la bandera.
         */
        'modo_almacen_unico' => false,

        /*
         * Qué estantes toca cada rol, por TIPO de almacén.
         *
         * Se deriva del tipo y no de una asignación usuario↔almacén: el
         * dato ya está, y una tabla más sería una pantalla más y un
         * mantenimiento más para decir lo mismo.
         *
         * Un rol que NO aparece acá no tiene restricción —dirección,
         * auditoría—, y por eso siempre hay alguien que puede cerrar el
         * conteo de cualquier almacén sin romper el control de cuatro
         * ojos.
         *
         * Los valores son los del enum `TipoAlmacen`.
         */
        /*
         * ─────────────────────────────────────────────────────────────
         * QUÉ RESTRINGE ESTE MAPA, Y QUÉ NO
         * ─────────────────────────────────────────────────────────────
         *
         * Restringe CONTAR y AJUSTAR: cada quien responde por el estante
         * que abre con su llave. Es el control de cuatro ojos del §5, y
         * está probado en `PoliticasDeInventarioTest`.
         *
         * 🔴 NO restringe VER. La pantalla de Existencias muestra el
         * inventario entero a cualquiera que pueda entrar: farmacia tiene
         * que poder ver que bodega tiene cuarenta cajas para pedir la
         * reposición. Ver no descuadra nada; tocar sí.
         *
         * 🔴 NO restringe el DESTINO de un traslado, solo el origen.
         * El traslado más frecuente del hospital es BODEGA → FARMACIA, y
         * bodega no tiene la farmacia en su lista. Exigiendo los dos
         * lados, ese traslado no lo podría hacer nadie más que dirección
         * —y la reposición diaria quedaría esperando a que alguien de
         * dirección esté disponible—. Se exige el ORIGEN, que es donde
         * queda el faltante si algo sale mal; empujar mercadería a un
         * estante ajeno no produce un faltante sino un sobrante, con
         * nombre y hora en el kardex. Está en `TrasladadorDeExistencias`.
         *
         * Un rol que NO aparece acá no tiene restricción —dirección,
         * auditoría—, y por eso siempre hay alguien que puede cerrar el
         * conteo de cualquier almacén sin romper el control de cuatro
         * ojos.
         *
         * ⚠️ `stock_de_servicio` es de BODEGA: los carritos y el carro de
         * paro los repone quien baja la mercadería, no quien dispensa en
         * el mostrador.
         *
         * Los valores son los del enum `TipoAlmacen`. `almacen_unico`
         * sigue en las dos listas por el histórico: los almacenes que
         * nacieron antes de partir los estantes conservan ese tipo.
         */
        /*
         * Los roles que se SUMAN encima de otro (7-dic-2026): no cuentan
         * para «este usuario tiene un rol sin restricción». Sin esto, a un
         * laboratorista con «reportes» le quedaba el catálogo y los
         * estantes abiertos, porque «reportes» no está en los mapas.
         */
        'roles_que_se_suman' => ['reportes'],

        'almacenes_por_rol' => [
            'bodega'   => ['almacen_unico', 'bodega_central', 'stock_de_servicio'],
            'farmacia' => ['almacen_unico', 'farmacia_venta', 'farmacia_interna'],
            /*
             * Laboratorio: SU estante, el stock de servicio del servicio de
             * laboratorio. Ahí recibe los kits y de ahí salen las pruebas
             * (16-nov-2026). `servicio:<tipo>` = el stock de ese servicio.
             */
            'laboratorio' => ['servicio:laboratorio'],
        ],

        /*
         * Los roles que en «Existencias» y «Recibir mercadería» VEN solo su
         * estante, no todo el inventario. Bodega y farmacia ven todo y
         * operan lo suyo; laboratorio ve sus kits (16-nov-2026).
         */
        'ven_solo_su_almacen' => ['laboratorio'],

        /*
         * Quién maneja el inventario de cada producto (21-dic-2026).
         * Mauricio: «que se seleccione desde dónde se maneja el inventario
         * —laboratorio, farmacia, bodega—; si lo maneja laboratorio, los
         * otros no pueden tocar esas existencias». La clave es el ROL, el
         * mismo de `almacenes_por_rol`; el valor, cómo se lee en pantalla.
         * Cada producto guarda su lista en `items.manejan_inventario`
         * (`ProductosDelRol`).
         */
        'areas_de_inventario' => [
            'farmacia'    => 'Farmacia',
            'bodega'      => 'Bodega',
            'laboratorio' => 'Laboratorio',
        ],

        /* Lo de siempre: lo reciben, lo mueven y lo cuentan farmacia y bodega. */
        'areas_por_defecto' => ['farmacia', 'bodega'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Facturación
    |--------------------------------------------------------------------------
    |
    | La CUENTA del paciente acumula cargos de todos los turnos y de todo
    | el personal mientras el encuentro está abierto. La FACTURA es el
    | documento fiscal, se emite UNA sola vez al alta o al pago, y es
    | inmutable (ADR-0004). No son la misma entidad.
    |
    */

    'facturacion' => [
        /*
         * Doble umbral de alerta del CAI: porcentaje de rango consumido
         * Y días restantes a la fecha límite. Quedarse sin CAI en un
         * hospital significa no poder dar de alta pacientes.
         */
        'alerta_cai_porcentaje_rango' => 0.80,
        'alerta_cai_dias_restantes'   => 30,

        /*
         * 🔴 ARRIBA DE ESTE MONTO, LA FACTURA EXIGE RTN.
         *
         * El §8.6 lo dice y el SAR lo revisa: se permite «CONSUMIDOR
         * FINAL» salvo cuando la venta supera este umbral, donde los
         * datos del cliente son obligatorios. En un hospital se cruza
         * constantemente —una sola noche de hospitalización lo pasa—, y
         * por eso el sistema BLOQUEA la emisión, no avisa.
         *
         * Es configurable porque es un número de la ley, y los números
         * de la ley cambian sin avisarle a nadie.
         */
        'umbral_rtn_obligatorio' => '10000.00',

        /*
         * Cómo se llama el cliente cuando no da sus datos y la venta no
         * llega al umbral.
         */
        'consumidor_final' => 'CONSUMIDOR FINAL',

        /*
         * ─────────────────────────────────────────────────────────────
         * 🔴 HASTA QUÉ DÍA SE PUEDE ANULAR UNA FACTURA
         * ─────────────────────────────────────────────────────────────
         *
         * El hospital declara el mes anterior el día 10. Hasta el 9 se
         * puede anular una factura de ese mes; a partir del 10 ya se
         * declaró y anularla sería mover un número que el SAR ya tiene.
         *
         * Ejemplo: todo lo emitido del 1 al 31 de julio se puede anular
         * hasta el 9 de agosto. El 10 de agosto se declara julio, y
         * desde ese momento esas facturas quedan firmes.
         *
         * El límite lo pone el sistema y no la buena memoria de quien
         * está en caja: pasado el día, el botón de anular no está.
         *
         * Es configurable porque es una fecha administrativa, no una
         * ley: el día que el contador cambie el calendario, se cambia
         * acá y no en el código.
         */
        'dia_limite_anulacion' => 9,

        /*
         * ⏳ EDITAR FACTURAS DE SEGURO: HASTA ESTE DÍA, INCLUSIVE (ADR-0010).
         *
         * Función temporal que pidió Mauricio (21-dic-2026). Desde el día
         * siguiente no hay botón ni servicio que las edite. Las ya
         * editadas quedan como están.
         *
         * Era hasta el 31-dic-2026; el 1-ene-2027 la corrió al 5 porque
         * en diciembre no alcanzaron. Diciembre se declara después del 9
         * (`dia_limite_anulacion`), y declarada ya no se edita igual.
         *
         * Escrita acá y no en el `.env`: moverla es una decisión que
         * queda en un commit, no algo que cambie de un servidor a otro.
         */
        'edicion_hasta' => '2027-01-05',

        /*
         * ⚠️ LEYENDAS DE LA FACTURA — CONFIRMAR CON EL SAR.
         *
         * El texto exacto que debe llevar impreso un documento fiscal lo
         * fija la normativa, y es parte de lo que sigue abierto en la
         * pregunta #1 de `docs/dominio.md`. Están acá, en config, para
         * que corregirlas el día que el SAR conteste sea editar una
         * línea y no tocar una vista.
         */
        'leyendas' => [
            'La factura es beneficio de todos, exíjala',
        ],

        /*
         * TOPE DEL DESCUENTO DEL HOSPITAL, cuando no hay uno de ley del
         * cual colgarse.
         *
         * Para todo lo que está en el Artículo 30, el tope lo pone la ley
         * misma: el descuento total de una línea no puede pasar del
         * descuento legal MÁS ALTO de esa categoría (40 % en
         * medicamentos). Eso mantiene dos cosas a la vez —que nadie
         * reciba más que el adulto mayor, y que el piso de margen no se
         * rompa— sin configurar nada.
         *
         * Este número es solo para lo que queda FUERA del Art. 30:
         * cafetería, parqueo, alquileres. Ahí no hay máximo legal, así
         * que lo pone la dirección.
         */
        'tope_descuento_comercial' => '0.30',

        /*
         * ─────────────────────────────────────────────────────────────
         * CUÁNTO REBAJA EL HOSPITAL POR SU CUENTA, SEGÚN A QUIÉN
         * ─────────────────────────────────────────────────────────────
         *
         * Esto NO es ley: es política de dirección, y por eso vive acá y
         * no en `descuentos_legales`. Los tres números son los aprobados:
         *
         *   · Cuarta edad (80+)    → 0 %. Ya recibe el 40 % de ley, que
         *     ES el techo con el que se calculó el precio de lista. Un
         *     punto más no sale del precio: sale del margen.
         *   · Tercera edad (60-79) → hasta 10 % sobre el 25 % de ley.
         *     Total 35 %, que deja al de 80 años pagando menos que al de
         *     65. Ese orden es lo que mantiene el esquema del lado legal.
         *   · Sin descuento de ley → hasta 30 %.
         *
         * ⚠️ Bajarlos es seguro. SUBIRLOS no alcanza para pasar el techo
         * de ley: `CalculadoraDeCargo` verifica ese techo aparte y
         * rechaza el cargo igual. Esta política solo puede ser más
         * estricta que la ley, nunca más floja.
         *
         * Las claves son los `value` de `RangoEdad`, más `sin_rango`
         * para la línea que no lleva descuento legal.
         */
        'descuento_comercial_por_rango' => [
            'sin_rango' => '0.30',
            'tercera'   => '0.10',
            'cuarta'    => '0.00',
        ],

        /*
         * CON EL PRECIO REAL, EL DESCUENTO DEL HOSPITAL ENTERO (7-dic-2026)
         *
         * Con «Márgenes y recargos» en 0 % lo escrito en farmacia es el
         * precio real, y el descuento del hospital en farmacia quedaba en
         * cero. La dirección lo quiere igual (Angela, por Mauricio): con
         * 0 % rigen los números de arriba enteros —hasta 30 % a quien no
         * tiene de ley, +10 % a la tercera edad—, aunque eso deje el
         * precio por debajo de lo escrito. En `false`, con 0 % no hay
         * descuento del hospital en farmacia. Con un porcentaje entre 0 y
         * el de ley sigue la regla proporcional de
         * `PoliticaDeDescuentoComercial`.
         */
        'descuento_en_farmacia_con_precio_real' => true,

        /*
         * EN SERVICIOS, CUÁNTO MÁS ABAJO DE LA TERCERA EDAD (11-oct-2026)
         *
         * Los números de arriba son de medicamentos. En los servicios del
         * Art. 30 el tope del hospital no se configura: para quien no
         * tiene descuento de ley es lo que la ley le da a la tercera edad
         * en esa categoría MENOS este colchón. Con 5 puntos: 20 % en
         * hospitalización y consulta general, 25 % en especialista,
         * cirugía, laboratorio y rayos X. Tercera y cuarta edad llevan
         * solo la de ley. Ver `PoliticaDeDescuentoComercial`.
         *
         * Subirlo es seguro; bajarlo a cero dejaría al joven pagando lo
         * mismo que la tercera edad.
         */
        'descuento_en_servicios_colchon' => '0.05',

        /*
         * ─────────────────────────────────────────────────────────────
         * EL DESCUENTO DE LA CUENTA EN SERVICIOS Y HONORARIOS (12-oct-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * Mauricio: «si es monto se le puede colocar cantidad libre; en
         * porcentaje, que no pase del 20 %; en honorarios lo mismo». Es
         * el tope del porcentaje, parejo para todos y encima del de ley.
         * En lempiras no hay tope: solo que ningún renglón quede en
         * negativo. El colchón de arriba queda para un descuento suelto
         * en servicios que no pase por la cuenta.
         */
        'descuento_de_la_cuenta_tope' => '0.20',

        /*
         * Ventana para registrar un cargo con fecha anterior. Después de
         * esto, requiere autorización. Es política, no constante: se
         * sobrescribe por sede.
         */
        'horas_cargo_tardio' => 24,

        /*
         * Minutos que la cuenta queda CONGELADA después del alta médica
         * para que cada servicio suba lo suyo (§8.6.3).
         *
         * Durante ese rato la cuenta sigue admitiendo cargos —siempre los
         * admite— pero los que entran nacen marcados como tardíos. Es lo
         * que permite medir la demora del egreso sin obligar a nadie a
         * mentir sobre cuándo pasó lo que pasó.
         */
        'minutos_cutoff_egreso' => 120,

        /*
         * Cuántas tarjetas de cuenta abierta se muestran de una. Un
         * hospital de cuarenta camas no llega acá; el tope existe para
         * que la pantalla no se vuelva un scroll infinito el día que
         * alguien olvide cerrar cuentas por un mes.
         */
        'tarjetas_por_pantalla' => 24,

        /*
         * Cuántos ítems devuelve el buscador del modal. Más que esto no
         * se lee: se teclea otra letra o se escanea el código.
         */
        'resultados_de_busqueda' => 12,

        /*
         * El «HONORARIO MÉDICO» genérico (Mauricio, 6-nov-2026): uno solo
         * para todos, con el médico y su especialidad en el renglón de la
         * factura. Lo crea `HonorarioMedicoSeeder`.
         */
        'item_del_honorario_medico' => 'HON-MED',

        /*
         * Cuántos médicos nombra el aviso del buscador cuando lo escrito
         * es un médico. Desde el 7-dic-2026 el buscador no los ofrece para
         * elegir: el honorario se busca por el ítem (Angela).
         */
        'medicos_en_la_busqueda' => 6,
    ],

    /*
    |--------------------------------------------------------------------------
    | Expediente clínico y bitácora
    |--------------------------------------------------------------------------
    */

    'expediente' => [
        'anios_retencion_activo' => 5,
        'anios_retencion_pasivo' => 15,

        /*
         * ¿Se muestran las fusiones de duplicados?
         *
         * Mauricio, 12-oct-2026: no hacen falta. Es un hospital privado:
         * casi todo paciente llega con DNI o con alguien que lo conoce, y
         * el registro ahora avisa del DNI repetido al teclearlo, antes de
         * crear nada. Se apagan la bandeja del menú y el botón «Es un
         * duplicado» de la ficha.
         *
         * Solo se ESCONDE: el modelo, el servicio y las fusiones ya
         * hechas siguen en la base —`merged_into` lo usan todas las
         * búsquedas— y el día que una clínica que reciba muchos NN lo
         * necesite, es poner esto en `true`.
         */
        'fusiones_de_duplicados' => false,

        /*
         * El acceso de emergencia (break-the-glass) EXPIRA. No otorga
         * permiso permanente: sirve para ese episodio y se revisa.
         */
        'break_the_glass' => [
            'horas_vigencia'          => 24,
            'horas_para_revision'     => 72,
            'motivos_requieren_texto' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Operación
    |--------------------------------------------------------------------------
    */

    'operacion' => [
        /*
         * Los turnos son DOS cosas distintas y no se mezclan:
         *
         *  - turno de PERSONAL: quién está activo ahora. Es lo que permite
         *    localizar al médico DE TURNO cuando sale un valor crítico a
         *    las 4:10 am, y alimenta la autorización (rol + relación +
         *    sede + turno, §9.L).
         *  - sesión de CAJA: se abre con fondo, acumula cobros y cierra
         *    cuadrando efectivo contra sistema.
         *
         * Los nombres son configurables: A/B/C hoy, más mañana.
         */
        'turnos_por_defecto' => ['A', 'B', 'C'],

        /*
         * Hora de corte del censo. Un censo que se corre a otra hora da
         * otro número de pacientes-día y la facturación de estancia no
         * cuadra.
         */
        'hora_corte_censo' => '00:00',
    ],

    /*
    |--------------------------------------------------------------------------
    | Presupuesto al paciente (ADR-0008)
    |--------------------------------------------------------------------------
    |
    | El presupuesto es un estimado que NO genera cargos: solo aporta el
    | denominador de un medidor cuyo numerador es `cuentas.total`.
    |
    | Estos umbrales viven acá y no en constantes de código porque son
    | politica del hospital, no del programa (§1.1). Lo que NO va acá es
    | nada que necesite vigencia o cambie por sede: eso es base de datos.
    |
    */

    'presupuesto' => [
        /*
         * A partir de que se consume esta fraccion, la cuenta se pinta en
         * ambar. Es el aviso temprano: todavia hay margen para hablar con
         * la familia antes de que el numero sea un problema.
         */
        'umbral_alerta' => 0.80,

        /*
         * Dias que vale un presupuesto emitido cuando la plantilla no dice
         * otra cosa. Vencido se recotiza; no se reusa, porque los precios
         * de hace tres meses ya no son los precios.
         */
        'dias_vigencia_por_defecto' => 15,

        /*
         * 🔴 Pasarse del presupuesto AVISA, no bloquea. Un presupuesto
         * agotado jamas detiene un cargo clinico — es la misma regla que
         * impide rechazar la transfusion de las 23:50.
         *
         * Esta bandera existe para que la decision este escrita y sea
         * visible, no para que alguien la apague: ponerla en true exige
         * antes resolver que pasa a las 3 am cuando el autorizador duerme.
         */
        'bloquea_al_exceder' => false,
    ],

    /*
     |--------------------------------------------------------------------
     | Caja
     |--------------------------------------------------------------------
     */
    'caja' => [
        /*
         * ─────────────────────────────────────────────────────────────
         * LOS TURNOS, EN EL ORDEN EN QUE SE SUCEDEN
         * ─────────────────────────────────────────────────────────────
         *
         * Se usan para asignarlos al usuario y para nombrar el turno de
         * caja al abrirlo. 🔴 El ORDEN importa (Mauricio, 13-oct-2026):
         * al cerrar el A, la caja ya propone el B; después del último
         * vuelve al primero.
         *
         * Texto, no enum: el día que abran un turno de fin de semana es
         * una línea más, no una migración.
         */
        'turnos' => [
            'Turno A',
            'Turno B',
            'Turno C',
        ],

        /*
         * ─────────────────────────────────────────────────────────────
         * QUIÉN OPERA EL TURNO DE OTRO (Mauricio, 13-oct-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * El turno es de la gaveta, no de quien lo abrió: a veces lo abre
         * la administración y lo cierra la cajera de ese turno, o al
         * revés. Cobrar en el turno abierto, facturar con él y cerrarlo
         * con su arqueo lo pueden hacer:
         *
         *   · quien tiene ese turno asignado en su usuario (columna Turno
         *     del listado de usuarios);
         *   · los roles de esta lista, con cualquier turno. El super
         *     administrador también, sin estar acá.
         *
         * Una cajera del turno B no cobra en el A: la plata caería en un
         * arqueo que cuenta otra persona.
         *
         * 🔴 Mauricio, 31-oct-2026: cada cajera abre y cierra SOLO su
         * turno. Quien lo abrió ya no lo opera por haberlo abierto (la del
         * A abría el C y lo cerraba ella), y quien no tiene turno asignado
         * no abre la caja. Abrir cualquier turno es de esta lista.
         *
         * `editor_facturas` (24-dic-2026): al corregir una factura puede
         * quedar una diferencia del paciente, y se cobra en la gaveta que
         * esté abierta. Abrir o cerrar turnos no puede: no tiene el permiso.
         */
        'operan_cualquier_turno' => ['direccion', 'editor_facturas'],

        /*
         * ─────────────────────────────────────────────────────────────
         * QUIÉN REVISA LOS CORTES (Mauricio, 2-ene-2027)
         * ─────────────────────────────────────────────────────────────
         *
         * Estos roles —y el super administrador, sin estar acá— dicen en
         * «Turnos de caja» si cada corte está bien o mal, y descargan los
         * cierres en Excel. El que está mal lo corrige quien lo cerró.
         */
        'revisan_cierres' => ['direccion'],

        /*
         * Cuántos cierres caben en un Excel: son tres por día, así que
         * 100 es un mes entero. Más que eso se baja en dos archivos, para
         * que nadie espere la descarga un minuto.
         */
        'cierres_por_excel' => 100,

        /*
         * ─────────────────────────────────────────────────────────────
         * LOS DÍAS DE FIN DE SEMANA (Mauricio, 5-dic-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * En estos días cualquiera que pueda abrir caja abre el turno que
         * sigue —si cerró el C, abre el A—, y cualquiera cobra en el que
         * esté abierto y lo cierra, aunque no sea el suyo: a veces está
         * una sola persona. Entre semana, cada cajera solo el suyo.
         *
         * Días ISO: 1 lunes … 6 sábado, 7 domingo. Si el hospital cubre
         * también el viernes, es agregar el 5 acá.
         */
        'dias_de_fin_de_semana' => [6, 7],

        /*
         * Los bancos a los que la familia puede depositar.
         *
         * Vive en config y no en un enum ni en una tabla: la lista cambia
         * cuando el hospital abre o cierra una cuenta bancaria, y eso no
         * merece una migracion. Agregar uno es una linea acá.
         *
         * ⚠️ El nombre que se elija queda ESCRITO en el recibo. Cambiar
         * un texto de esta lista no reescribe los abonos viejos, y está
         * bien: el recibo dice a qué banco se depositó ese día.
         */
        'bancos' => [
            'Banco Atlántida',
            'Banco de Occidente',
            'Ficohsa',
            'BAC Credomatic',
            'Banpaís',
            'Banco Popular',
            'Banrural',
            'Lafise',
            'Davivienda',
            'Banco Azteca',
        ],

        /*
         * A partir de cuántas horas abierto «Caja» avisa que el turno ya
         * debería haberse cerrado.
         *
         * Un turno olvidado no rompe nada en el momento: sigue sumando
         * recibos de días distintos, y el arqueo del viernes termina
         * mezclando el efectivo del lunes. El aviso no cierra nada ni
         * bloquea el cobro — solo lo pone a la vista. 0 lo apaga.
         */
        'horas_para_avisar_turno_largo' => 14,

        /*
         * ─────────────────────────────────────────────────────────────
         * LOS CENTAVOS NO PIDEN EXPLICACIÓN (Mauricio, 3-dic-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * «Cuando es una diferencia de centavos se puede cerrar, ya que
         * en efectivo no se cobran los centavos.» Una diferencia MENOR a
         * este monto cierra sin escribir qué pasó; igual queda guardada
         * en el arqueo, al centavo, y sale en el papel del cierre. Desde
         * este monto, sobrante o faltante sigue pidiendo la explicación.
         *
         * En lempiras, como texto (bcmath). '0' vuelve a pedir explicación
         * por cualquier diferencia.
         */
        'diferencia_sin_explicacion' => '1.00',

        /*
         * Quién factura SIN tener un turno de caja abierto.
         *
         * Mauricio, 12-oct-2026: facturar es de las cajeras que estén en
         * turno — la factura casi siempre se cobra en el acto («primero
         * se salda») y esa plata tiene que caer en una gaveta que alguien
         * cuente. Dirección (la administración) también factura, con o
         * sin gaveta; si en ese momento hay que cobrar, el abono le pide
         * el turno igual.
         *
         * Los demás roles con permiso de facturar necesitan un turno
         * abierto que puedan operar: el de la gaveta, si es el turno que
         * tienen asignado (ver `operan_cualquier_turno`).
         */
        'facturan_sin_turno' => ['direccion'],
    ],

    /*
    |--------------------------------------------------------------------------
    | El escritorio de cada rol (Mauricio, 21-oct-2026)
    |--------------------------------------------------------------------------
    |
    | Qué secciones ve cada rol al entrar. Los accesos rápidos los ve todo el
    | mundo, y salen solos de lo que cada uno puede abrir. Las secciones:
    |
    |   · resumen_del_dia — facturado y cobrado hoy, cuentas abiertas, la
    |     gaveta y las cuentas anuladas del día.
    |   · caja            — el turno que opera, la gaveta, lo cobrado, lo que
    |     falta cobrarle a los pacientes y los números del CAI.
    |   · lo_que_cargue   — lo que cargó hoy quien mira, y las cuentas que
    |     abrió y siguen sin cobrar.
    |   · inventario      — lotes vencidos y por vencer, préstamos sin saldar
    |     y recepciones sin revisar.
    |
    | ⚠️ Esta lista decide qué se MUESTRA, no qué se puede ver: cada sección
    | vuelve a pedir su permiso (`MatrizDePermisosSeeder`). Poner aquí una
    | sección a un rol sin el permiso no le muestra nada. El super
    | administrador ve todas.
    |
    | Es configuración y no código para que otra clínica arme el suyo sin
    | tocar un archivo de PHP (§1.1).
    |
    */
    'escritorio' => [
        'secciones_por_rol' => [
            'direccion'        => ['resumen_del_dia', 'caja', 'inventario'],
            'auditoria'        => ['resumen_del_dia'],
            'caja'             => ['caja'],
            'laboratorio'      => ['lo_que_cargue'],
            'consulta_externa' => ['lo_que_cargue'],
            'imagenes'         => ['lo_que_cargue'],
            'farmacia'         => ['lo_que_cargue', 'inventario'],
            'bodega'           => ['inventario'],
            'admision'         => [],
            'enfermeria'       => [],
            'medico'           => [],
            'reportes'         => [],
            'editor_facturas'  => [],
        ],
    ],

];
