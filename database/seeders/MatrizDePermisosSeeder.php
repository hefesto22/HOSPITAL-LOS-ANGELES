<?php

declare(strict_types=1);

namespace Database\Seeders;

use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Qué puede hacer cada rol — la matriz del §1.4.
 *
 * Corre DESPUÉS de AdminUserSeeder, porque es ahí donde `shield:generate`
 * crea los permisos de cada Resource. Antes de eso no hay qué asignar.
 *
 * ─────────────────────────────────────────────────────────────────────
 * POR QUÉ LOS NOMBRES SON EXACTOS Y NO PALABRAS CLAVE
 * ─────────────────────────────────────────────────────────────────────
 *
 * La primera versión de este archivo buscaba **por substring en
 * minúsculas** —`str_contains($permiso, 'item')`— y con prefijos tipo
 * `view_any_`, para no atarse al nombre exacto que genera Shield.
 *
 * Falló en silencio durante todo el bloque 3. Shield está configurado con
 * `separator: ':'` y `case: 'pascal'` (ver `config/filament-shield.php`),
 * así que los permisos reales se llaman **`ViewAny:Item`**, y ni
 * `str_contains('ViewAny:Item', 'item')` ni
 * `str_starts_with('ViewAny:Item', 'view_any_')` son verdaderos. Resultado:
 * todos los roles menos `direccion` —que usa el comodín— quedaron con CERO
 * permisos, y los tests no lo vieron porque creaban a mano permisos con
 * nombres que Shield nunca genera.
 *
 * Ahora los nombres son exactos. El riesgo de atarse al nombre exacto —que
 * alguien renombre un Resource y esto deje de conceder en silencio— se
 * resuelve al revés de como se intentó antes: **el seeder valida que cada
 * permiso declarado exista de verdad** y grita si no, y hay un test que
 * falla si la matriz nombra algo que ningún Resource produce.
 *
 * Adivinar es peor que romperse fuerte.
 *
 * ─────────────────────────────────────────────────────────────────────
 * ALLOWLIST, SIEMPRE
 * ─────────────────────────────────────────────────────────────────────
 *
 * Todo lo que la matriz NO otorga queda denegado. Un permiso nuevo de un
 * módulo futuro no se le concede a nadie por descuido: hay que agregarlo
 * acá a propósito.
 *
 * `syncPermissions` es deliberado: reconcilia contra este archivo y borra
 * lo que alguien haya agregado a mano en el panel. Ese es el punto (§1.4).
 */
class MatrizDePermisosSeeder extends Seeder
{
    /**
     * Los afijos que Shield genera, en el orden del `config`.
     *
     * Están acá para que el test pueda verificar que la matriz no inventa
     * acciones. `Delete`, `ForceDelete` y `ForceDeleteAny` existen como
     * permiso pero no se le conceden a nadie: en este sistema nada se
     * borra, se cierra la vigencia. Las policies además los niegan.
     *
     * @var list<string>
     */
    public const ACCIONES = [
        'ViewAny', 'View', 'Create', 'Update', 'Delete', 'Restore',
        'ForceDelete', 'ForceDeleteAny', 'RestoreAny', 'Replicate', 'Reorder',
    ];

    /**
     * ─────────────────────────────────────────────────────────────────
     * PANTALLAS CON PERMISO PROPIO (31-oct-2026)
     * ─────────────────────────────────────────────────────────────────
     *
     * Las que no son el listado de un modelo y no se pueden decidir con
     * los permisos de otro: «Honorarios por médico» pedía ver médicos y
     * ver cargos, caja tenía los dos por otras razones, y la veía.
     *
     * Se llaman como los nombraría Shield para una página —`View:` y la
     * clase— y este seeder los CREA: no dependen de que alguien corra
     * `shield:generate` en el servidor. Se otorgan en la matriz como
     * cualquier otro (`'HonorariosPorMedico' => ['View']`), y dirección
     * se los lleva por el comodín.
     *
     * @var list<string>
     */
    public const PERMISOS_DE_PANTALLA = [
        'View:HonorariosPorMedico',
        'View:ReporteDelMes',
        'View:LaboratorioEnVivo',
    ];

