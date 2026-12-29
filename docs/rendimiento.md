# Rendimiento de consultas (etapa 05.4)

Decisiones de rendimiento que conviene conocer antes de tocar reportes, el
layout, la exportación o el registro de pedidos. Ninguna usa caché persistente:
stock, precios, permisos y saldos se siguen consultando en cada operación.

## Arranque

`AppServiceProvider` no consulta ni modifica el esquema. La columna
`mesas.es_admin` la crea la migración `2026_07_28_064040`. No vuelva a añadir
comprobaciones de `information_schema` ni `ALTER TABLE` en el arranque: se
ejecutarían en cada petición.

## Layout y datos bajo demanda

- El menú de productos (`pedido.partials.modal-menu`) solo se incluye si la
  vista recibe `$menuProductos`. Hoy lo prepara únicamente la ruta del pedido,
  junto con `$preciosMenu` (`PreciosPromocionales::resolver`).
- Las mesas libres de «Nueva orden» se piden a
  `GET /admin/nueva-orden/mesas` (`admin.nueva_orden.mesas`, permiso
  `pedidos.gestionar`) al abrir el modal. La respuesta es
  `Cache-Control: no-store, private` y aplica las mismas reglas de mesas
  administrativas y de caja cerrada.
- Si una pantalla nueva necesita el menú, pásele `menuProductos` y
  `preciosMenu` desde su ruta; no lo cargue en el layout.

## Reportes (`App\Support\Reportes\ReporteVentas`)

- **Un objeto por petición.** `resumen()`, `productos()` e
  `inconsistencias()` se calculan una vez por objeto y los reutilizan
  `descuentos()`, `categorias()` y `calidadDatos()`. Los filtros del objeto
  son inmutables. No guarde el objeto entre peticiones.
- **`ventas()`** devuelve el total vendido con una sola consulta (dashboard).
- **Filtro de fecha.** La fecha de referencia es
  `FECHA_SQL = COALESCE(pagada_at, created_at, CAST(fecha AS DATETIME))`.
  `filtrarPorFecha()` la reescribe en tres casos excluyentes que usan el índice
  `facturas_reporte_fecha_index (pagada_at, created_at, fecha, tipo)`:
  1. `pagada_at` en el rango;
  2. `pagada_at` nulo y `created_at` en el rango;
  3. ambos nulos y `CAST(fecha AS DATETIME)` en el rango.

  Las facturas históricas sin fecha de cobro o sin hora siguen entrando por
  los casos 2 y 3. Una factura sin ninguna de las tres fechas no entra en
  ningún periodo, igual que antes.
- **Rangos extremos.** Si algún límite queda fuera de
  `1970-01-03 00:00:00` a `2038-01-17 00:00:00` (rango seguro de TIMESTAMP),
  se usa la expresión original `FECHA_SQL BETWEEN`. Con constantes fuera de ese
  rango MySQL descartaba filas al usar el índice.
- **Turnos.** El filtro por turno usa `facturas.apertura_caja_id`, no fechas, de
  modo que los turnos que cruzan la medianoche incluyen todas sus facturas.
- **No use un índice funcional sobre `FECHA_SQL`.** `created_at` es
  TIMESTAMP y su conversión depende de la zona horaria de la sesión; el índice
  podría devolver facturas distintas de la expresión. El filtro actual supone
  zonas sin horario de verano (Bogotá y UTC).
- **Orden de columnas del índice.** `tipo` va al final: con `tipo` primero,
  MySQL lo elegía para los pedidos pendientes de cocina y esa consulta
  empeoraba.
- **Desempates fijos.** Productos (por `producto_id`), descuentos y personal
  tienen un orden secundario determinista. Las inconsistencias se ordenan por
  `facturas.id`.
- `facturasPorId()` e `inconsistenciasDe()` trabajan sobre ids ya filtrados:
  no reaplican el filtro de periodo.

## Exportación CSV (`/admin/reportes/exportar`)

- Obtiene la lista ordenada de ids (`FECHA_SQL`, id) y procesa lotes de 1.000
  facturas buscadas por clave primaria. Memoria de un año de 40.000 facturas:
  unos 30 MB (antes 152 MB).
- Todo se lee en **una transacción `REPEATABLE READ`**: una venta, un cobro o
  un cambio de importe simultáneo no aparece a medias ni duplica u omite filas
  entre lotes. El archivo refleja el momento en que empezó la descarga.
- La transacción se confirma al terminar y se revierte en `finally` si algo
  falla (es solo de lectura). Si el cliente corta la descarga o la conexión a
  MySQL se pierde, MySQL la cierra al terminar la petición.
- Mientras se descarga, la transacción no toma bloqueos; solo retiene el
  historial de deshacer de InnoDB (unos 4 s para un año).
- Si la exportación falla a mitad del envío, el archivo queda incompleto
  (antes el error ocurría antes de enviar nada).

## Registro de pedidos

`PedidoPos::itemPendienteAcumulable` mantiene la misma consulta `FOR UPDATE`
sobre las líneas candidatas. Después lee en lote, con dos consultas, si cada
candidata tiene bebidas de petaco y su último estado de preparación
(`estadosPreparacion()`). No cambie el orden ni el alcance de ese bloqueo.

`EdicionPetaco::versionCargada()` calcula la versión con la relación ya
cargada (vista del pedido). Al guardar se sigue validando con `version()`
desde la base.

## Pendientes conocidos

- Pedidos pendientes con `LOWER(TRIM(COALESCE(estatus,''))) NOT IN (...)`:
  MySQL no usa un índice funcional con `NOT IN`. La ganancia con el volumen
  actual es menor de 2 ms.
- `Consecutivos`: el máximo histórico tarda unos 35 ms con 40.000 facturas.
  Si el volumen supera unas 200.000, evaluar una marca incremental por id.
- Promociones vigentes consultadas dos veces en Pedido y Descuentos (1–2 ms).
