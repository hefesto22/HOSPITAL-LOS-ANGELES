# Dominio — Inventario, costeo y motor de precios

**Estado:** refleja lo que Mauricio explicó y decidió el 17-ago-2026.
**§4.5 (política de precio) está DECIDIDO.** Queda pendiente su confirmación en §2.6 (costo por producto vs por lote).

> **Corrección del 18-ago-2026 — §4.3 y §4.4 se reescribieron contra la fuente primaria.**
> Las cifras anteriores venían de prensa y estaban mal en dos puntos que movían dinero.
> El precio de lista de todo el catálogo bajó ~20 % como consecuencia. Ver §4.4.1.

Este documento es la especificación de los bloques **3 (catálogos y convenios)**, **5 (inventario)**, **6 (farmacia)** y la parte de precios del **7 (facturación)** del Apéndice B.

---

## 1. Lo principal, en una frase

> **Lo que entra, lo que sale, a qué costo entró, y cuánto cuesta hoy lo que TENGO** — no lo que costó históricamente. Sobre eso se decide el margen, y sobre el margen cae un descuento por edad que es obligación legal.

---

## 2. El costo — promedio ponderado **móvil**

### 2.1 La fórmula

Cada **entrada** recalcula el costo promedio contra la **existencia actual**:

```
                    (existencia_actual × costo_promedio_actual) + (cantidad_que_entra × costo_de_entrada)
nuevo_promedio  =  ───────────────────────────────────────────────────────────────────────────────────────
                                       existencia_actual + cantidad_que_entra
```

### 2.2 Lo que NO es

**No** es el promedio de todas las compras históricas. La diferencia es sustantiva: si un producto se agotó y se vuelve a comprar, el promedio **arranca del costo nuevo** y no arrastra el de hace dos años. Un promedio histórico haría que el sistema reporte una utilidad que no existe.

### 2.3 Reglas que se derivan