    /**
     * Rol => sujeto del permiso, con las acciones concedidas.
     *
     * El sujeto es el nombre del MODELO en PascalCase, tal como lo arma
     * Shield: el Resource de pacientes tiene modelo `Persona`, así que el
     * permiso es `ViewAny:Persona` y no `ViewAny:Paciente`.
     *
     * Los recursos de los módulos que faltan se agregan acá conforme se
     * construyen — este archivo crece, no se reescribe.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const MATRIZ = [
        // Dirección ve y hace todo, menos `FUERA_DEL_COMODIN`.
        'direccion' => ['*' => ['*']],

        /*
         * Auditoría es de SOLO LECTURA, y es el único rol operativo que
         * puede leer la bitácora. Que pueda escribir en expediente o
         * facturar destruiría su función: quien audita no puede ser parte
         * de lo auditado.
         *
         * Lee también el margen objetivo y los convenios porque son las
         * dos mitades de la explicación de cada precio: sin verlos, un
         * hallazgo sobre lo que se le cobró a un paciente no se cierra.
         *
         * Convenios, unidades y la bitácora los ven solo dirección y
         * auditoría (Mauricio, 21-oct-2026); auditoría los sigue leyendo
         * porque revisarlos es su trabajo, y no puede cambiar ninguno.
         */
        'auditoria' => [
            'Activity'        => ['ViewAny', 'View'],
            'User'            => ['ViewAny', 'View'],
            'FusionDePersona' => ['ViewAny', 'View'],
            'Item'            => ['ViewAny', 'View'],
            'CategoriaItem'   => ['ViewAny', 'View'],
            'Producto'        => ['ViewAny', 'View'],
            'Unidad'          => ['ViewAny', 'View'],
            'MargenObjetivo'  => ['ViewAny', 'View'],
            'DescuentoLegal'  => ['ViewAny', 'View'],
            'Descuento'       => ['ViewAny', 'View'],
            'Convenio'        => ['ViewAny', 'View'],

            /*
             * El préstamo es de solo lectura para auditoría, como todo lo
             * demás: es una entrada de inventario sin factura, así que es
             * justo lo que hay que poder revisar sin poder tocar.
             */
            'Prestamo' => ['ViewAny', 'View'],

            /*
             * Y quién cobra los honorarios. Es la mitad de la pregunta
             * «a quién se le pagó esto»: sin el registro de médicos, un
             * honorario es un renglón sin dueño.
             */
            'Medico'       => ['ViewAny', 'View'],
            'Especialidad' => ['ViewAny', 'View'],

            /*
             * Y cuánto facturó cada médico en el período. Es una pantalla,
             * no un modelo (ver `PERMISOS_DE_PANTALLA`). Caja no la tiene
             * (31-oct-2026).
             */
            'HonorariosPorMedico' => ['View'],

            /*
             * Y el reporte del mes: lo facturado, lo cobrado y lo que
             * quedó a crédito de cada seguro (6-nov-2026). Caja tampoco.
             */
            'ReporteDelMes' => ['View'],

            /*
             * Las compras también, y es de lo primero que mira una
             * auditoría: qué entró, con qué papel, quién lo cargó y
             * quién lo confirmó. Sin verlas no se puede cerrar ningún
             * hallazgo de inventario.
             */
            'Proveedor' => ['ViewAny', 'View'],
            'Compra'    => ['ViewAny', 'View'],
            'Recepcion' => ['ViewAny', 'View'],

            /*
             * Y los conteos y los ajustes, que son la otra mitad de la
             * misma pregunta: qué SALIÓ sin venderse. Auditoría no queda
             * restringida por tipo de almacén —no aparece en
             * `sihla.inventario.almacenes_por_rol`— porque audita el
             * hospital entero.
             */
            'Conteo' => ['ViewAny', 'View'],
            'Ajuste' => ['ViewAny', 'View'],

            /*
             * ─────────────────────────────────────────────────────────
             * LA CUENTA DEL PACIENTE ES EL OBJETO CENTRAL DE LA AUDITORÍA
             * ─────────────────────────────────────────────────────────
             *
             * Es donde se cruza todo: qué se le hizo al paciente, a qué
             * precio, con qué descuento y quién lo cargó. Sin verla, un
             * reclamo de una aseguradora no se puede contestar.
             *
             * Solo lectura, como siempre: auditoría nunca crea un cargo
             * ni anula uno. Eso es ser parte de lo auditado.
             */
            'Encuentro' => ['ViewAny', 'View'],
            'Cuenta'    => ['ViewAny', 'View'],
            'Cargo'     => ['ViewAny', 'View'],

            /*
             * Y la caja. Es lo primero que mira cualquier auditoría de
             * verdad: qué entró, quién lo recibió y si el turno cuadró.
             * Un arqueo con faltante repetido en la misma persona es un
             * hallazgo que solo se ve mirando muchos turnos seguidos.
             */
            'TurnoDeCaja' => ['ViewAny', 'View'],
            'Abono'       => ['ViewAny', 'View'],

            /*
             * Y lo fiscal. Es la mitad del trabajo de auditar un
             * hospital: qué se facturó, con qué CAI y si la secuencia
             * tiene huecos.
             */
            'RangoCai' => ['ViewAny', 'View'],
            'Factura'  => ['ViewAny', 'View'],
        ],

