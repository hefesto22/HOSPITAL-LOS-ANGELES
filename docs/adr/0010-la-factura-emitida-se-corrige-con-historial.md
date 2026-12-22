# ADR-0010 — La factura emitida se corrige, con historial y con límites fiscales

**Estado:** Aceptado para local y pruebas · 🚧 **en producción nace apagado hasta que el contador lo confirme**
**Fecha:** 2026-12-21
**Decididores:** Mauricio Cruz (Inversiones Olympo)
**Cambia parte de:** ADR-0004 (la factura emitida deja de ser intocable; el expediente, el kardex y los cargos siguen igual)

## Contexto

En el mostrador se equivocan seguido, y las facturas de seguro no se entregan hasta fin de mes, cuando se le mandan al seguro. Anular y emitir otra por cada corrección gasta números y no tiene sentido para el hospital si nadie recibió el papel.

El trigger `sihla_factura_inmutable()` rechazaba todo cambio en el cliente y en los montos. Además, `factura_lineas` no tenía ninguna protección: los renglones se podían cambiar con un `UPDATE` sin que quedara rastro.

## Decisión

**Una factura emitida se puede corregir con su mismo número mientras no se haya entregado, no se haya anulado y su mes no se haya declarado.** Cada corrección deja una fila en `factura_ediciones` con quién, cuándo, por qué, y la factura entera antes y después.

**Se corrigen los cargos, no los renglones.** El cargo se anula con su reversa y se asienta el corregido (ADR-0004), y la factura se vuelve a armar desde ahí. Así coinciden la factura, el saldo del paciente, la existencia y el honorario del médico.

**Lo fiscal vive aparte**, en `RestriccionFiscalDeFactura`. `EditorDeFactura` no decide qué se puede tocar.

| Qué se quiere cambiar | Procedimiento |
|---|---|
| Cliente, RTN, renglones, cantidades, precios, descuentos, impuesto, lo que pone el seguro | **Editar factura** |
| Lo mismo, y el papel ya se entregó | Nota de crédito o de débito |
| Lo mismo, y el mes ya se declaró | Nota y, si cambia lo declarado, rectificativa |
| Número, CAI, fecha, paciente | Anular y emitir otra |
| El seguro que paga (el convenio) | Anular y emitir otra: cambian todos los precios |
| Una cirugía presupuestada | Anular, corregir el presupuesto y emitir |

⚠️ El sistema todavía no emite notas de crédito ni de débito.

## 🔴 Lo que falta confirmar

El **Art. 41 del Acuerdo 481-2017** dice que el documento emitido con errores se anula con la leyenda «ANULADA», y no distingue si ya se entregó. El **Art. 38** no admite enmiendas, y el **Art. 63** permite cancelar autorizaciones por alteraciones en los documentos o en el sistema.

Leído así, corregir en su lugar una factura con CAI no está previsto. Por eso `sihla.facturacion.editar_emitidas` es falso cuando `APP_ENV=production`, y se enciende con `SIHLA_EDITAR_FACTURAS=true`.

**Pregunta para el contador:** *¿podemos corregir, con su mismo número y fecha, una factura con CAI que no se le ha entregado a nadie y cuyo mes no se ha declarado, si el sistema guarda qué decía antes, quién la cambió y por qué?*

Además, el **Acuerdo 739-2026** (diciembre de 2026) reforma el régimen y trae la factura electrónica, que se anula avisando al SAR. Cuando el SAR fije la fecha para el hospital, esta decisión se revisa: una factura transmitida no se podrá corregir en su lugar.

## Consecuencias

- La base rechaza cualquier cambio de cliente, montos o renglones sin su fila de historial, venga de donde venga.
- El historial no se modifica ni se borra.
- Permiso propio, `Editar:Factura`. Hoy lo tienen dirección y super admin; `Update:Factura` sigue siendo anular, y caja lo conserva.
- Si la corrección le deja saldo al paciente, no se guarda hasta cobrarlo. Si le sobra, avisa cuánto devolver.
- Lo facturado de un turno ya cerrado se calcula por la fecha de emisión: si se corrige una factura de ese turno, su reporte reimpreso trae el total nuevo. El arqueo del efectivo no cambia.

## Cómo se verifica

`tests/Feature/Facturacion/EditarFacturaTest.php`. En cada revisión: nadie escribe `sihla.edicion_factura` fuera de `EditorDeFactura`.

## Referencias

- [Acuerdo 481-2017](https://www.rsm.global/honduras/sites/default/files/media/acuerdo-481-2017-facturacion.pdf), arts. 38, 41, 42 y 63
- ADR-0004, ADR-0007, ADR-0009
