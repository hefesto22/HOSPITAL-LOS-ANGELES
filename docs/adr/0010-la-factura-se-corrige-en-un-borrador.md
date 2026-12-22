# ADR-0010 — La factura se corrige en un borrador; la emitida no se edita

**Estado:** Aceptado · ⏳ **temporal: hasta el 31 de diciembre de 2026, inclusive**
**Fecha:** 2026-12-21
**Decididores:** Mauricio Cruz (Inversiones Olympo)
**Respeta:** ADR-0004 (la factura emitida, los cargos y el kardex no se editan)

## Contexto

En el mostrador se equivocan seguido. Anular, reabrir la cuenta, corregir y volver a facturar son muchos pasos.

La primera versión de esta decisión, del mismo día y nunca subida, dejaba corregir una factura emitida con su mismo número y guardaba un historial. Se descartó por dos razones: el hospital no quiere un historial de correcciones, y el **Art. 41 del Acuerdo 481-2017** manda anular el documento emitido con errores, no corregirlo.

## Decisión

**Se edita un borrador, que no tiene número ni CAI.** Se abre, se cambia y se guarda. Guardar pisa lo anterior: no queda quién, cuándo, por qué ni qué decía antes.

**La factura emitida no cambia.** Para corregirla se hace un borrador con sus datos. Al emitirlo, en una sola transacción, la anterior se anula y sale otra con el número que sigue y la fecha de hoy. Si algo falla, la anterior sigue viva.

| Registro | Qué pasa |
|---|---|
| Lo que decía un borrador antes de guardarlo otra vez | No se guarda |
| La factura emitida y sus renglones | Se conservan enteros, también anulada |
| Quién anuló, cuándo y por qué | Se conserva, como en cualquier anulación |
| Los cargos anulados y su reversa, y el kardex | Se conservan (ADR-0004) |

**El plazo** vive en `sihla.facturacion.borradores_hasta` y lo pregunta `PlazoDeBorradores`, en hora de Honduras. Lo usan las policies (botones, menú y URL) y lo exige `EmisorDeBorrador` en cada operación. Vencido, se corrige como antes: anular y facturar otra vez desde la cuenta.

## Límites

- Una factura declarada o anulada no da borrador.
- Si el papel ya se entregó, lo que corresponde es una nota de crédito o de débito. ⚠️ El sistema todavía no las emite; el modal lo advierte.
- El paciente, el convenio y una cirugía presupuestada no se cambian en el borrador.
- La factura nueva lleva la fecha en que se emite, no la de la anterior ni la del egreso. La original se conserva al lado: «Fecha original» y «Reemplaza a» en el papel, en la lista y en el modal, y es la misma aunque se corrija varias veces (Mauricio, 22-dic-2026). Se congela al emitir (`facturas.fecha_original`, `reemplaza_a`): las facturas de antes se imprimen como salieron.

## Consecuencias

- Permiso propio, `Editar:Factura` (dirección y super admin). Emitir pide además poder facturar y, si hay una anterior, poder anularla.
- El borrador no aparta nada: ni existencia ni número. Si la cuenta cambia después de guardarlo, no se emite hasta revisarlo.
- La base rechaza cualquier cambio en una factura emitida **y en sus renglones**, que antes no los cuidaba nadie.
- Al vencer el plazo pueden quedar borradores sin emitir en `factura_borradores`. No son documentos fiscales ni traban la cuenta.

## Dónde se edita

En un modal con la forma del de «Cuentas abiertas» (Mauricio, 21-dic-2026): cliente plegado, descuentos, buscador, renglones con − y +, totales. Lo abren el lápiz de Facturas, la lista de Borradores y el «⋯» de la cuenta, todos con `BorradorEnModal`. Adentro va `ModalDeBorrador`, un componente Livewire aparte: sumar uno no vuelve a mandar la página de atrás. Los descuentos son los tres de la cuenta —farmacia, servicios y honorarios—, con la misma sección y los mismos servicios (`AplicadorDeDescuentoDeFarmacia`, `AplicadorDeDescuentoDeLaCuenta`): el borrador arranca con los que la cuenta tenía. El impuesto lo trae el producto y la fecha es la del día en que se emite; ninguno de los dos se edita (Mauricio, 22-dic-2026). Los totales en pantalla salen de `EmisorDeBorrador::calcular()`, que hace el camino de emitir y lo deshace.

## Para quitarlo del todo, después del plazo

`FacturaBorradorResource` (con `BorradorEnModal`), `ModalDeBorrador` y su vista, `EmisorDeBorrador`, `FormularioDeCorreccion`, `PlazoDeBorradores`, `FacturaBorrador` y su policy, los botones en `FacturasTable`, `ListFacturas` y `CuentasAbiertas`, el permiso, y una migración que borre `factura_borradores`. Los triggers de `facturas` y `factura_lineas` se quedan.

## Referencias

- [Acuerdo 481-2017](https://www.rsm.global/honduras/sites/default/files/media/acuerdo-481-2017-facturacion.pdf), arts. 38, 41, 53 y 63
- ADR-0004, ADR-0007, ADR-0009