        /*
         * PACIENTES — registran admisión Y enfermería. La segunda no es
         * una concesión: si solo admisión pudiera, la enfermera de turno
         * que recibe a un accidentado a las 3 de la mañana terminaría
         * usando la clave de otro, y la bitácora dejaría de servir para lo
         * único que existe: saber quién hizo qué.
         *
         * Caja también registra y corrige pacientes desde el 21-oct-2026
         * (ver su bloque). El resto de los roles clínicos solo LEEN.
         * Bodega no aparece: nunca ve expediente (§1.4).
         *
         * `FusionDePersona` incluye aprobar y deshacer, y eso NO
         * contradice el control de cuatro ojos: la base impide que apruebe
         * quien propuso, así que dos personas de admisión se aprueban
         * entre sí. Si solo dirección pudiera, a las 3 de la mañana no
         * habría quien apruebe y el duplicado seguiría vivo.
         *
         * CATÁLOGO — lo leen los roles que trabajan con él, lo escriben
         * dirección y caja. Farmacia, imágenes, quirófano y caja cobran
         * contra el mismo catálogo; laboratorio y consulta externa ya no lo
         * listan (ver su bloque): buscan su examen desde la cuenta. Crearlo
         * es otra cosa: al dar de alta un ítem se fija su régimen de ISV y
         * bajo qué numeral del Art. 30 cae su descuento. Equivocarse en
         * cualquiera de los dos es un hallazgo del SAR o una denuncia a la
         * línea 115.
         *
         * ─────────────────────────────────────────────────────────────
         * CONVENIOS Y UNIDADES — SOLO DIRECCIÓN Y AUDITORÍA (21-oct-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * Mauricio: «seguros y convenios solo el administrador y super
         * admin deberían verlo, unidades de medida igual». Dar de alta un
         * convenio declara sobre qué monto se aplica el descuento del
         * Art. 30, y una unidad decide cómo se cuenta todo un estante: las
         * dos son configuración, no trabajo del turno.
         *
         * Admisión y caja siguen ELIGIENDO el pagador al abrir la cuenta y
         * la unidad al dar de alta un producto: esos selectores leen la
         * tabla directo y no consultan `ViewAny:Convenio` ni
         * `ViewAny:Unidad`. Lo que se va es la opción del menú.
         *
         * ─────────────────────────────────────────────────────────────
         * CUENTAS — QUIÉN LAS ABRE Y QUIÉN LES CARGA
         * ─────────────────────────────────────────────────────────────
         *
         * Admisión abre el encuentro y su cuenta: es su trabajo. Y como
         * en pacientes, enfermería también puede cargarle cosas, porque a
         * las tres de la mañana no hay nadie de admisión y el hecho
         * clínico ocurre igual.
         *
         * `Create:Cargo` es también el permiso de ANULAR, y no es un
         * descuido: anular no borra nada, asienta una reversa. Quien
         * puede cargar puede corregir lo que cargó — el control real es
         * el motivo obligatorio y el rastro, no quitarle el botón.
         *
         * Sin `Update:Cargo` para nadie, ni siquiera dirección tocando el
         * comodín: la policy lo niega y un trigger de la base lo rechaza.
         */
        'admision' => [
            'Persona'         => ['ViewAny', 'View', 'Create', 'Update'],
            'FusionDePersona' => ['ViewAny', 'View', 'Create', 'Update'],
            'Item'            => ['ViewAny', 'View'],
            'CategoriaItem'   => ['ViewAny', 'View'],
            'Producto'        => ['ViewAny', 'View'],
            'Encuentro'       => ['ViewAny', 'View', 'Create', 'Update'],
            'Cuenta'          => ['ViewAny', 'View', 'Create', 'Update'],
            'Cargo'           => ['ViewAny', 'View', 'Create'],
        ],

        'enfermeria' => [
            'Persona'         => ['ViewAny', 'View', 'Create', 'Update'],
            'FusionDePersona' => ['ViewAny', 'View', 'Create'],
            'Item'            => ['ViewAny', 'View'],
            'CategoriaItem'   => ['ViewAny', 'View'],
            'Producto'        => ['ViewAny', 'View'],
            'Encuentro'       => ['ViewAny', 'View'],
            'Cuenta'          => ['ViewAny', 'View', 'Create', 'Update'],
            'Cargo'           => ['ViewAny', 'View', 'Create'],
        ],

        /*
         * El médico ve el encuentro —a quién está atendiendo y desde
         * cuándo— pero NO la cuenta. §1.4 es explícito: el médico no ve
         * costos, y la cuenta es precios en pantalla.
         *
         * No es desconfianza: es que la decisión clínica no debe estar
         * contaminada por lo que cuesta, y porque el día que una
         * aseguradora pregunte si se pidió un estudio por necesidad o por
         * margen, la respuesta tiene que ser que el que lo pidió no podía
         * ver el margen.
         */
        'medico' => [
            'Persona'       => ['ViewAny', 'View'],
            'Item'          => ['ViewAny', 'View'],
            'CategoriaItem' => ['ViewAny', 'View'],
            'Producto'      => ['ViewAny', 'View'],
            'Encuentro'     => ['ViewAny', 'View'],
            'Medico'        => ['ViewAny', 'View'],
            'Especialidad'  => ['ViewAny', 'View'],
        ],