- **Las salidas NO alteran el promedio.** Salen al promedio vigente al momento del movimiento. Solo entradas, devoluciones a proveedor y ajustes de costo lo mueven.
- **El costo de entrada incluye todo lo que costó poner el producto en bodega**, no solo la factura: flete, importación, y **el ISV pagado en compras destinadas a venta exenta**, que no es crédito fiscal recuperable y va al costo (⚠️ pendiente #4 de `dominio.md`, confirmar con el contador).
- **La conversión de unidad se aplica ANTES de promediar.** Si se compra por caja y se vende por unidad, el costo se lleva a la unidad mínima. Promediar caja contra unidad da un costo mil veces mayor y nadie lo nota hasta el cierre.
- **Con existencia 0 o negativa, el promedio se reinicia al costo de la entrada.** Sin esta regla la fórmula divide por cero o produce un promedio absurdo.
- **El costo promedio es por `(item, sede, almacén)`**, según ADR-0002. Dos sedes que compran al mismo proveedor a precios distintos no comparten costo.
- **Todo movimiento es append-only** (ADR-0004). El promedio resultante se **guarda en la fila del movimiento**, no solo en el producto: así se puede reconstruir el costo de cualquier fecha sin recalcular la historia.

### 2.4 Ejemplo trabajado — el que se convierte en test

| # | Movimiento | Cant. | Costo unit. | Existencia | Promedio | Valor |
|---|---|---:|---:|---:|---:|---:|
| 1 | Entrada | 100 | 10.00 | 100 | **10.0000** | 1,000.00 |
| 2 | Salida | 40 | *10.00* | 60 | 10.0000 | 600.00 |
| 3 | Entrada | 100 | 13.00 | 160 | **11.8750** | 1,900.00 |
| 4 | Salida | 160 | *11.875* | 0 | 11.8750 | **0.00** |
| 5 | Entrada | 50 | 9.00 | 50 | **9.0000** | 450.00 |

Fila 3: `(60 × 10 + 100 × 13) / 160 = 11.875`.
Fila 4: al agotar, el valor de inventario debe quedar **exactamente L 0.00**. Es el test de §9.G3 — si queda un centavo, el redondeo está mal.
Fila 5: la existencia estaba en cero, así que el promedio **no arrastra** el 11.875.

### 2.5 Precisión

El costo promedio se guarda con **más decimales que el dinero** (4, no 2). Redondear el promedio a 2 en cada entrada acumula error y a los seis meses el valor de inventario no cuadra con la contabilidad.

### 2.6 ⚠️ Pendiente de confirmar

- ¿El costo promedio se lleva también por **lote**, o solo por producto? El lote es obligatorio para farmacia por trazabilidad y vencimiento (ARSA), pero eso es distinto de costear por lote. **Recomendación: promedio por producto, lote solo para trazabilidad y FEFO.** Costear por lote obliga a decidir de qué lote salió cada unidad y complica la dispensación sin beneficio contable.

### 2.7 🔴 La recepción ya no pide costo — DECIDIDO (11-oct-2026)

**Decisión de Mauricio:** en la recepción *«solo coloquen el registro de lo que entró, sin costos ni nada de eso»*. Quien recibe en bodega no maneja facturas (la matriz de permisos ya le niega Compras), y el precio de farmacia **deja de derivarse del costo**: se va a escribir como **precio mínimo del envase** (ver §4.5, parte 2, pendiente).

| | Antes | Desde el 11-oct-2026 |
|---|---|---|
| Lo que pide la recepción | qué, cuántas, contenido, **costo por caja**, lote, vence | qué, cuántas, lote, vence |
| Costo de la línea | número (cero = donación) | **vacío** = «se recibió sin costo» |
| Promedio móvil | se mueve con cada entrada | **no se toca**: lo que entra sin costo se valoriza al promedio vigente, como un ajuste, y la cantidad base se pone al día |
| Precio al primer ingreso | se calculaba del costo | **no se siembra**: se fija a mano en la ficha |

- **Vacío NO es cero.** Cero es una donación, que entra al promedio y lo baja; vacío no lo toca. La base exige las dos columnas de costo juntas o ninguna.
- **El servicio sigue aceptando costo** (`LineaRecibida::$costoPorPresentacion` es opcional), para un import del sistema viejo o el día que se quiera volver a costear. Las recepciones viejas conservan el suyo.
- **Lo que se deja de tener:** costo promedio al día, valor del inventario en lempiras y margen real por producto. Las facturas de proveedores siguen en Compras, para el ISV.
- La pantalla tampoco pide ya «Trae» (unidades por caja): lo pone la presentación. Si el laboratorio cambia el envase, se carga otra presentación.

Pruebas: `tests/Feature/Inventario/RecepcionesTest.php`, sección «Sin costo».

---

## 3. Unidades — cómo se compra y en qué se vende

Un producto tiene **al menos dos unidades** y un factor entre ellas.

| Concepto | Ejemplo |
|---|---|
| `unidad_compra` | caja |
| `factor_conversion` | 100 |
| `unidad_dispensacion` | ampolla |

> **Caja de Nantium: se compra la caja de 100 ampollas, se dispensa la ampolla.**

**El kardex se lleva SIEMPRE en la unidad mínima de dispensación.** Guardarlo en unidad de compra obliga a fracciones en cada salida y hace imposible cuadrar.

### 3.1 Fraccionables (ml / cc)

**Decisión de Mauricio: depende del medicamento Y del caso — las dos formas coexisten.**

Eso obliga a dos niveles:

1. **En el catálogo:** bandera `fraccionable` (sí/no) y unidad de fracción (ml, cc, mg). Una ampolla no es fraccionable; un frasco de nebulización sí.
2. **En la dispensación:** para un ítem fraccionable, quien dispensa elige **cobrar la dosis aplicada** o **cobrar el envase completo**, y el sistema registra cuál se usó y por qué.

Reglas que esto arrastra:

- **Envase abierto = existencia parcial con su propia vida útil.** Muchos multidosis vencen a las 24–48 h de abiertos, sin importar la fecha del frasco. Hay que guardar `abierto_en` y una caducidad post-apertura por producto.
- **El sobrante que se descarta es MERMA, no venta.** Debe salir del kardex con motivo, no desaparecer. Si no, el inventario "cuadra" porque nadie registró lo que se botó.
- **El precio del ml no es el precio del frasco entre los ml.** Cuando se cobra por dosis casi siempre se pierde producto; el margen tiene que absorberlo o el hospital pierde en cada nebulización.

### 3.1.1 La tableta o la caja sin abrir — DECIDIDO (10-oct-2026)

> **Mauricio:** «Cuando son tabletas debería poderse poner si se dispensa en tableta o caja. La unidad de envase está bien porque es donde viene envasado, y a veces el envase es un frasco que trae 100. Pero debería poderse manejar el envase y cómo se dispensa.»
>
> **Mauricio (11-oct-2026):** «El blíster es una presentación que se vende, pero casi siempre llega en cajas, así que si una caja tiene 100 pastillas y el blíster son 10 pastillas se pueden sacar 10 blísteres de una caja.»

| Decisión | Resolución |
|---|---|
| Qué hay que configurar | **Nada nuevo.** «Se dispensa en» ya dice lo menos que se entrega (y es la unidad del kardex y del precio); cada presentación cargada ya es un envase que se puede entregar cerrado. Un interruptor por presentación («también se vende sin abrir») se probó y se sacó el mismo día: pedía contestar algo que la ficha ya dice |
| Dónde se cargan los envases (11-oct-2026) | En la ficha, **«Formas de venta»**, junto con el producto y también al crearlo: la unidad suelta sale de «Se dispensa en» y no se carga; «+ Blíster», «+ Caja», «+ Frasco» agregan la fila con el envase elegido y solo falta cuántas trae (la caja, en total de tabletas). Al guardar se crean las presentaciones con su nombre (`CAJA X 100 TAB`). Una forma por la que ya entró mercadería (lotes, recepciones, cargos, préstamos o precio propio) **no cambia de tamaño ni se quita**; una que nunca se usó, sí. La lista «Presentaciones de compra» dejó de existir en farmacia (`SincronizadorDeFormasDeVenta`) |
| El envase principal (11-oct-2026) | Se elige con la **estrella**, que está en cada fila y en la línea de la suelta. Mientras nadie elija, es el más grande (la caja en las tabletas). La suelta también puede ser la principal: el suero que se dispensa por BOLSA y llega en CAJA X 12. Se guarda en `es_predeterminada`; con la suelta como principal, ninguna presentación lo lleva. Hoy ordena el listado y los presupuestos; en la parte 2 es el envase al que se le pone el **precio mínimo** |
| Al cobrar | «¿Cómo se le agrega?» ofrece la unidad de «Se dispensa en» y cada envase **sin abrir**. Con más de una forma, **nada viene marcado**: lo elige quien cobra y el formulario no deja seguir sin respuesta |
| Qué significa vender el envase | **Multiplica la cantidad, no cambia el precio**: 1 CAJA X 100 = 100 TAB que salen del kardex, al precio de 100 tabletas. El renglón de la cuenta se lee «1 CAJA» (`cargos.cantidad_presentacion`) |
| Qué envases NO se ofrecen | Los de una sola unidad («AMPOLLA X 1» es lo mismo que una ampolla) y los de lo que no se almacena (en un honorario las presentaciones son variantes, no cajas) |
| De qué lote sale un envase sin abrir (11-oct-2026) | **Entero y de UN solo lote**: del que entró en ese envase, o del que entró en uno más grande que **lo trae adentro** —el BLISTER X 10 sale de un lote de CAJA X 100—. Al revés no: una caja no se arma con blísteres ni con lo que quedó de una caja abierta (§9.F9) |
| Qué envase trae otros adentro | Las tres cosas juntas: (1) su unidad lo dice —**Unidades › «Trae otros envases adentro»**, una vez por tipo de envase: CAJA sí; FRASCO no, porque trae las tabletas sueltas—; (2) son de tipos distintos —una CAJA X 30 no trae cajas de 10—; (3) el contenido es múltiplo exacto —una CAJA X 100 no trae blísteres de 14— |
| Cuántos hay sin abrir en un lote | Solo los enteros, como se cuentan en el estante: lo suelto se saca de lo ya abierto. De un lote de cajas con 95 tabletas salen **9 blísteres y ninguna caja**; con 160, una caja. «¿De dónde sale?» muestra ese número y nombra el envase a abrir: «sacalo del lote X, de una CAJA X 100» |
| Varios envases de varios lotes | Una fila por lote con sus envases enteros: dos cajas de un lote y una de otro son filas de 2 y 1, y la suma da exactamente lo vendido |
| Precio del blíster sacado de una caja | El de la tableta en la caja, por diez: caja a L 120 → L 1.20 la tableta → **L 12 el blíster** (regla de Mauricio, §4.5) |

La regla vive en `App\Services\FormasDeCobro` y la prueba `tests/Feature/Cuentas/CajaSinAbrirTest.php`.

### 3.2 Otros atributos del producto

**Código de barras del producto (10-oct-2026):** se carga una vez en la ficha, en Identificación —el de la caja del fabricante, distinto por marca— y lo **heredan todas sus presentaciones**: escanearlo encuentra el producto en cualquiera de sus envases, en el cobro, la recepción, el conteo, el ajuste y el presupuesto. No se copia a cada presentación (la recepción no sabría si entraron 100 o 10); un envase lleva código propio solo si trae uno distinto. Un mismo código no puede estar en dos productos ni en un producto y un envase.

**Sin código de fábrica (11-oct-2026):** con el campo vacío, la ficha ofrece **«Asignar el del hospital»**, que le pone como código de barras su código interno (`MED-101`): ya es único, el escáner lo encuentra y es el que se dicta por teléfono. Recién con ese código asignado aparece **«Imprimir etiquetas»**. Si el producto tiene un código de fábrica, no se ofrece ninguna de las dos: la caja ya lo trae impreso.

Código de barras propio e **impresión de etiquetas** para producto (ZPL — ver pendiente #7 de `dominio.md`), tipo de medicamento, presentación, principio activo (ATC), registro sanitario ARSA, si es controlado, y lote + vencimiento obligatorios.

### 3.3 El oxígeno: una hora por flujo que se resta del tanque — DECIDIDO Y CONSTRUIDO (2-dic-2026)

> **Mauricio**, con la lista del sistema viejo: el oxígeno se cobra por **hora** según el flujo («OXIGENO A 3 LITROS POR HORA», L 90), y «cada flujo se resta del mismo producto, los tanques, sin importar si es 10, 20 o 30 litros». Al llegar la factura se registran los tanques: 10 de 5.9 m³ son 59,000 litros.

| Qué | Cómo |
|---|---|
| **OXIGENO MEDICO** (lo que se compra) | Producto, Insumo, se despacha en **LITRO**, con **TANQUE X 5900**. Sin precio y como gasto del servicio: no se cobra directo, como un kit. **Stock infinito por ahora**: solo se anota lo que se usó; con existencia real, las recargas entran por Recibir mercadería en TANQUE |
| **OXIGENO A N LITROS POR HORA** (lo que se cobra) | Nueve **servicios** (1, 3, 5, 10, 20, 30, 40, 50, 60) que se cobran por **HORA** con el precio de la lista del hospital (L 30 … L 270). La tarifa **no es proporcional** (1 L → L 30, 10 L → L 220): por eso es un ítem por flujo y no un precio por litro |
| Qué gasta cada flujo | En su pestaña **«Qué gasta»**: OXIGENO MEDICO, **flujo × 60 litros por hora** (el dial del flujómetro marca litros por minuto). Cobrar 2 horas de A 3 LITROS anota 360 L |
| De qué almacén | El examen de laboratorio sigue saliendo del LABORATORIO. Lo demás, de donde está el insumo: en stock infinito, el primero de su «Dónde hay»; con existencia real, el que más tiene (`GastosDelServicio::estanteDelGasto()`) |
| USO DE OXIGENOTERAPIA DE ALTO FLUJO | Procedimiento, L 1,200 por uso (el equipo). No gasta del tanque: eso lo hace la hora del flujo |
| Descuento de ley | Los flujos con el de **medicamento y material**; el alto flujo, **servicio hospitalario** |

Se carga con `OxigenoSeeder` (idempotente: no pisa precios ni recetas). Lo probado está en `tests/Feature/Cuentas/OxigenoPorHoraTest.php`.

**Primero se probó** cobrar un solo OXIGENO en LITRO con campos de flujo × horas en el cargo (`2026_12_02_120000`); se retiró el mismo día (`2026_12_02_130000`) al ver que la tarifa es por hora y por flujo.

⚠️ **Pendiente:** «Consumo de productos» lee los cargos de productos, no lo que gastan los servicios (`consumos_de_cargo`). Los litros quedan anotados pero todavía no se ven en ese reporte — lo mismo pasa con los kits del laboratorio.

---

## 4. El precio — la cadena completa

### 4.1 Las dos rutas

**Ruta A — productos que se compran y se venden (farmacia, insumos):** el precio se **deriva del costo**.

```
costo_promedio_ponderado  ──×(1 + margen)──►  precio_de_lista  ──−descuento_legal──►  precio_al_paciente
```

**Ruta B — servicios (habitación, camilla, uso de equipo, laboratorio, radiografía, honorarios):** el precio **no se deriva de nada**, se fija en el tarifario.

Las dos rutas terminan en lo mismo: una fila de tarifario con vigencia (ADR-0003). **La Ruta A no reemplaza al tarifario: lo alimenta.** El margen es la regla que *genera* el precio; el precio vigente es el que manda.

### 4.2 ⚠️ Por qué esa distinción no es burocracia

Mauricio pidió que el ponderado sea **automático en cada entrada**. Perfecto — **pero el precio de venta se congela en el cargo.**

Sin ese congelado, cada compra nueva le cambiaría el precio a las facturas ya emitidas: se reimprime una factura de hace tres meses y sale con otro monto. Eso es hallazgo fiscal y rechazo de reclamo del seguro.

**Con snapshot en el cargo (ADR-0003), recalcular el precio automáticamente es seguro.** Las dos cosas conviven.

**Salvaguarda que hay que agregar:** alertar cuando una entrada mueva el costo promedio más de un umbral configurable (p. ej. 25 %). Un cero de más digitado en el costo de una factura de compra se propaga al mostrador en segundos y nadie lo revisa.

### 4.3 Rangos de edad — detección automática

| Rango | Edad | Aplica a |
|---|---|---|
| Normal | < 60 | — |
| **Tercera edad** | **60+** | **Todos los descuentos en salud** (Art. 30, Decreto 199-2006) |
| Cuarta edad | 80+ | **Solo servicios básicos**, NO salud (Art. 31 reformado, Decreto 45-2025) |

**En salud hay un solo umbral: 60 años.** La cuarta edad existe en la ley, pero vive en otra sección — ver §4.4.

**El rango se calcula de la fecha de nacimiento del paciente, contra la FECHA DEL SERVICIO** — nunca contra la fecha de facturación ni contra "hoy". Un paciente que cumple 60 durante la hospitalización cambia de rango a mitad de la cuenta, y cada cargo debe llevar el rango vigente el día que se generó.

**El rango se guarda en el snapshot del cargo.** Recalcularlo al reimprimir daría otro resultado.

Los rangos, sus edades y sus porcentajes son **configuración con vigencia**, no constantes (§1.1). La ley se reformó en enero de 2026 y volverá a reformarse. **La cuarta edad se modela desde ya aunque hoy no aplique a salud**: el día que el Congreso la extienda a servicios médicos —que es exactamente lo que la prensa ya daba por hecho— es una fila de configuración, no un despliegue.

### 4.4 ⚠️ Los descuentos son OBLIGACIÓN LEGAL, no política comercial

**Fuente:** Ley Integral de Protección al Adulto Mayor y Jubilados, **Decreto Legislativo 199-2006**, Capítulo VI, Sección I, **Artículo 30**. Verificado el 18-ago-2026 contra el texto de la ley publicado por la Biblioteca Virtual en Salud de Honduras.

| Numeral | Concepto | Descuento |
|---|---|---:|
| 30.5 | Servicios de salud en **hospitales y clínicas privadas** | **25 %** |
| 30.6 | **Medicamentos y material quirúrgico** (con receta) | **25 %** |
| 30.7 | Honorarios por **consulta médica general** | **25 %** |
| 30.7 | Honorarios por **consulta médica especializada** | **30 %** |
| 30.8 | **Intervención quirúrgica** | **30 %** |
| 30.8 | **Odontología, optometría y oftalmología** | **30 %** |
| 30.8 / 30.9 | **Radiología y laboratorio** | **30 %** |
| 30.9 | **Medicina computarizada** (TAC y similares) | **30 %** |

**Requisito del numeral 6, confirmado en el Artículo 34:** el descuento en medicamentos exige **receta original firmada y sellada** por médico colegiado o en servicio social autorizado. No es opcional y el sistema tiene que poder demostrar que existía — ver §4.4.2.

**El incumplimiento se denuncia ante Protección al Consumidor (línea 115).**

#### 4.4.1 🔴 Qué cambió respecto de la versión anterior de este documento

La versión del 17-ago decía «30 % consulta de especialista · 25 % medicamentos · **20 % hospitales y clínicas privadas** · **hasta 40 % cuarta edad (80+)**». Dos errores, los dos con consecuencia en dinero:

1. **Hospitales y clínicas privadas es 25 %, no 20 %** (numeral 30.5).
2. **El Decreto 45-2025 NO toca salud.** Reforma el **Artículo 31**, que es la *Sección II — Descuento al Pago de Servicios*: energía eléctrica, agua, telecomunicaciones, cable, bienes inmuebles y salida aeroportuaria. Ahí sí existe la cuarta edad con 35 % (40 % en cable). **El Artículo 30, que es el de salud, quedó intacto.** El título oficial del decreto lo dice literalmente: *"Reformar el Artículo 31 … Sección II, Descuento al Pago de Servicios; y adicionar los artículos 31-A y 31-B"*.

**Consecuencia:** el descuento máximo que puede recibir un ítem de salud es **30 %**, no 40 %. Y para medicamentos es **25 %**.

Con el costo de L 10.00 y el margen objetivo de 120 % del §4.5:

| | Antes (dato de prensa) | **Ahora (Art. 30)** |
|---|---:|---:|
| Descuento máximo del medicamento | 40 % | **25 %** |
| Precio de lista | 22.00 ÷ 0.60 = L 36.67 | **22.00 ÷ 0.75 = L 29.33** |
| Paga el paciente < 60 | L 36.67 | **L 29.33** |
| Paga el adulto mayor | L 22.00 (a los 80) | **L 22.00 (a los 60)** |

**El adulto mayor paga lo mismo; el paciente común paga 20 % menos.** El precio de lista anterior le cobraba de más a todo el que no tiene descuento, para protegerse de un descuento que no existe en salud. La preocupación de competitividad frente a las farmacias de barrio que quedó anotada en la versión anterior se resuelve sola con el dato correcto.

Y hay un cambio de fondo: antes el piso de 120 % se tocaba solo con pacientes de 80+, que son pocos. **Ahora se toca con todos los de 60+**, que en un hospital son muchos. El piso dejó de ser un caso raro y pasó a ser el precio real de una parte grande de la venta — razón de más para que `margen_objetivo` sea afinable por categoría.

#### 4.4.2 Consecuencias de diseño

1. **El porcentaje depende del TIPO de ítem, no del paciente.** Un paciente de 65 años lleva, en la misma cuenta, 25 % en el medicamento, 30 % en el honorario del especialista y 25 % en la habitación. **Se resuelve por línea, exactamente igual que el ISV.**
2. **El eje del descuento no es `TipoItem`, es una categoría legal propia.** Consulta general (25 %) y consulta especializada (30 %) son el mismo tipo de ítem —honorario— con porcentajes distintos. Por eso cada ítem lleva una **`categoria_legal_de_descuento`** nombrada por el numeral del Artículo 30 que la sustenta. Así el sistema puede responder *"este ítem lleva 30 % porque cae en el numeral 8"*, que es lo que hay que contestar cuando llega una denuncia a la línea 115.
3. **Los porcentajes van como configuración con vigencia**, por categoría legal y rango de edad. **Prohibido dejarlos como constante en código** (§1.1): el día que la ley cambie, se edita configuración, no se despliega.
4. **El descuento en medicamentos exige receta (Art. 34).** El cargo guarda si hubo receta y cuál. En dispensación a paciente internado sale de la orden médica y es automático; **en venta de mostrador al público hay que capturarla**, y si no la hay, el descuento no procede y el sistema debe decir por qué en vez de aplicarlo en silencio.
5. El paciente acredita la condición con **tarjeta de identidad**; los jubilados, con carné del IPM o INJUPEMP. El MPI ya exige documento de identidad (§8.2) y ya distingue el carné de jubilado como tipo propio, así que la detección es automática — pero el documento debe estar **verificado**, no digitado a ojo.

### 4.5 Política de precio — DECIDIDA

> ✅ **Construido el 11-oct-2026 — el precio de farmacia se escribe como el MÍNIMO del envase principal.** Mauricio: *«la caja a 120 es lo mínimo que puede pagar la cuarta edad; menos de ahí se considera pérdida»*. El resto de esta sección sigue valiendo igual: **un solo precio de lista para todos**, `lista = mínimo ÷ (1 − descuento máximo)`, y ningún descuento puede bajar del mínimo. Detalle en §4.6.

> **Decisión de Mauricio, 17-ago-2026:**
> **el margen nunca baja del 120 % en medicamentos, sin importar la edad del paciente ni el descuento legal que le corresponda.**

Se implementa con **un solo precio de lista, igual para todos**, calculado desde el **peor caso** de descuento que ese ítem puede recibir:

```
                   costo_promedio × (1 + margen_objetivo)
precio_lista  =  ─────────────────────────────────────────
                    1 − descuento_maximo_del_item
```

### Resultado con costo L 10.00, margen objetivo 120 %, descuento máximo 25 %

`precio_lista = 22.00 / 0.75 = ` **L 29.33 para todos**

| Rango | Precio de lista | Descuento legal | **Paciente paga** | Margen |
|---|---:|---:|---:|---:|
| Normal (< 60) | 29.33 | — | **29.33** | 193 % |
| Tercera edad (60+) | 29.33 | 25 % | **22.00** | **120 % ← el piso** |

**El piso se cumple siempre**, y se toca exactamente en el caso de mayor descuento. Nadie recibe un precio de lista distinto por su edad: el descuento cae sobre el mismo precio que ve cualquiera, así que el adulto mayor **sí paga menos** que el paciente que va detrás en la fila.

### Por qué se calcula desde el peor caso y no desde el rango normal

Si la lista se fijara en L 22.00 (el margen objetivo sobre el rango sin descuento), el adulto mayor pagaría L 16.50 y el margen caería a 65 %. Fijarla desde el descuento máximo es lo que convierte el 120 % en **piso garantizado** en lugar de en objetivo que se incumple con cada paciente mayor.

### Reglas de implementación

- **`margen_objetivo` es configuración por categoría de producto, con vigencia.** No es una constante ni un valor único global (§1.1).
- **`descuento_maximo_del_item`** sale de la tabla de descuentos legales `(categoría legal × rango de edad)`, también con vigencia. Un medicamento (25 %) y una radiografía (30 %) tienen máximos distintos.
- **Antes de confirmar un precio, la pantalla muestra el margen resultante en CADA rango de edad**, ya con el descuento aplicado. La decisión se toma con los números a la vista, no a ojo.
- **Alerta si algún rango cae bajo el piso configurado**, y alerta también cuando una entrada mueva el costo promedio más de un umbral (§4.2).
- **Redondeo:** se redondea una sola vez, sobre el precio de lista. El descuento se aplica sobre la lista ya redondeada. El snapshot del cargo guarda **los tres valores** — lista, descuento aplicado y neto — porque recalcular cualquiera de ellos después da diferencias de centavos que en una auditoría hay que explicar.

### ⚠️ Dependencia directa con la normativa

**El precio de lista de TODO el catálogo depende del descuento máximo legal**, como acaba de quedar demostrado: corregir un dato movió el precio de cada medicamento un 20 %.

Por eso los porcentajes van como **configuración con vigencia y jamás hardcoded**: el día que se confirmen contra el ejemplar físico de La Gaceta —o que la ley vuelva a reformarse, como se reformó en enero de 2026— se recalcula el catálogo desde configuración, sin desplegar código.

**Lo que todavía conviene hacer:** un abogado debería leer el ejemplar de La Gaceta No. 31,361 del 21-jul-2007 y confirmar que el Artículo 30 no fue reformado por ningún decreto posterior al 45-2025. La verificación de este documento se hizo contra el texto de la ley publicado por la Biblioteca Virtual en Salud y contra el título oficial del Decreto 45-2025 en el portal del SAR; es sólido, pero no reemplaza a un abogado revisando la consolidación completa.

---


### 4.6 Precio por forma de venta — DECIDIDO Y CONSTRUIDO (11-oct-2026)

> **Mauricio:** «Al colocarle precio sería a la total, cuánto se debe de vender, para que calcule de la mejor manera el desglose de cómo se vende cada cosa… si compra la caja, 120 es el precio de promoción.»

| Decisión | Resolución |
|---|---|
| Qué se escribe | **Un solo número**: el mínimo del envase principal (el de la estrella en «Formas de venta») —lo que paga la cuarta edad—. «Fijar el precio de venta», en la pestaña Precios del producto |
| Lo demás | Se calcula y se muestra antes de guardar, en una tabla: lista para todos, tercera y cuarta edad, por cada forma |
| La caja es la promoción | El blíster y la tableta suelta llevan **recargo por unidad**: por defecto **+10 % el envase más chico** y **+25 % lo suelto**. Los envases más grandes que el principal no llevan recargo |
| Dónde se configuran los recargos | **«Márgenes y recargos»**, por tipo de ítem y con vigencia (columnas `recargo_envase` y `recargo_suelta` de `margenes_objetivo`); y al fijar el precio se pueden cambiar **para ese producto** |
| Lista | `mínimo ÷ (1 − descuento máximo)`, redondeada **hacia arriba**: a L 0.05 debajo de L 10, a L 0.50 hasta L 100 y a L 1 arriba (`sihla.precios.redondeo_de_lista`). Hacia arriba para que la cuarta edad nunca pague menos que el mínimo |
| Qué se guarda | La suelta: la fila sin envase, precio por unidad. Cada envase: su fila, con el precio por unidad **y el del envase entero exacto** (`tarifarios.precio_envase`) |
| Cómo se cobra | **El precio es de la forma en que se vende, no del lote del que sale.** La caja sin abrir se cobra a `precio_envase` × cajas —exacto, sin pasar por el unitario—; el blíster sin abrir, al del blíster aunque salga de una caja; lo suelto, al de la suelta |

**Golden tests** (`tests/Feature/Catalogo/PrecioPorFormaDeVentaTest.php`):

| Mínimo de la caja | Forma | Lista | Tercera (25 %) | Cuarta (40 %) |
|---|---|---:|---:|---:|
| L 120 | CAJA X 100 ★ | **L 200.00** | L 150.00 | L 120.00 |
| | BLÍSTER X 10 (+10 %) | **L 22.00** | L 16.50 | L 13.20 |
| | TABLETA (+25 %) | **L 2.50** | L 1.87 | L 1.50 |
| L 87 | CAJA X 100 ★ | **L 145.00** | L 108.75 | L 87.00 |
| | BLÍSTER X 10 | **L 16.00** | L 12.00 | L 9.60 |
| | TABLETA | **L 1.85** | L 1.39 | L 1.11 |

⚠️ La tercera edad paga **L 1.87** la tableta de L 2.50 y no 1.88: el descuento (L 0.625) se redondea a L 0.63 y se resta, igual que en la cuenta.

⚠️ **Suero:** si la principal es la unidad suelta (la BOLSA, estrella en la línea de la suelta), la CAJA X 12 sale a 12 bolsas sin recargo: no se cobra más por llevarse más.

### 4.7 Los precios se ajustan solos — DECIDIDO Y CONSTRUIDO (13-oct-2026)

> **Mauricio:** «Si cambio el blíster a 12 tabletas tiene que actualizar el precio para no vender a pérdida, y eso automático; lo mismo si el descuento cambia, a más o a menos. Si baja al 30, bajan los precios para seguir vendiendo con ganancia y con mejores precios. Y que quede en el historial que el descuento o la cantidad cambió y por eso se modificó el precio.»

| Decisión | Resolución |
|---|---|
| Qué se guarda al «Cambiar el precio» | Además de las filas del tarifario, **el mínimo y los recargos** en `precios_minimos` (por producto y sede, con vigencia): `minimo` por el envase en que se escribió y su `contenido`. Los precios fijados antes se recuperaron del motivo en la migración |
| Qué se conserva al recalcular | **El mínimo POR UNIDAD** (L 120 ÷ 100 = L 1.20 la tableta). Si la caja pasa a 120, su mínimo pasa a L 144; si la principal pasa a ser el blíster de 10, su mínimo es L 12. Ninguna tableta queda más barata que lo decidido |
| Cuándo se recalcula | Al guardar la ficha con un envase cambiado, agregado o con otra principal (`EditProducto`, en la misma transacción); al guardar un descuento por edad que rige desde hoy (job `AjustarPreciosAlDescuentoPorEdad`, después del commit), y a las 00:10 del día en que empieza o termina uno cargado a futuro (`precios:seguir-el-descuento`) |
| Qué escribe | Solo si alguna lista cambia. Filas nuevas desde ese día con el porqué: «AJUSTE AUTOMÁTICO: CAMBIÓ EL DESCUENTO POR EDAD (CUARTA EDAD 40 % → 45 %)» o «AJUSTE AUTOMÁTICO: BLISTER X 10 TAB PASÓ A BLISTER X 12 TAB». El mínimo guardado no cambia: nadie decidió otro |
| Si ya se cobró con el precio de ese día | El ajuste arranca al día siguiente (el de hoy ya lo cita una factura) |
| Lo que no toca | Una lista cuya última fila no salió de un mínimo (cargada a mano o por un ajuste masivo): alguien decidió otra cosa y el sistema no le pasa por encima. La ficha avisa si la cuarta edad queda debajo del mínimo |
| Envase usado que cambia de tamaño | **Se reemplaza, no se edita** (§9.G11): el viejo queda retirado —borrado lógico, vigencia cerrada ayer, precios cerrados— y todo lo que pasó con él lo sigue leyendo como era (`withTrashed()` en lotes, cargos, recepciones, préstamos, presupuestos y tarifario). Los lugares del stock infinito que lo tenían pasan al nuevo. Un envase usado sigue sin poder **quitarse** |
| Lo que quedó en el estante | Los lotes que entraron en el envase viejo siguen en su lote y se venden sueltos; los que entraron en una caja retirada siguen dando los blísteres que traen (`FormasDeCobro::envasesQueLoTraen`) |

**Golden tests** (`tests/Feature/Catalogo/PreciosQueSeAjustanSolosTest.php`), mínimo L 120 por la CAJA X 100, recargos 10 / 25 %:

| Cambio | CAJA | BLÍSTER | TABLETA |
|---|---:|---:|---:|
| Cuarta edad 40 % (antes) | L 200.00 | L 22.00 (X 10) | L 2.50 |
| Cuarta edad sube a 45 % | **L 219.00** | L 24.00 | L 2.75 |
| Cuarta edad baja a 30 % | **L 172.00** | L 19.00 | L 2.15 |
| Blíster de 10 a 12 | L 200.00 | **L 26.50** (X 12) | L 2.50 |
| Caja de 100 a 120 | **L 240.00** (X 120) | L 22.00 | L 2.50 |
| Estrella al blíster | L 200.00 | **L 20.00** | L 2.50 |

### 4.8 Cuánto del descuento de ley va dentro del precio — DECIDIDO Y CONSTRUIDO (2-dic-2026)

> **La doctora:** «que se trabaje con descuento real para la tercera y cuarta edad».
> **Mauricio:** «que se pueda configurar: si es 0, son precios y descuentos reales; si es otro número, ahí empiezan a cambiar los precios. Y que los descuentos de farmacia cambien en consecuencia de lo que esté configurado».

Hasta acá (§4.6) la lista era **siempre** el precio escrito ÷ (1 − el descuento de ley más alto). Ahora ese divisor es configuración: `margenes_objetivo.cubre_descuento`, en «Márgenes y recargos». Se guarda en la fila de cada tipo (medicamento / insumo) pero es **uno para toda la farmacia** (ver la tabla).

| Decisión | Resolución |
|---|---|
| Vacío (nulo) | **Todo el de ley**, y sigue a la ley si cambia: lo de §4.6 y §4.7. Es lo que reciben las filas que ya existían: la migración no cambia ningún precio |
| 0 % | Lo escrito es el precio de **todos**. La tercera y la cuarta edad reciben su descuento de ley **real** sobre él |
| Otro número (0 a < 100 %) | Lista = escrito ÷ (1 − ese número), hacia arriba. El resto del descuento de ley es real |
| Uno para toda la farmacia | Mauricio: «medicamento o material es el mismo descuento, así que en vez de dos solo uno». Es la misma categoría del Art. 30 (numeral 6). La pantalla muestra una sola fila, «Medicamentos y materiales», y «Cambiar» les escribe el mismo porcentaje a todas las filas de farmacia (`FijadorDeMargenObjetivo::cambiarLoQueCubreEnFarmacia`); el margen y los recargos de cada tipo no se tocan. Un tipo que todavía no tenía fila toma el del resto |
| Al cambiarlo | Se recalculan solos, en un solo trabajo de la cola, todos los productos de farmacia con un precio escrito (`ReajustadorDePrecios`), con el porqué: «CAMBIÓ LO QUE EL PRECIO CUBRE DEL DESCUENTO DE LEY (TODO EL DE LEY → 0 %)». Si rige más adelante, lo aplica `precios:seguir-el-descuento` ese día |
| Lo que quedó para mañana | Un producto ya cobrado hoy recibe el precio nuevo mañana. Si el porcentaje vuelve a cambiar el mismo día, lo que un ajuste dejó programado —y nadie usó— se recalcula: si ya no corresponde se descarta y el precio de hoy sigue. Lo que programó una persona no se toca |
| Descuento del hospital en farmacia | Se achica en la misma proporción: tope × (lo que cubre ÷ descuento de ley más alto). Cubre todo → 30 % / +10 % / 0; cubre 20 % → 15 % / +5 % / 0; cubre 0 % → sin descuento del hospital en farmacia. Lo que la ley no le dio a un adulto mayor (pagador sin Art. 30) se le sigue sumando entero. Servicios y cafetería no cambian |
| Aviso de la ficha | «Paga menos que el mínimo» solo si el precio cubre todo el de ley: con un número fijo, que la cuarta edad pague menos que lo escrito es lo decidido |
| En pantalla | El campo del alta y de «Cambiar el precio» se llama **Precio**. La frase que explica el número vive en `App\Support\LoQueCubreElPrecio` |

**Golden tests** (`tests/Feature/Catalogo/DescuentoDentroDelPrecioTest.php`), JERINGA 5CC de la hoja: L 8.00 la unidad, L 297.00 la caja de 100; medicamentos y material 25 % / 40 %:

| Cubre | Suelta | Tercera | Cuarta | Caja | Tercera | Cuarta |
|---|---:|---:|---:|---:|---:|---:|
| Todo el de ley | L 13.50 | — | L 8.10 | L 495.00 | — | L 297.00 |
| 20 % | L 10.00 | L 7.50 | L 6.00 | L 372.00 | L 279.00 | L 223.20 |
| 0 % | L 8.00 | L 6.00 | L 4.80 | L 297.00 | L 222.75 | L 178.20 |

### 4.9 El precio de cada forma se cambia en la ficha — DECIDIDO Y CONSTRUIDO (2-dic-2026)

> **Mauricio:** «ahí donde dice UNIDAD debería colocarse el precio a cada presentación, y abajo en Precios que siga estando igual; solo que de acá se cambie el precio a cada presentación, así más fácil».

| Decisión | Resolución |
|---|---|
| Dónde | «Formas de venta y precios», en el alta y en la ficha: **una sola tabla a todo el ancho**. La primera fila es la unidad suelta (la de «Se dispensa en», no se quita) y después cada envase; cada una con su **Precio** escrito y lo que paga la 3.ª y la 4.ª edad, en vivo. Debajo, una línea: de dónde sale el precio o qué falta para calcularlo |
| Al cambiar uno | Debajo del campo dice «Antes: L …» y aparece **Por qué cambia el precio** (obligatorio). Se guarda con la ficha, por la misma puerta que «Cambiar el precio» (`CambiadorDePrecioDesdeLaFicha` → `FijadorDePreciosPorForma`) |
| Desde cuándo | Hoy. Si con el precio que empezó hoy ya se cobró, mañana (lo dice el aviso). Lo que un ajuste automático dejó programado y nadie usó se descarta |
| En qué sede | Donde se cobra: si la sede de quien edita tiene su propio precio de lista, en esa sede; si no, el de todas |
| Sin precio | En la ficha el precio no es obligatorio: un kit de laboratorio, que no se vende, se sigue guardando. En el alta sí |
| «Cambiar el precio» | Sigue en «Precios», para elegir la fecha o los recargos |

### 4.10 Formas sin proporción medida: un producto con un número acordado — DECIDIDO (2-dic-2026)

> **Mauricio:** «del rollo se saca bolita que cuesta un lempira, pero no hay manera de medir cuántas bolitas salen de un rollo». Y después, al verlos separados: «ambas son algodón, solo que tiene dos presentaciones, rollo y bolita».

Un envase tiene que decir cuántas unidades trae: es lo que deja llevar el kardex y sacar un blíster de una caja (§3.1.1). Cuando nadie lo midió, el número **se acuerda** y el producto sigue siendo uno: se despacha la unidad, cada envase trae lo que vale en unidades, el más grande es el principal y **cada forma lleva su precio escrito** (las más chicas que la principal admiten su propio mínimo). Primero se separaron en productos distintos; Mauricio los quiso juntos el mismo día.

| Renglón de la hoja | Producto | Se despacha en | Envases | Precio escrito |
|---|---|---|---|---|
| ALGODON EN ROLLO | ALGODON | UNIDAD (la bolita), L 1.00 | ROLLO X 286 ★ | L 286.00 |
| GASA HOSPITALARIA | GASA HOSPITALARIA | UNIDAD, L 4.50 | PAQUETE X 10 | L 45.00 |
| | | | ROLLO X 289 ★ | L 1,298.00 |

- **El número no es una medida.** Vender un rollo descuenta 286 bolitas; si al contar no cuadra, el conteo físico ajusta, y cuando se sepa cuántas salen de verdad se cambia en la ficha (un envase ya usado se reemplaza, §9.M21).
- **La gasa es X 289 y no X 288**: con 288 la unidad del rollo saldría a L 4.507, más que la suelta (L 4.50), y la suelta no admite rebaja sobre la principal (`PreciosDesdeLosMinimos::recargos()` deja el recargo en cero y la suelta saldría a L 4.507 y no a lo escrito). Con 289 sale a L 4.491 y cada forma queda en su precio.

Los 301 renglones de la hoja son 301 productos. `catalogo:insumos` lo hace con `SIN_PROPORCION`; si la hoja trae una forma de más o le falta una, ese renglón no entra.

### 4.11 Con 0 % el precio es el escrito, al centavo — DECIDIDO Y CONSTRUIDO (3-dic-2026)

> **Mauricio:** «precio exacto», al ver que la pestaña de medicamentos subía 70 de sus 88 precios (AERO OM 40MG L 13.93 → L 14.00, su caja L 3,482.42 → L 3,483).

Los escalones de `RedondeoDePrecio` (L 0.05 / L 0.50 / L 1) son para una lista **calculada** —el mínimo dividido por lo que el precio cubre del descuento de ley— que sale con fracciones. Con **0 %** en «Márgenes y recargos» no hay nada que calcular: lo que escribió el hospital es el precio de todos, y subirlo era cobrar de más. `RedondeoDePrecio::listaDesde()` decide: con divisor 1, la lista es el mínimo llevado al centavo; con cualquier otro porcentaje, dividido y por escalones como antes.

Los insumos ya cargados con centavos (aguja de anestesia L 269.50 → L 270) se corrigen con `precios:seguir-el-descuento --siempre --porque=…`: el reajuste recalcula desde el mínimo guardado y reescribe solo lo que cambia (§4.7).

### 4.12 La pestaña de medicamentos — CARGADA CON `catalogo:medicamentos` (3-dic-2026)

La pestaña «Productos» de la hoja se carga igual que la de insumos: los dos comandos comparten `CargaDeLaListaDeFarmacia` y cada uno dice su tipo, su copia de la hoja (`database/data/`) y lo que la hoja trae mal. Tipo MEDICAMENTO, ISV exento (Art. 15 b).

- **FENTANILO 0.05MG/ML son dos productos.** Mauricio: «el frasco trae 10 ml y el ml se vende a 106.70, y la ampolla trae 10 ml y cuesta 1980, pero solo se vende completa». Dos envases del mismo tamaño con precios distintos no caben en un producto (el precio de cada envase sale del de la unidad). Queda `FENTANILO 0.05MG/ML` —se despacha el ML, con FRASCO X 10— y `FENTANILO 0.05MG/ML AMPOLLA 10ML`, que se despacha entera a L 1,980 (`separados()`).
- **Ningún controlado todavía** (Mauricio: «normales por ahora»). Fentanilo, midazolam, clonazepam y tramadol lo son ante ARSA; marcados, no podrían ir en stock infinito y no se cobrarían hasta recibir su existencia. Se marcan cuando exista el libro de controlados.
- **Nombres corregidos:** ATORVASTATINA, ASPIRINA 100MG, ACIDO TRANEXAMICO 100MG/ML AMP, ONDANSETRON (8 y 4 MG), ENGERIX-B 10 PEDIATRICA, SENOSIAIN PEDIATRICO.

- **«Productos 2» va en el mismo archivo** (3-dic-2026, después de cargar la primera): lo que ya está con ese nombre no se toca, así que el mismo comando crea solo lo nuevo. Se corrigen HIOSCINA 20MG/ML, CLORHIDRATO (labetalol y amiodarona) y PULMICORT.
- **La AMIKACINA se aparta** (`apartados()`): trae exactamente los números del AERO OM 40MG —L 13.93 el ML y CAJA X 250 a L 3,482.42—, un renglón copiado. Mauricio: «la AMIKACINA no la registramos». La AMIKACINA 500MG en ampolla sí entra.

Los 89 + 87 renglones son 176 productos.

## 5. Convenios y seguros

**Confirmado por Mauricio:** los seguros y el Hospital Militar tienen **precios propios e independientes** para habitación, camilla, servicios del hospital, laboratorio y radiografía. No son un porcentaje sobre el precio normal.

Eso es exactamente el tarifario por convenio del **ADR-0003**, sin excepciones: `precio(item, convenio, fecha_servicio, sede)`.

- **Particular es un convenio más** (`CONTADO`). Su tarifario es el que alimenta la Ruta A.
- **Hospital Militar e IHSS son convenios**, con su propia mecánica de reclamo.
- **Copago, deducible y coaseguro** viven en el convenio, no en el ítem.

### 5.1 Pregunta abierta que quedó sin responder

**¿El descuento legal de tercera edad aplica cuando paga un seguro, y sobre qué base?** Sigue siendo la pregunta más cara que queda abierta: cambia el orden de operaciones del motor de facturación completo.

Lo que se pudo verificar el 18-ago-2026:

- **El Artículo 30 no menciona seguros, aseguradoras ni pólizas.** El silencio no es permiso para no aplicarlo: la obligación está redactada sobre el prestador del servicio, no sobre quién paga.
- **La regla de "no acumulable" que sí existe está en la Sección II** (servicios básicos), que es otra sección y otro decreto. Extenderla a salud por analogía es una interpretación, no una lectura.

Por eso el diseño soporta las tres variantes **sin migración**, con un campo por convenio (`base_del_descuento_legal`: sobre el total · sobre la porción del paciente · no aplica) y sin valor por defecto silencioso: mientras no haya respuesta jurídica, el convenio se configura explícitamente y el cargo guarda cuál se usó.

Va como pregunta **#16** en `dominio.md`.

### 5.2 Decisión del hospital (9-oct-2026)

| Pagador | Base del descuento de 3.ª y 4.ª edad | Ejemplo: L 10,000 de servicio hospitalario, paciente de 68 años (25 %) |
|---|---|---|
| Particular (`CONTADO`) | Sobre lo que paga el paciente — que es el total | Descuento 2,500 → paga 7,500 |
| **Hospital Militar** | **Sobre el total facturado** | Descuento 2,500 → total 7,500 → el Militar paga lo aprobado (6,000) y el paciente el resto (1,500) |
| ~~**Aseguradoras privadas** (PALIG y las que se agreguen)~~ | ~~**No aplica**~~ | ~~Sin descuento de ley → total 10,000, repartido según la cobertura~~ — **corregido el 6-nov-2026, ver §5.3** |

- **"Sobre el total" es línea por línea**, cada una con el porcentaje del Art. 30 de su categoría (laboratorio 30 %, medicamento 25 %, hospitalario 25 % en la tercera edad). La suma es el descuento sobre la factura. Nunca un porcentaje parejo sobre el total: eso regalaría descuento en lo que la ley rebaja menos.
- **Se configura por convenio** en Seguros y convenios → «¿Este pagador acepta el descuento de tercera y cuarta edad?». Una aseguradora nueva declara la suya al darse de alta; no hay default.
- **El adulto mayor no queda peor que el joven del mismo seguro.** Con un pagador que no aplica el Art. 30, el tope del descuento del hospital suma lo que la ley no le dio: en medicamentos, la tercera edad puede llegar a **35 %** y la cuarta a **40 %**, contra **30 %** de un joven. Es descuento del hospital —con motivo escrito—, no se aplica solo. Ver `PoliticaDeDescuentoComercial::topeParaLaLinea()`.
- **Con seguro, la factura sale siempre con el RTN del convenio** (10-oct-2026), no con el documento del paciente. Si el convenio no tiene RTN cargado, la factura **no se emite** hasta cargarlo en Seguros y convenios. Ver `EmisorDeFactura::conElRtnDelPagador()`.
- ⚠️ **Riesgo que se asume a sabiendas:** lo de §5.1 sigue en pie —el Art. 30 obliga al prestador, no al pagador—. El adulto mayor asegurado paga su coaseguro sin descuento de ley. La defensa ante un reclamo al 115 es el fundamento escrito en el convenio, con fecha y autor. La consulta al contador del 9-sep-2026 sigue sin respuesta.

### 5.3 Corrección (6-nov-2026): PALIG también descuenta sobre el total

Mauricio: *«si es de tercera o cuarta edad se le dan siempre los descuentos; por ley deben dárselos. Sería raro que un paciente de la tercera edad tenga seguro con PALIG, pero puede pasar.»*

- **PALIG pasa a «Sí, sobre el total de la factura»**, igual que el Militar. Lo del 9-oct partía de que casi no aseguran a esa población, pero dejaba sin el descuento de ley justo al adulto mayor que sí estaba asegurado.
- Con la cobertura de PALIG vacía («se decide al facturar»), «sobre el total» y «sobre lo que paga el paciente» dan lo mismo. Se separan si un día se carga un porcentaje fijo: con «sobre el total», el adulto mayor recibe el descuento sobre la cuenta entera y PALIG cubre su parte de lo que queda.
- **«No lo acepta» queda como opción, pero ningún convenio la lleva.** Su texto en pantalla ahora advierte que el Art. 30 obliga al hospital y pide respaldo escrito para elegirla.
- El riesgo que §5.2 asumía para las aseguradoras privadas deja de existir para PALIG.

---

## 6. Estructura operativa mencionada

Anotado para el bloque 1 (Cimientos), pendiente de detallar:

- **Almacenes distintos con reglas distintas:** farmacia de venta, **farmacia de consumo interno**, dispensario, laboratorio, rayos X. El consumo interno no factura al paciente igual — sale como gasto del servicio (`politica_cargo` del ADR-0003).
- **Turnos A / B / C, extensibles.** Afectan cierre de caja, responsabilidad sobre el inventario y autorización (§9.L5: rol + relación + sede + turno).
- **Caja con varios usuarios** y cierre por turno.
- **Roles mencionados:** administrador, director general, cajera, laboratorio, rayos X, farmacia, médico.
- **Planilla** (fijos, horas extra) — ⚠️ **fuera del alcance de v1** según §1.3. Si entra, se cotiza aparte.
- **Catálogo de honorarios médicos** y su reparto con el médico.
- **Expediente de emergencias** y **registro de cirugía**.

---

## 7. Qué falta para poder codificar

| # | Falta | Bloquea | Estado |
|---|---|---|---|
| 1 | Confirmar los porcentajes de descuento (§4.4). Definen el precio de lista de todo el catálogo (§4.5) | Motor de precios | ✅ **Verificado 18-ago-2026** contra el Art. 30 del Decreto 199-2006. Queda la revisión de un abogado sobre la consolidación completa |
| 2 | Definir el **margen objetivo por categoría** de producto — 120 % es el de medicamentos | Carga inicial | Abierto |
| 3 | ¿El descuento legal aplica con seguro? (§5.1) | Facturación | **Decidido por el hospital 9-oct-2026** (§5.2): aseguradoras no aplica, Militar sobre el total. Sigue pendiente el criterio jurídico |
| 4 | ISV en compras exentas → costo (pendiente #4 de `dominio.md`) | Costeo | Abierto — contador |
| 5 | Tarifarios reales de las aseguradoras (pendiente #10 de `dominio.md`) | Carga inicial | Abierto |
| 6 | Confirmar §2.6: costo por producto, no por lote | Kardex | Abierto |
| 7 | Reparto del honorario médico: ¿qué porcentaje y sobre qué base? | Honorarios | Abierto |

**Nada de esto bloquea la ESTRUCTURA del bloque 3.** Los porcentajes, los márgenes y la base del descuento son filas de configuración con vigencia; el esquema se construye ahora y los valores se corrigen sin desplegar.

---

## 8. Fuentes de la verificación legal (18-ago-2026)

- **Ley Integral de Protección al Adulto Mayor y Jubilados, Decreto 199-2006** — texto de la ley publicado por la Biblioteca Virtual en Salud de Honduras: `https://www.bvs.hn/Honduras/salud/ley.integral.de.proteccion.al.adulto.mayor.y.jubilados.pdf`
- **Decreto 45-2025**, La Gaceta No. 37,047 del 19-ene-2026 — ficha oficial en el portal del SAR, cuyo título delimita el alcance de la reforma al Artículo 31 y la Sección II: `https://www.sar.gob.hn/`
- Cobertura de prensa del 23-ene-2026 usada solo para contrastar, **no como fuente**: El País HN, Televicentro, Contexto HN, El Heraldo.
