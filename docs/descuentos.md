# Descuentos y promociones (etapa 05.3.1)

Descuentos porcentuales programados por día sobre el catálogo real
(`productos` y `productos.categoria`). No hay catálogo paralelo ni productos
duplicados. El servidor calcula siempre el precio definitivo.

## Permisos

| Acción | Admin | Cocina | Mesero |
|---|---|---|---|
| Ver, crear, editar, activar, desactivar o archivar promociones (`descuentos.administrar`) | Sí | No | No |
| Vista previa de precios de una promoción | Sí | No | No |
| Consultar precios vigentes de hoy (`productos.consultar`) | Sí | Sí | Sí |
| Consultar precios de otra fecha | Sí | No | No |

Las rutas web (`/admin/descuentos...`) y API (`/api/descuentos...`,
`/api/precios-vigentes`) están protegidas por la matriz `App\Support\Permisos`.
La protección no depende de que se oculten los botones.

## Modalidades y vigencia

- **Zona horaria.** La fecha y el día se determinan en **America/Bogota**. Una
  promoción vale el día calendario completo, de 00:00:00 a 23:59:59, de cada
  día que incluye.
- **Semanal recurrente.** Uno o varios días de lunes a domingo (ISO: 1 =
  lunes, 7 = domingo). Se repite todas las semanas.
- **Fechas específicas.** Una o varias fechas exactas (día, mes y año). No se
  repiten en años posteriores.
- **Mensual recurrente.** Uno o varios números de día del 1 al 31, cada mes. Si
  el mes no tiene ese día (31 de abril, 29 de febrero en un año no bisiesto),
  ese mes no aplica. No se traslada a otro día.
- **Estado.** Solo aplican las promociones **activas y no archivadas**. Una
  promoción desactivada o archivada no se aplica a unidades nuevas. Lo ya
  registrado no cambia.
- **Varias promociones el mismo día.** Se permiten, con modalidades distintas y
  vigencias simultáneas.

## Alcance y coincidencias

- **Alcance.** Todos los productos, uno o varios productos, o una o varias
  categorías.
- **Categorías.** Se comparan sin distinguir mayúsculas ni espacios extremos.
  Un producto nuevo (o que cambia de categoría) participa automáticamente en
  las promociones de su categoría.
- **Coincidencias.** Si varias promociones aplican al mismo producto, se usa
  **solo la de mayor porcentaje**, sin acumular. A igual porcentaje gana la más
  antigua (menor id).

## Criterio de redondeo (único en todos los módulos)

Todo se calcula con enteros: centavos para el dinero y centésimas de punto para
el porcentaje (5,25 % = 525). No se usa `float`.

1. **Descuento unitario.** Precio original × porcentaje / 100, **truncado al
   peso entero** (hacia abajo).
   - 30.000 × 5 % = 1.500
   - 12.345 × 7,5 % = 925,875 → 925
2. **Precio final unitario.** Precio original − descuento unitario.
3. **Subtotal de línea.** Precio final unitario × cantidad. El redondeo se hace
   por unidad, nunca sobre el total.

Por el truncado, el descuento nunca supera el porcentaje configurado y el
precio final nunca llega a 0. No hay productos gratuitos.

- $1 × 99,99 % = 0,9999 → sin descuento.
- $100 × 99,99 % → queda $1.

Si el truncado deja el descuento en 0, la línea se registra sin promoción.

**Porcentaje válido.** Número mayor que 0 y menor que 100, con máximo dos
decimales (0.01 a 99.99). Se rechazan 0, 100, negativos, más de dos decimales,
comas, notación científica y texto.

## Integración con ventas

El servicio central es `App\Support\Descuentos\PreciosPromocionales`. Resuelve
el precio original, la promoción aplicable, el porcentaje, el descuento
unitario y el precio final. Lo usan:

- los pedidos de mesa (`PedidoPos::agregar`);
- las unidades nuevas (`PedidoPos::aumentar`);
- los petacos;
- la venta directa de Caja POS;
- las pantallas de menú, caja, pedido y cobro;
- la API;
- la vista previa.

**Precio que nunca cambia.** `productos.precio` no se modifica nunca.

**Instantánea de cada línea.** Cada línea de `productosxfactura` guarda una
instantánea comercial en el momento de registrar la unidad:

- `precio_unitario`: precio final efectivo; el total y el cobro lo usan como
  siempre;
- `precio_original`;
- `promocion_id`;
- `promocion_nombre`;
- `descuento_porcentaje`;
- `descuento_unitario`.