        /*
         * Caja es quien liquida: ve todo lo que tiene que cobrar y puede
         * cargar lo que falte y corregir lo que esté mal.
         *
         * ─────────────────────────────────────────────────────────────
         * 🔴 CREA Y EDITA SERVICIOS Y PRODUCTOS, PRECIOS INCLUIDOS
         * ─────────────────────────────────────────────────────────────
         *
         * Mauricio (13-oct-2026): «las cajeras pueden editar y crear
         * servicios y productos», y confirmado: también los precios. Es
         * quien está en el mostrador cuando llega algo que no está en el
         * catálogo. Un precio nunca se pisa —se cierra el vigente y se
         * abre otro, con motivo— así que lo que cambie una cajera queda
         * en el historial con su nombre, y lo ya cobrado sigue con su
         * precio (§8.5-5). Borrar no: ni ella ni nadie (`ItemPolicy`).
         *
         * ─────────────────────────────────────────────────────────────
         * 🔴 REGISTRA Y CORRIGE PACIENTES (21-oct-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * Mauricio: las cajeras deben poder crear y editar productos,
         * servicios y clientes, y no borrar nada. El cliente del
         * mostrador es el paciente: sin `Create:Persona`, la cajera abría
         * la cuenta pero no podía dar de alta al que llega por primera
         * vez. Igual que laboratorio y consulta externa: ve los posibles
         * duplicados (`FusionDePersona` de solo lectura) pero no los
         * fusiona —eso es de admisión, con cuatro ojos—. Lo clínico del
         * expediente sigue fuera de su alcance (§1.4).
         */
        'caja' => [
            'Persona'         => ['ViewAny', 'View', 'Create', 'Update'],
            'FusionDePersona' => ['ViewAny', 'View'],
            'Item'            => ['ViewAny', 'View', 'Create', 'Update'],
            'CategoriaItem'   => ['ViewAny', 'View'],
            'Producto'        => ['ViewAny', 'View', 'Create', 'Update'],

            /*
             * 🔴 Caja es quien carga el honorario, y para eso tiene que
             * poder elegir al médico: el precio propuesto sale de su
             * lista. Sin esto el selector aparece vacío y el honorario
             * termina cobrado al precio del tarifario sin que nadie lo
             * haya decidido.
             *
             * Ver médicos NO le abre «Honorarios por médico»: esa pantalla
             * tiene su propio permiso y caja no lo tiene (Mauricio,
             * 31-oct-2026: «no deberían poder verlo las cajeras»).
             */
            'Medico'       => ['ViewAny', 'View'],
            'Especialidad' => ['ViewAny', 'View'],
            'Encuentro'    => ['ViewAny', 'View', 'Update'],
            'Cuenta'       => ['ViewAny', 'View', 'Create', 'Update'],
            'Cargo'        => ['ViewAny', 'View', 'Create'],

            /*
             * ─────────────────────────────────────────────────────────
             * LA PLATA: RECIBIRLA Y CUADRARLA
             * ─────────────────────────────────────────────────────────
             *
             * `Create:TurnoDeCaja` es abrir su turno y `Update` es
             * cerrarlo con el arqueo. No es un permiso peligroso: el
             * servicio solo encuentra el turno ABIERTO de quien está
             * operando, así que nadie cierra el de otro.
             *
             * `Create:Abono` es recibir plata y `Update:Abono` es anular
             * un recibo mal hecho —solo con el turno todavía abierto—.
             * Van juntos por la misma razón que en `Cargo`: quien puede
             * cobrar tiene que poder corregir lo que cobró mal hace dos
             * minutos, con la familia enfrente. El control es el motivo
             * obligatorio y el arqueo, no quitarle el botón.
             */
            'TurnoDeCaja' => ['ViewAny', 'View', 'Create', 'Update'],
            'Abono'       => ['ViewAny', 'View', 'Create', 'Update'],

            /*
             * ─────────────────────────────────────────────────────────
             * FACTURAR SÍ; LOS RANGOS DE CAI, NO (22-oct-2026)
             * ─────────────────────────────────────────────────────────
             *
             * Caja emite y anula facturas —`Create` y `Update`— y no
             * tiene NADA de `RangoCai`: ni cargarlo ni verlo en el menú
             * (Mauricio: «rangos de CAI solo debería poder verlo
             * administrador y super admin»). Cargar una resolución del
             * SAR es teclear el CAI, el rango autorizado y la fecha
             * límite: un dígito mal escrito ahí son todas las facturas
             * del mes con un número que no corresponde. Eso es de
             * dirección, con el papel del SAR en la mano.
             *
             * Lo que la cajera sí necesita —«¿por qué no me deja
             * facturar?» a las once de la noche— lo tiene en su
             * escritorio: «Facturas que quedan» sale por `Create:Factura`
             * y no por este permiso, sin el enlace a los rangos
             * (`NumerosDelEscritorio::statDelCai()`). Emitir no lo
             * necesita: `EmisorDeFactura` toma el rango sin preguntarle
             * a la policy.
             */
            'Factura' => ['ViewAny', 'View', 'Create', 'Update'],

            /*
             * Cotizar (Mauricio, 3-dic-2026): «a veces piden cotización
             * solo por exámenes». Crearla —a nombre de un paciente o de
             * quien solo pregunta—, corregirla, imprimirla y marcarla
             * enviada o anulada. Las plantillas siguen siendo de
             * dirección: no tiene `PlantillaPresupuesto`.
             */
            'Presupuesto' => ['ViewAny', 'View', 'Create', 'Update'],
        ],

