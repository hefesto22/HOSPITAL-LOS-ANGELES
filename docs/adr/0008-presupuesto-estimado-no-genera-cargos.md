# ADR-0008 — El presupuesto es un estimado que no genera cargos

**Estado:** Aceptado
**Fecha:** 2026-08-25
**Decididores:** Mauricio Cruz (Inversiones Olympo)

## Contexto

El hospital no vende cirugías a precio fijo. Vende un **presupuesto**:

> «Una cirugía de apéndice se le dice 40,000 y de ahí se le va restando lo de medicamentos, honorarios, comidas, camilla, todo. A veces es más, a veces menos. No hay precio fijo porque unos usan unos medicamentos y otros otros, honorarios más altos y esas cosas.»

Eso obliga a separar tres cosas que en el hospital se llaman igual y que el sistema tiene que tratar distinto:

| | Qué es | ¿Es plata? | Dónde vive |
|---|---|---|---|
| **Estimado** | «le sale como en 40,000» | No, es una proyección | **Este ADR** |
| **Anticipo** | La familia deposita 20,000 en caja | Sí, y es pasivo, no ingreso | Bloque 7 — caja |
| **Paquete cerrado** | Precio único que ya incluye X cosas | Sí, es precio | `TipoItem::Paquete` + `PoliticaCargo::IncluidoEnTarifa` (ya existe) |

El paquete cerrado ya está modelado y **no es lo que se decide acá**: `HOS-011 USO SALA DE OPERACIONES PAQUETE CESAREA 2H` es uso de sala por dos horas, no «todo incluido».

La tentación obvia —cargar los 40,000 a la cuenta y después restarle cargos negativos— rompe el append-only del ADR-0004, infla la base de ISV, descuadra los CHECK de `cuentas` y deja una cuenta que ya no dice qué se consumió.

## Decisión

**El presupuesto es un documento aparte que NO genera cargos.** La cuenta sigue siendo la única verdad: cargos reales, con su snapshot, append-only.

**El presupuesto solo aporta el denominador de un medidor.** El numerador ya existe y es gratis: `cuentas.total`, materializado en la misma transacción de cada cargo y verificado por CHECK.

```
Presupuestado   L 40,000.00   <- presupuestos.total, congelado al emitir
Consumido       L 28,350.00   <- cuentas.total, ya existe
Disponible      L 11,650.00   <- derivado en la consulta, NUNCA una columna
```

**Se presupuesta el TOTAL de la atención, no la porción del paciente.** Decisión del negocio: «se le da el total al paciente; ya los seguros arreglan qué pagan ellos y qué paga el cliente». La división pagador/paciente la sigue haciendo `CalculadoraDeCobertura` línea por línea, y no se refleja en el presupuesto. Es coherente con el ADR-0007: una atención, una cuenta, un total.

**Se cotiza con el mismo motor de precios que cobra.** `ResolutorDePrecio(item, convenio, fecha, sede)`. Si el caso es PALIG, el presupuesto sale con el tarifario de PALIG. Un presupuesto no inventa precios: los congela.

**El presupuesto puede nacer antes del encuentro.** Alguien llega solo a preguntar cuánto le sale. `encuentro_id` es nullable y se amarra al ingresar.

**Al pasarse, avisa y registra. Nunca bloquea.** Alerta al 80 % y al 100 %, marca la cuenta y deja constancia de quién siguió cargando. Un presupuesto agotado jamás detiene un cargo clínico — es la misma regla que impide rechazar la transfusión de las 23:50.

**La holgura va como línea visible.** Si el estimado real es 36,500 y se cotiza 40,000, el colchón de 3,500 es una línea que se ve. Mismo criterio con el que se descartó el precio de lista inflado para el adulto mayor: el margen no se esconde adentro de otros números.

## Estructura

```
plantillas_presupuesto --< plantilla_lineas     (APENDICECTOMIA trae sus ~22 lineas tipicas)
presupuestos           --< presupuesto_lineas   (cotizacion congelada, con vigencia)
presupuestos.encuentro_id -> encuentros         (nullable: se cotiza antes de ingresar)
presupuestos.presupuesto_anterior_id            (revision: el viejo queda sustituido)
```