La instantánea se conserva aunque la promoción se edite o se archive. Las
promociones nunca se eliminan: la clave foránea es RESTRICT.

**Unidades nuevas.**

- Usan el precio comercial **vigente** y nunca cambian el precio de las ya
  registradas.
- Una línea pendiente solo acumula unidades con la **misma** información
  comercial: precio original, promoción, porcentaje y precio final. Con otra
  promoción, aunque coincida el precio final, se crea una línea pendiente
  independiente.
- Las líneas en preparación o entregadas nunca reciben unidades nuevas (regla
  de la etapa 05.3).
- La pantalla del pedido informa el precio de las unidades adicionales antes de
  confirmar.

**Cobro.** No se recalculan promociones al cobrar pedidos existentes: se cobra
lo registrado.

**Petacos.** Reciben solo el descuento del producto principal (el petaco). Sus
bebidas no tienen precio propio ni descuento adicional. Las cantidades y los
factores de inventario no cambian.

**Exclusiones.**

- Las mesas administrativas siguen a precio 0 sin promociones.
- Los alquileres, anticipos y abonos no se ven afectados.

## Operaciones desactualizadas

La pantalla puede enviar el precio que mostró. Solo sirve para detectar
cambios: el precio registrado lo calcula el servidor.

| Origen | Dato enviado |
|---|---|
| Menú de pedido | `precios_esperados[producto_id]` |
| Aumento de cantidad | `precio_esperado` |
| Caja POS | `items[].precio_esperado` |

Si el precio vigente ya no coincide, la operación se rechaza con
**409 `precio_cambiado`** sin registrar nada. Esto ocurre, por ejemplo, si
termina la promoción a medianoche o se desactiva mientras el cajero prepara la
venta.

En Caja POS también se compara el `total` enviado.

Un **reintento** con la misma clave de idempotencia de una venta ya confirmada
devuelve la operación original, aunque la promoción haya expirado.

## Concurrencia

- **Ventas.** Leen las promociones con **bloqueo compartido**, después del
  turno, la mesa, la factura y los productos.
- **Administración.** Editar, activar, desactivar o archivar bloquea la fila de
  la promoción (`FOR UPDATE`) antes de tocar sus días o alcances.
- **Resultado.** Cada unidad queda con la promoción anterior completa o con la
  nueva completa; nunca una mezcla.
- **Edición con versión.** El formulario envía `version`. Si otra persona la
  cambió, la edición se rechaza con 409 `promocion_cambiada`.

## Recibos y reportes

**Recibo y pantalla de cobro.** Muestran:

- el precio original tachado;
- el porcentaje y la promoción;
- el descuento por producto;
- el subtotal antes de descuentos;
- el total ahorrado;
- el total a pagar.

**Reportes.** Muestran:

- **Ventas netas.** Lo cobrado: la misma cifra de siempre, la de los cierres.
- **Total de descuentos.** Suma de `descuento_unitario` × `cantidad`.
- **Ventas brutas.** Netas + descuentos.
- **Promociones utilizadas.** Unidades, facturas y descuento de cada una.

**CSV.** Agrega al final las columnas «Subtotal antes de descuentos» y
«Descuentos».

**Qué no es un descuento.** No es una devolución de dinero, un método de pago ni
un movimiento de inventario. Los cierres de caja y los pagos no cambian.

## API

| Método | Ruta | Permiso |
|---|---|---|
| GET | `/api/descuentos` (configuración, vigentes del día, precios del día) | `descuentos.administrar` |
| POST | `/api/descuentos` | `descuentos.administrar` |
| PUT | `/api/descuentos/{id}` (requiere `version`) | `descuentos.administrar` |
| POST | `/api/descuentos/{id}/estado` (`activa`, `version`) | `descuentos.administrar` |
| POST | `/api/descuentos/{id}/archivar` (`version`) | `descuentos.administrar` |
| POST | `/api/descuentos/vista-previa` | `descuentos.administrar` |
| GET | `/api/precios-vigentes[?fecha=AAAA-MM-DD]` (fecha solo para admin) | `productos.consultar` |

**Campos de una promoción.**

- `nombre`;
- `modalidad` (`semanal` | `fechas` | `mensual`);
- `porcentaje`;
- `alcance` (`todos` | `productos` | `categorias`);
- `dias_semana[]`, `fechas[]` o `dias_mes[]`, según la modalidad;
- `productos[]` o `categorias[]`, según el alcance;
- `activa`.

## Fuera de alcance

Esta etapa no incluye:

- productos gratuitos;
- 2x1;
- cupones;
- descuentos manuales de factura;
- promociones por cantidad.