        /*
         * Farmacia LEE las compras sin poder cargarlas: es la respuesta a
         * «¿ya llegó el pedido?», que hoy se contesta caminando hasta
         * bodega. Cargarlas y confirmarlas es de bodega, que es quien
         * recibe físicamente.
         */
        'farmacia' => [
            'Persona' => ['ViewAny', 'View'],
            'Item'    => ['ViewAny', 'View'],
            /*
             * El préstamo: pedirlo y saldarlo.
             *
             * `Update` acá NO es editar el documento —el formulario de
             * edición no existe—: es lo que habilita «Devolver» y
             * «Marcar pagado». Sin él la deuda no se puede cerrar nunca.
             */
            'Prestamo' => ['ViewAny', 'View', 'Create', 'Update'],

            'CategoriaItem' => ['ViewAny', 'View'],
            'Producto'      => ['ViewAny', 'View', 'Create', 'Update'],
            'Proveedor'     => ['ViewAny', 'View'],
            'Compra'        => ['ViewAny', 'View'],
            'Recepcion'     => ['ViewAny', 'View'],

            /*
             * ─────────────────────────────────────────────────────────
             * FARMACIA CUENTA Y AJUSTA SU PROPIO ESTANTE
             * ─────────────────────────────────────────────────────────
             *
             * Necesita ver `Almacen` para poder elegirlo, y el filtro por
             * TIPO de almacén hace el resto: `almacenes_por_rol` la deja
             * solo en la farmacia de venta y la interna. Que el permiso
             * exista no le abre la bodega central.
             *
             * `Update:Conteo` es contar Y cerrar: Shield genera once
             * acciones fijas y ninguna se llama «contar». El control no
             * queda en el permiso sino en el CHECK de cuatro ojos, igual
             * que en recepciones.
             *
             * Sin `Update:Ajuste`: un ajuste asentado no se edita nunca
             * —la base lo impide con un trigger— así que conceder ese
             * permiso sería mentir sobre lo que el sistema permite.
             */
            'Almacen' => ['ViewAny', 'View'],
            'Conteo'  => ['ViewAny', 'View', 'Create', 'Update'],
            'Ajuste'  => ['ViewAny', 'View', 'Create'],

            /*
             * Y carga a la cuenta lo que despacha. Es el mismo hecho
             * visto de los dos lados: sale del estante y le llega al
             * paciente. Que las dos mitades ocurran en la misma
             * transacción es lo que impide el faltante silencioso.
             */
            'Encuentro' => ['ViewAny', 'View'],
            'Cuenta'    => ['ViewAny', 'View'],
            'Cargo'     => ['ViewAny', 'View', 'Create'],
        ],

