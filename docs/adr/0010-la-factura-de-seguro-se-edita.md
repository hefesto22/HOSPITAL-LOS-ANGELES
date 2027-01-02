# ADR-0010 — La factura de seguro se edita sobre sí misma

**Estado:** Aceptado · ⏳ **temporal: hasta el 5 de enero de 2027, inclusive**
**Fecha:** 2026-12-22 (reemplaza la versión del 21, con borradores)
**Decididores:** Mauricio Cruz (Inversiones Olympo)
**Excepción a:** CLAUDE.md §8.6.4 y §9.H4 (la factura emitida no se edita)

## Contexto

La factura sale cuando el paciente se va, y el seguro la pide corregida después. Anularla y emitir otra le cambia el número y la fecha. La versión con borradores hacía eso mismo por detrás y no servía.

Mauricio, 22-dic-2026: «se edita esa factura sin cambiar CAI ni número de factura ni fecha, solo se editan los datos de la factura»; «esto solo aplica a seguros».

## Decisión

**Se edita la misma factura.** Se abre, se cambia y se guarda. No se anula, no sale otra y no se consume un correlativo.

| No cambia nunca | Se puede cambiar |
|---|---|
| Número, correlativo, CAI, rango y fecha límite | Cliente y nota |
| Fecha de emisión, de operación y vencimiento | Renglones: cantidad, precio, quitar y agregar |
| Paciente, póliza y convenio | Descuentos de farmacia, servicios y honorarios |
| | Cuánto pone el seguro, hasta el total: el resto es copago del paciente |

**Solo las que paga un seguro** (`Factura::esDeSeguro()`), vivas y de un mes sin declarar. Las de contado y las de reembolso se siguen anulando.

Se corrigen los **cargos**, no los renglones: los que cambian se anulan con su reversa y se asientan de nuevo, así que la existencia, los honorarios, la cuenta y el papel dicen lo mismo. Va todo en una transacción (`EditorDeFactura`).

## Lo que queda guardado

Antes de cada cambio se copia cómo estaba la factura, en `factura_copias`. Es interna: ninguna pantalla la muestra y no se le pide un motivo a nadie. El Art. 53 del Acuerdo 481-2017 le exige a un sistema de facturación conservar la información histórica, y Mauricio pidió no eliminar lo que la ley obligue a guardar.

La base ayuda a cuidarlo: el cliente, los montos y los renglones solo cambian si existe esa copia. Un `UPDATE` suelto sigue rebotando.

## ⚠️ El riesgo, dicho

El Art. 41 del mismo acuerdo manda **anular** el documento emitido con errores, y el Art. 38 quiere la copia igual al original. Si el seguro ya recibió la factura, su papel dice otra cosa que el sistema con el mismo número. Se le explicó a Mauricio y decidió seguir, por un plazo corto y solo con seguros.

## El plazo

Vive en `sihla.facturacion.edicion_hasta` y lo pregunta `PlazoDeEdicion`, en hora de Honduras. Lo usa la policy (el lápiz) y lo exige `EditorDeFactura` en cada operación.

Era hasta el 31 de diciembre de 2026. El 1 de enero de 2027 Mauricio lo corrió al **5 de enero, inclusive**, porque en diciembre no alcanzaron a corregirlas todas. Editada en enero, la factura sigue siendo de diciembre en los reportes: el del mes y el de honorarios van por la fecha de la factura, y el de consumo por la del cargo, que no cambia.

## Para quitarlo del todo

`ModalDeFactura` y su vista, `EditorDeFactura`, `FormularioDeCorreccion`, `PlazoDeEdicion`, la acción `editar` de `FacturasTable`, `FacturaPolicy::editar()`, `EmisorDeFactura::reescribir()`, el permiso `Editar:Factura`, el rol `editor_facturas` con su usuario (`EditorDeFacturasSeeder`) y `QuienEditaFacturas`, y una migración que vuelva a cerrar los triggers. `factura_copias` se queda.

## Referencias

- [Acuerdo 481-2017](https://www.rsm.global/honduras/sites/default/files/media/acuerdo-481-2017-facturacion.pdf), arts. 38, 41, 53 y 63
- ADR-0004, ADR-0007, ADR-0009