**Las plantillas son la replicabilidad.** Otra clínica carga sus plantillas y cotiza sus cirugías sin que nadie escriba una migración.

**Una línea puede llevar precio escrito a mano** —el honorario del cirujano varía por médico— marcada como override. El presupuesto no es documento fiscal; puede.

**La revisión es un presupuesto nuevo**, no una edición: se complicó la cirugía, se emite el de 60,000 y el de 40,000 queda `sustituido` apuntado por `presupuesto_anterior_id`. Mismo patrón que `cuentas.cuenta_anterior_id`.

## Razones

**1. Un presupuesto que genera cargos deja de ser un presupuesto.** Vuelve la cuenta un neteo entre una promesa y unos consumos, y a los tres días nadie puede decir qué se le dio al paciente.

**2. El medidor ya estaba construido.** `cuentas.total` se actualiza bajo la misma transacción del cargo por el §13.5. Colgarle un denominador cuesta un `belongsTo` y una barra; recalcularlo con `SUM()` sobre una tabla particionada de millones de filas costaría la pantalla de cuentas abiertas.

**3. El estimado se corrige solo si se puede medir.** Presupuestado contra real por línea es el reporte que hace que la siguiente apendicectomía se cotice con datos y no con memoria.

## Consecuencias

**Obliga a:**

- **`disponible` es derivado.** Ninguna columna `consumido` ni `disponible` se almacena. Es la misma regla del kardex del ADR-0004.
- **Precios congelados al emitir.** Si el tarifario sube mañana, lo que la familia firmó no cambia.
- **Vigencia explícita.** Un presupuesto vale N días; vencido se recotiza, no se «reusa».
- **Avisar cuando el convenio no coincide.** Si se cotizó bajo CONTADO y la cuenta abrió con PALIG —el caso del NN de las 3 am del §1.5—, los precios del presupuesto son de otro pagador. Se marca y se ofrece recotizar; no se recalcula solo.
- **Un ítem cargado que no estaba en el presupuesto se avisa, no se impide.**

**Cierra:** el cargo de 40,000 con reversas, el precio de paquete en el catálogo y la columna `consumido`.

**Lo que NO decide este ADR:**

- **Anticipos y depósitos.** Son pasivos contables y viven en el bloque 7 con la factura y el cierre de caja. El presupuesto no sabe de plata recibida.
- **El paquete quirúrgico cerrado con excedente automático** (§9.G9). Cuando el hospital venda paquetes de verdad, se resuelve con `PoliticaCargo::IncluidoEnTarifa`, que ya existe.

**Verificado en código (25-ago-2026):** cuando cambia el pagador y un encuentro queda con dos cuentas, el consumo es la suma de `total` de las cuentas con estado distinto de `anulada`, **sin doble conteo**. `EstadoCargo::cuentaEnElSaldo()` devuelve `false` para `Trasladado` y `Cuenta::recalcular()` lo excluye: el cargo deja de sumar en la cuenta vieja en el mismo momento en que suma en la nueva.

## Cómo se verifica

- Un test que emita un presupuesto, cargue de más y espere que el cargo **pase** con la cuenta marcada en rojo.
- Un test que verifique que emitir un presupuesto no crea ninguna fila en `cargos`.
- Un test que suba el tarifario después de emitir y espere que el total del presupuesto no se mueva.
- En code review: cualquier `SELECT` que devuelva `disponible` lo calcula; si aparece como columna, se rechaza.

## Enmienda (3-dic-2026) — la cotización a nombre de alguien, impresa, con Vigente · Enviado · Anulado

Mauricio: «que se pueda crear la cotización a nombre de x paciente sin una plantilla y que se pueda imprimir… a veces piden cotización solo por exámenes… y que esté un toggle de vigente, enviado, anulado».