        /*
         * Laboratorio e imágenes cargan al RECIBIR o PROCESAR, nunca al
         * ordenar (§9.I16): cobrar al ordenar factura estudios cancelados
         * y muestras rechazadas.
         */
        /*
         * ─────────────────────────────────────────────────────────────
         * LABORATORIO RECIBE AL PACIENTE QUE LLEGA SOLO
         * ─────────────────────────────────────────────────────────────
         *
         * El caso es el de todos los días: alguien llega con una orden
         * médica de otro lado, o pide un examen de rutina. No pasa por
         * admisión ni ve a un médico del hospital — va directo al
         * laboratorio, le sacan la muestra y pasa a caja a pagar.
         *
         * Para eso laboratorio necesita poder REGISTRAR al paciente,
         * ABRIR la cuenta y CARGAR el examen. Sin eso, cada paciente
         * ambulatorio obliga a interrumpir a admisión, y a las siete de
         * la mañana admisión todavía no llegó.
         *
         * 🔴 PERO SOLO EXÁMENES DE LABORATORIO. El permiso de `Cargo`
         * dice que puede cargar; QUÉ puede cargar lo decide
         * `CatalogoDelRol`, porque un permiso de Shield es por MODELO y
         * acá el límite es por TIPO de ítem — el mismo `Cargo` que sirve
         * para un hemograma sirve para una cirugía.
         *
         * No lleva `Update:Cuenta` ni `Update:Encuentro`: abre lo suyo y
         * ahí termina. Cerrar, corregir y liquidar es de caja.
         *
         * ─────────────────────────────────────────────────────────────
         * SU MENÚ: CUENTAS ABIERTAS, PACIENTES Y CUENTAS (21-oct-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * Mauricio: laboratorio y consulta externa veían el catálogo
         * entero, las bases de precios, los encuentros y el libro de
         * cargos. Nada de eso les hace falta: el examen lo buscan desde la
         * cuenta, que ya muestra el precio, y `CatalogoDelRol` no consulta
         * `ViewAny:Item` para eso.
         *
         * `Encuentro` y `Cargo` quedan en `Create` SOLO: abrir la cuenta
         * crea su encuentro, y agregar es crear un cargo
         * (`CuentaPolicy::cargar()`). Lo que se les quita es el LISTADO —
         * el de cargos es el libro de todo el hospital, con lo que cargó
         * cada área—. `Cuenta` sí lo ven: es la entrada a «Cuentas
         * abiertas» (`CuentasAbiertas::canAccess()`).
         *
         * ─────────────────────────────────────────────────────────────
         * SUS KITS (16-nov-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * Mauricio: los kits de reactivos se reciben directo en
         * LABORATORIO, y los recibe laboratorio. `Almacen` es la puerta de
         * «Existencias»; `Recepcion`, la de «Recibir mercadería». Las dos
         * le muestran SOLO su estante (`sihla.inventario.ven_solo_su_almacen`).
         * Sin `Update:Recepcion`: revisar una recepción es de otro.
         *
         * ─────────────────────────────────────────────────────────────
         * COTIZAR (3-dic-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * «A veces piden cotización solo por exámenes»: laboratorio y
         * consulta externa la hacen, la imprimen y la marcan enviada o
         * anulada, igual que caja (`Presupuesto`). El que pregunta no
         * tiene que estar registrado como paciente.
         */
        'laboratorio' => [
            'Persona'         => ['ViewAny', 'View', 'Create', 'Update'],
            'FusionDePersona' => ['ViewAny', 'View'],
            'Encuentro'       => ['Create'],
            'Cuenta'          => ['ViewAny', 'View', 'Create'],
            'Cargo'           => ['Create'],
            'Almacen'         => ['ViewAny', 'View'],
            'Recepcion'       => ['ViewAny', 'View', 'Create'],
            'Presupuesto'     => ['ViewAny', 'View', 'Create', 'Update'],

            /*
             * El consumo del turno (21-dic-2026): «laboratorio es quien
             * maneja el stock y el responsable de inventario de esos
             * productos». Baja lo que gastó y no se cobró con un ajuste
             * «Consumo del turno». Solo en su estante (`almacenes_por_rol`)
             * y solo lo que maneja laboratorio (`ProductosDelRol`).
             *
             * Y cuenta su estante (21-dic-2026): `Update:Conteo` es contar
             * y cerrar, y cerrar lo sigue frenando el CHECK de cuatro ojos
             * —lo cierra otro laboratorista o dirección—.
             */
            'Ajuste' => ['ViewAny', 'View', 'Create'],
            'Conteo' => ['ViewAny', 'View', 'Create', 'Update'],
        ],

        /*
         * Consulta externa (12-oct-2026): lo mismo que laboratorio, para
         * el paciente que viene a consulta. Registra, abre la cuenta y
         * carga; QUÉ puede cargar lo acota `sihla.inventario.cargos_por_rol`
         * (consultas y procedimientos). Sin Abono ni Factura: cobrar y
         * facturar es de caja con el turno abierto. Y el mismo menú que
         * laboratorio: cuentas abiertas, pacientes y cuentas.
         */
        'consulta_externa' => [
            'Persona'         => ['ViewAny', 'View', 'Create', 'Update'],
            'FusionDePersona' => ['ViewAny', 'View'],
            'Encuentro'       => ['Create'],
            'Cuenta'          => ['ViewAny', 'View', 'Create'],
            'Cargo'           => ['Create'],
            'Presupuesto'     => ['ViewAny', 'View', 'Create', 'Update'],
        ],
        'imagenes' => [
            'Persona'       => ['ViewAny', 'View'],
            'Item'          => ['ViewAny', 'View'],
            'CategoriaItem' => ['ViewAny', 'View'],
            'Producto'      => ['ViewAny', 'View'],
            'Encuentro'     => ['ViewAny', 'View'],
            'Cuenta'        => ['ViewAny', 'View'],
            'Cargo'         => ['ViewAny', 'View', 'Create'],
        ],

