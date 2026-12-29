# Rendimiento (etapa 05.4 y fase 06)

Decisiones de rendimiento que conviene conocer antes de tocar reportes, el
layout, la exportación, el registro de pedidos, los estilos, las imágenes o el
tiempo real. Ninguna usa caché persistente:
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

## Estilos: Tailwind compilado con Vite (fase 06)

Ninguna vista carga el CDN de Tailwind ni Google Fonts (lo comprueba
`RecursosLocalesTest`). Los estilos salen de `npm run build`:

- `resources/css/app.css`: pantallas con `layouts.admin` y el login.
- `resources/css/checkout.css`: el cobro, que no usa el layout. Solo analiza sus
  propias fuentes (`source(none)` + `@source`) y tiene radios más grandes.
- `resources/css/tema.css` (compartido): colores del tema y ajustes para que
  Tailwind v4 se vea como se veía el CDN (v3): paleta v3 en hex, `shadow`,
  `rounded`, `ring` por defecto, alturas de línea en rem, preflight de v3,
  `hover` también en pantallas táctiles, `space-*`/`divide-y` y el estado
  marcado de casillas de `@tailwindcss/forms`.

Al mantener los estilos:

- Una clase nueva de Tailwind funciona sin más tras `npm run build`. Si usa
  `space-x-N`/`space-y-N` con un valor que no está en `tema.css`, añádalo a
  la lista de ese bloque.
- Las reglas propias de una sola clase dentro de `<style>` en una vista van en
  `@layer components { ... }`, después del `@vite` del CSS. Fuera de una capa
  ganarían a todas las utilidades de Tailwind.
- **Botones principales:** clase `boton-principal` (`tema.css`): degradado
  dorado de `primary` a #b48f32 con texto `on-primary`, contraste mínimo 4,5:1 en
  todo el botón. Incluye `focus-visible` y `disabled`. Úsela en las acciones
  principales; las de eliminar o cancelar siguen con `bg-error` o con borde. La
  combinación prevista al principio (`from-primary to-primary-container` con
  `text-on-primary-container`) quedaba en 1,4–3:1 bajo el texto.
- Los demás degradados del layout admin (velo del dashboard, fondos de tarjetas)
  se ven sin color, como con el CDN: `app.css` lo conserva para `.layout-admin`.

## Fuentes e iconos (fase 06)

`resources/css/fuentes.css` declara Inter (OFL, `resources/fonts/inter`, por
subconjuntos de idioma) y Material Symbols Outlined (Apache 2.0) reducida a los
iconos usados (`resources/fonts/material-symbols`, 28 KB en lugar de 1,1 MB).

Para usar un icono nuevo:

1. Añada su nombre a `resources/fonts/material-symbols/iconos.txt` (orden
   alfabético). `RecursosLocalesTest` falla si una vista o script usa un icono
   que no está en la lista.
2. Regenere el subconjunto con la lista completa, separada por comas:
   `https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&icon_names=<lista>&display=block`.
   Descargue el `.woff2` que indica ese CSS y reemplace
   `material-symbols-outlined-subconjunto.woff2`.
3. Los iconos que se eligen en JavaScript (p. ej. `check_circle`, `error`,
   `warning`) no los detecta la prueba: añádalos a mano.

## Imágenes (fase 06)

- Estáticas: `public/img/optimizadas` tiene versiones al tamaño mostrado de
  `logo.png` e `icon.png`, el avatar y la imagen del dashboard. Los originales
  no se tocan: los usan el PDF del alquiler (`DocumentoAlquiler::logoDataUri`),
  la impresión de caja y el recibo POS.
- Fotos de productos (Cloudinary): use
  `App\Support\Imagenes\Cloudinary::url($url, $ancho)` y `::srcset()` en las
  vistas. Pide a Cloudinary una versión transformada al vuelo; la imagen
  almacenada no cambia. Las URLs que no son de Cloudinary se usan tal cual.
- Imágenes de modales y listas largas: `loading="lazy"`.

## Tiempo real (fase 06)

`resources/js/tiempo-real.js` (`window.TiempoReal`) es la única entrada al
canal privado «pedidos». Pusher y Echo (`echo.js`) solo se descargan en las
pantallas que llaman a `TiempoReal.suscribir()`: dashboard, mesas, pedido y
cocina.

- `suscribir(alEvento, { alReconectar })`: una suscripción por página; los
  eventos repetidos se descartan. `alReconectar` también se llama al conectar
  por primera vez y al volver con «Atrás».
- `crearActualizador(tarea)`: agrupa los eventos seguidos (300 ms) y nunca lanza
  dos peticiones a la vez. `crearOrden()` evita que una respuesta antigua pise
  una más reciente.
- Cada pantalla pide solo lo que cambia, con los mismos permisos que la página:
  `GET /admin/dashboard/mesas`, `GET /admin/mesas/secciones` y
  `GET /admin/mesas/{id}/pedido/secciones` (409 sin caja abierta). Agregar o
  modificar productos responde también solo con las secciones del pedido.
  Las vistas parciales son las mismas que incluye la página completa
  (`dashboard.partials.mesas`, `admin_mesas.partials.*`, `pedido.partials.*`);
  `ActualizacionParcialTest` comprueba que coinciden.
- Una pantalla nueva con tiempo real: incluya sus zonas en un parcial, sirva ese
  parcial desde una ruta con el mismo permiso y `Cache-Control: no-store`, y
  suscríbase en `DOMContentLoaded`.
- Si Pusher no está disponible, las operaciones siguen funcionando
  (`Notificar` captura el error). Cocina consulta cada 30 s mientras no hay
  conexión; las demás pantallas se ponen al día al reconectar.

## Despliegue (medido en local, pendiente de aplicar en la fase de infraestructura)

- **OPcache**: sin él cada petición tarda unos 270 ms más (de 2,5 a 4 veces).
  Comprobar que está activo en Railway.
- **Cachés de Laravel** (`config:cache`, `route:cache`, `event:cache`,
  `view:cache`): de 12 a 22 ms menos por petición. Las rutas con closures se
  cachean sin error. Antes de `config:cache`, pasar
  `env('CLOUDINARY_URL')` de `Api\ProductoController` a un archivo de
  `config/` (con la configuración en caché, `env()` fuera de `config/` solo
  lee variables reales del proceso).
- **Región**: la aplicación y MySQL están en regiones distintas (unos 150 ms por
  consulta). Cada consulta de una petición suma ese tiempo; es el factor de mayor
  peso en producción. Las conexiones persistentes de `config/database.php` se
  mantienen por ese motivo.
- **Sesiones**: con `SESSION_DRIVER=database` cada petición lee y escribe la
  sesión en MySQL (dos viajes más). Evaluar otro almacenamiento solo con
  autorización (Redis es un servicio adicional).

## Pendientes conocidos

- Pedidos pendientes con `LOWER(TRIM(COALESCE(estatus,''))) NOT IN (...)`:
  MySQL no usa un índice funcional con `NOT IN`. La ganancia con el volumen
  actual es menor de 2 ms.
- `Consecutivos`: el máximo histórico tarda unos 35 ms con 40.000 facturas.
  Si el volumen supera unas 200.000, evaluar una marca incremental por id.
- Promociones vigentes consultadas dos veces en Pedido y Descuentos (1–2 ms en
  local; con la base en otra región, dos viajes más). Unificarlas exige pasar las
  promociones cargadas por el cálculo de precios: no se cambió en la fase 06.