- **A nombre de un paciente registrado, o de quien solo pregunta.** `expediente_id` y `persona_id` pasan a ser opcionales; sin ellos va `a_nombre_de` (y `telefono`, opcional). Nunca los dos, nunca ninguno: lo exigen `presupuestos_tiene_a_quien` y `presupuestos_paciente_o_nombre`. La persona sigue al expediente (`CotizadorDePresupuesto::cambiarDatos()`).
- **A la cuenta, solo con paciente.** `presupuestos_a_la_cuenta_con_paciente` y `presupuestos_sin_paciente_sin_ingreso` en la base; «Agregar a la cuenta» dice qué hacer si está a nombre de alguien sin registrar.
- **Enviado no es un estado nuevo**: es una marca (`enviado_en`, `enviado_por`) sobre el borrador. El borrador se lee «Vigente». Volver a vigente borra la marca. **Anulado** pide motivo y no tiene vuelta (decisión de Mauricio). Los tres botones viven en la franja de arriba de la cotización; el listado tiene pestañas Vigentes, Enviados, En la cuenta y Anulados.
- **Nace con su fecha de vencimiento** (los días de la plantilla, o `sihla.presupuesto.dias_vigencia_por_defecto`): es lo que dice el papel desde la primera impresión. Agregarlo a la cuenta la vuelve a contar.
- **El papel**: `presupuestos.imprimir`, mismo membrete que la factura, sin nada fiscal y con «ESTE DOCUMENTO NO ES UNA FACTURA» y la nota del descuento de ley de la tercera y cuarta edad. Lo abre quien puede ver el presupuesto.
- **Quién cotiza**: caja, laboratorio y consulta externa (además de dirección). Las plantillas siguen siendo de dirección.
- **Agregar como en la cuenta** (Mauricio: «que sea más rápido y eficiente, así como el agregar a cuenta»): un solo campo que escanea o busca desde tres letras, las mismas tarjetas de la cuenta, un resultado se elige solo, la forma (suelta o el envase) solo si hay más de una, y «Agregar» deja el modal abierto para el siguiente; «Listo» lo cierra. Sin paquetes ni gasto del servicio (`Item::buscar(sinPaquetes: true, soloLoQueSeCobra: true)`).
- **Stock infinito no se topa**: el tope en la existencia (26-ago-2026) es para lo que lleva existencia de verdad. Con stock infinito no hay existencia que contar, y el tope no dejaba cotizar ningún medicamento.
- **Sin «Guardar datos»** (Mauricio: «ese botón es solo cuando la cotización se pasa a cuenta, y ahí sí pide que registre correctamente al paciente»): los datos se ponen al crear y quedan para leer. «Agregar a la cuenta» de una cotización sin ingreso pide la **cuenta abierta** del paciente y la amarra en la misma transacción (`AgregadorDePresupuestoALaCuenta::agregarEn()`): el nombre escrito a mano se va y queda el paciente. Tres caminos en el mismo modal (Mauricio: «si no está registrado debería poder registrarse de forma rápida ahí»): «Tiene cuenta abierta» (se elige), «Está registrado» (se elige al paciente y se le abre la cuenta) y «Registrarlo» (nombres —ya repartidos del nombre de la cotización—, nacimiento, sexo, DNI y teléfono opcionales). Registrar pasa por `RegistradorDePacientes` con su detector de duplicados: si se parece a alguien, avisa y no lo crea. La cuenta nueva se abre con el pagador de la cotización; todo va en una transacción (`registrarYAgregar()`, `abrirCuentaYAgregar()`). Si la cotización ya era de un paciente, solo se ofrecen sus cuentas o abrirle una.
- **Imprimir la marca enviada**: el botón «Imprimir» del modal marca la vigente como enviada (si quien imprime puede editarla) y después imprime. La lista abre en «Vigentes»; «Todos» va al final.

Verificado en `tests/Feature/Presupuestos/CotizacionTest.php`.

## Referencias

- ADR-0003 — el precio es una función con vigencia, jamás una columna del catálogo.
- ADR-0004 — append-only: por qué el saldo es derivado y corregir es enmendar.
- ADR-0007 — una atención, una factura: por qué el presupuesto es uno solo sobre el total.
- CLAUDE.md §9.G9 — el paquete quirúrgico y el excedente, que este ADR deja abierto a propósito.