        /*
         * Bodega LEE el catálogo pero no lo escribe, y no ve expediente:
         * quien recibe una compra no tiene por qué saber quién está
         * internado. Por lo mismo NO aparece en cuentas ni en cargos.
         *
         * ─────────────────────────────────────────────────────────────
         * `Update:Recepcion` ES TAMBIÉN EL PERMISO DE MARCAR REVISADA
         * ─────────────────────────────────────────────────────────────
         *
         * Shield genera once acciones fijas y ninguna se llama «revisar»,
         * así que la revisión viaja en `Update`. Eso NO deja el control
         * en manos del permiso: la base impide con un CHECK que
         * `revisada_por` sea el mismo que `created_by`, así que dos
         * personas de bodega se revisan entre sí — exactamente como dos
         * de admisión se aprueban las fusiones.
         *
         * ─────────────────────────────────────────────────────────────
         * BODEGA NO VE COMPRAS, Y NO ES DESCONFIANZA
         * ─────────────────────────────────────────────────────────────
         *
         * `Compra` es el registro FISCAL: qué facturó el proveedor, con
         * cuánto ISV, en qué se gastó. Quien recibe mercadería no
         * necesita saber a qué precio se negoció ni cuánto se le paga a
         * cada proveedor, y una lista de gastos del hospital circulando
         * por bodega es exactamente la clase de dato que se filtra.
         *
         * El proveedor sí lo da de alta bodega: es quien lo conoce, y a
         * diferencia de un convenio, darlo de alta no declara nada legal
         * —solo un nombre y un RTN—.
         */
        'bodega' => [
            'Item' => ['ViewAny', 'View'],
            /*
             * El préstamo: pedirlo y saldarlo.
             *
             * `Update` acá NO es editar el documento —el formulario de
             * edición no existe—: es lo que habilita «Devolver» y
             * «Marcar pagado». Sin él la deuda no se puede cerrar nunca.
             */
            'Prestamo' => ['ViewAny', 'View', 'Create', 'Update'],

            'CategoriaItem' => ['ViewAny', 'View'],
            'Producto'      => ['ViewAny', 'View'],
            'Almacen'       => ['ViewAny', 'View'],
            'Proveedor'     => ['ViewAny', 'View', 'Create', 'Update'],
            'Recepcion'     => ['ViewAny', 'View', 'Create', 'Update'],

            /*
             * Contar y ajustar la bodega central y los stocks de
             * servicio. El filtro por tipo de almacén la deja fuera de la
             * farmacia, igual que a farmacia fuera de la bodega: quien
             * responde por el estante es quien lo cuenta.
             *
             * Y como en recepciones, cerrar un conteo lo hace OTRA
             * persona: el CHECK `conteos_cuatro_ojos` impide que cierre
             * quien lo abrió. Con bodega, farmacia y dirección siempre
             * hay quien firme.
             */
            'Conteo' => ['ViewAny', 'View', 'Create', 'Update'],
            'Ajuste' => ['ViewAny', 'View', 'Create'],
        ],

        /*
         * ─────────────────────────────────────────────────────────────
         * REPORTES: UN ROL QUE SE SUMA (7-dic-2026)
         * ─────────────────────────────────────────────────────────────
         *
         * La doctora pidió que Ruth Cruz, que es de caja, vea los
         * reportes porque le ayuda con el cierre y las planillas. Dárselo
         * a `caja` se lo daba también a las otras cajeras; un permiso
         * suelto puesto en el panel no queda en ninguna parte. Es un rol
         * que se le agrega a la persona encima del suyo, desde Usuarios.
         *
         * Solo lectura: los tres reportes. «Consumo de productos» pide
         * ver almacenes y ver cargos (`ConsumoDeProductos::canAccess()`);
         * ver cargos no deja cargar nada (eso es `Create:Cargo`).
         *
         * No amplía lo que el otro rol carga ni dónde trabaja:
         * `sihla.inventario.roles_que_se_suman`.
         */
        'reportes' => [
            'ReporteDelMes'       => ['View'],
            'HonorariosPorMedico' => ['View'],
            'Almacen'             => ['ViewAny'],
            'Cargo'               => ['ViewAny'],
        ],

        /*
         * Quien corrige facturas de seguro ya emitidas (Mauricio,
         * 24-dic-2026): «el único además de yo, super admin». Ve las
         * facturas y las edita; no emite, no anula y no ve cuentas. El
         * descuento en honorarios es parte de editar.
         */
        'editor_facturas' => [
            'Factura' => ['ViewAny', 'View', 'Editar'],
            'Cuenta'  => ['DescontarHonorarios'],
        ],
    ];

    /**
     * Lo que NO entra en el comodín de dirección: lo tienen el super
     * administrador y el rol que lo nombre en la matriz.
     *
     * @var list<string>
     */
    public const FUERA_DEL_COMODIN = ['Editar:Factura'];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        /*
         * Antes de leer el universo: así dirección se los lleva por el
         * comodín y los demás los encuentran al cruzar.
         */
        foreach (self::PERMISOS_DE_PANTALLA as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        foreach (self::permisosSinPantalla() as $permiso) {
            Permission::findOrCreate($permiso, 'web');
        }

        /** @var Collection<int, string> $todos */
        $todos = Permission::query()->where('guard_name', 'web')->pluck('name');

        $this->avisarDeLosQueNoExisten($todos);

        foreach (self::MATRIZ as $nombreRol => $recursos) {
            $rol = Role::query()
                ->where('name', $nombreRol)
                ->where('guard_name', 'web')
                ->first();

            if (! $rol instanceof Role) {
                $this->command?->warn("  ⚠ Rol {$nombreRol} no existe todavía; corré RoleSeeder primero.");

                continue;
            }

            $rol->syncPermissions($this->resolver($todos, $recursos)->all());
        }

        /*
         * El de soporte, con todo (21-dic-2026). En este proyecto Shield
         * no lo intercepta (`define_via_gate => false`): tiene lo que se
         * le asignó al sembrarlo. Un permiso de pantalla nuevo
         * —«Laboratorio en vivo»— no lo veía ni el dueño del sistema
         * hasta que alguien volviera a correr Shield, que acá no se corre.
         */
        $soporte = Role::query()
            ->where('name', Utils::getSuperAdminName())
            ->where('guard_name', 'web')
            ->first();

        if ($soporte instanceof Role) {
            $soporte->syncPermissions($todos->all());
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->command?->info('✓ Matriz de permisos aplicada a los roles del hospital.');
        $this->command?->comment('  Los roles operativos quedan sin permisos hasta que exista su módulo.');
    }

    /**
     * Los permisos que ya no tienen pantalla propia pero siguen decidiendo
     * (los de cargos, desde que se quitó «Todos los cargos»).
     *
     * Viven en `config('filament-shield.custom_permissions')`, que es lo
     * que los muestra en la pantalla de roles; acá se crean para que una
     * instalación nueva los tenga sin depender de `shield:generate`, que
     * solo genera los de los Resources que existen.
     *
     * @return list<string>
     */
    public static function permisosSinPantalla(): array
    {
        /** @var array<array-key, mixed> $propios */
        $propios = (array) config('filament-shield.custom_permissions', []);

        $permisos = [];

        foreach (array_keys($propios) as $permiso) {
            if (is_string($permiso)) {
                $permisos[] = $permiso;
            }
        }

        return $permisos;
    }

    /**
     * Todos los permisos que la matriz nombra, sin el comodín.
     *
     * Público porque el test lo usa para verificar que ninguno sea
     * inventado. Es la contracara de haber pasado a nombres exactos.
     *
     * @return list<string>
     */
    public static function permisosDeclarados(): array
    {
        $declarados = [];

        foreach (self::MATRIZ as $recursos) {
            if (isset($recursos['*'])) {
                continue;
            }

            foreach ($recursos as $sujeto => $acciones) {
                foreach ($acciones as $accion) {
                    $declarados[] = "{$accion}:{$sujeto}";
                }
            }
        }

        return array_values(array_unique($declarados));
    }

    /**
     * Traduce la matriz a los permisos reales de ese rol.
     *
     * Comparación EXACTA, no por substring: con `str_contains`, la palabra
     * `Item` también casaría con `ViewAny:ItemPresentacion` el día que ese
     * Resource exista, y el rol se llevaría permisos que nadie le dio.
     *
     * @param Collection<int, string> $todos
     * @param array<string, list<string>> $recursos
     *
     * @return Collection<int, string>
     */
    private function resolver(Collection $todos, array $recursos): Collection
    {
        if ($recursos === []) {
            return collect();
        }

        if (isset($recursos['*'])) {
            return $todos->diff(self::FUERA_DEL_COMODIN)->values();
        }

        $permitidos = [];

        foreach ($recursos as $sujeto => $acciones) {
            foreach ($acciones as $accion) {
                $permitidos[] = "{$accion}:{$sujeto}";
            }
        }

        return $todos->intersect($permitidos)->values();
    }

    /**
     * Grita cuando la matriz nombra un permiso que no existe.
     *
     * Es la red que reemplaza al matching difuso: si alguien renombra un
     * Resource, esto sale en la consola del deploy en vez de dejar a un rol
     * mudo durante meses.
     *
     * @param Collection<int, string> $todos
     */
    private function avisarDeLosQueNoExisten(Collection $todos): void
    {
        if ($todos->isEmpty()) {
            $this->command?->warn(
                '  ⚠ No hay ningún permiso en la base. Corré shield:generate antes de la matriz.'
            );

            return;
        }

        $inexistentes = collect(self::permisosDeclarados())->diff($todos);

        if ($inexistentes->isEmpty()) {
            return;
        }

        $this->command?->error(
            '  ✗ La matriz nombra permisos que no existen: '.$inexistentes->implode(', ')
        );
        $this->command?->comment(
            '    Alguien renombró un Resource, o el formato de nombres de Shield cambió.'
        );
    }
}
