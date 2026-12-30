# Arquitectura de Esencia Retro (fase 07)

Aplicación Laravel 13 (PHP 8.3, MySQL 8.4) para la operación de un bar: mesas y
pedidos, cocina, cobro, Caja POS, inventario, descuentos programados, alquileres
de salón, reportes, usuarios y roles. Las pantallas son Blade con JavaScript sin
framework; Tailwind se compila con Vite.

Documentos relacionados: [descuentos](descuentos.md), [API de cocina](api-cocina.md),
[rendimiento](rendimiento.md) y [despliegue](despliegue.md).

## Capas

```
routes/web.php, routes/api.php   URL, método, nombre, middleware y permiso de cada ruta (sin lógica)
app/Http/Controllers             leen la solicitud, llaman a app/Support y arman la respuesta
app/Http/Middleware              AutorizarPermiso ("permiso:<habilidad>")
app/Support                      reglas del negocio: dinero, estados, precios, inventario,
                                 caja, consecutivos, idempotencia, acceso, reportes
app/Models, app/Observers        Eloquent; los observers mueven inventario al cambiar ítems
resources/views, resources/js    pantallas Blade y módulos de página
```

Criterios:

- **Una regla, un lugar.** Las reglas viven en `app/Support` y las usan la web y
  la API por igual. Un controlador no calcula precios, totales, estados ni stock.
- **Sin capas de relleno.** No hay repositorios ni interfaces: `app/Support`
  son clases finales con métodos estáticos agrupadas por dominio.
- **El servidor decide.** Precios, totales, cambio, estados y consecutivos se
  calculan en el servidor. Lo que envía la pantalla (precio o total esperado,
  huella del pedido, revisión) solo sirve para rechazar una operación hecha con
  datos desactualizados.

## Módulos

| Módulo | Rutas web | Controlador | Reglas (`app/Support`) |
|---|---|---|---|
| Acceso | `/`, `/login`, `/logout`, `/dashboard` | `AutenticacionController` | `Roles`, `Seguridad\IpCliente` |
| Dashboard | `/admin/dashboard`, `…/mesas` | `DashboardController` | `Reportes\ReporteVentas`, `AccesoMesas` |
| Mesas | `/admin/mesas…` | `MesaController` | `AccesoMesas`, `Catalogo\Catalogo` |
| Pedidos | `/admin/mesas/{id}/pedido…`, `/admin/nueva-orden/mesas` | `PedidoController` | `Ventas\PedidoPos`, `Ventas\EdicionPetaco`, `Caja\TurnoCaja`, `Idempotencia` |
| Cobro de mesa | `/admin/mesas/{id}/checkout…` | `CobroMesaController` | `Ventas\CobroPos`, `AccesoFacturas` |
| Caja POS | `/admin/caja…`, `/alquiler/caja/preload` | `CajaController` | `Caja\TurnoCaja`, `Caja\Arqueo`, `Caja\MetodosPago`, `Ventas\CobroPos` |
| Cocina | `/admin/cocina…` | `CocinaController` | `Cocina\PedidosCocina` |
| Facturas | `/admin/factura/{id}/pos-receipt`, `/admin/alquiler/list`, `DELETE /admin/alquiler/{id}` | `FacturaController` | `AccesoFacturas`, `Ventas\EliminarFactura` |
| Productos | `/admin/productos…` | `ProductoController` | `Catalogo\ValidacionProducto`, `Catalogo\Catalogo`, `CloudinaryHelper` |
| Inventario | `/admin/inventario…` | `InventarioController` | `Inventario\Insumos`, `Inventario\Existencias`, `Inventario\Trazabilidad` |
| Descuentos | `/admin/descuentos…`, `/admin/precios-vigentes` | `DescuentoController` | `Descuentos\*` |
| Alquileres | `/admin/alquiler…` | `AlquilerController` | `Alquiler\*`, `Consecutivos` |
| Reportes | `/admin/reportes`, `…/exportar` | `ReporteController` | `Reportes\ReporteVentas` |
| Usuarios y roles | `/admin/users…`, `/admin/roles…` | `UsuarioController`, `RolController` | `ProteccionAdministradores`, `Roles` |

API (`routes/api.php`, `auth:sanctum` + permiso): `Api\AuthController` (sesión,
usuarios), `Api\RoleController`, `Api\MesaController`, `Api\ProductoController`,
`Api\InventarioController`, `Api\KitchenController`, `Api\FacturaPosController`
(`/api/caja` consulta y eliminación), `Api\TiempoRealController` (eventos y SSE),
y los mismos `CajaController`, `AlquilerController` y `DescuentoController` de la web.

Las URL y nombres históricos se conservan aunque su nombre no coincida con el
módulo (por ejemplo `/admin/alquiler/list` es el listado de facturas y
`admin.alquiler.delete` elimina facturas POS pendientes o alquileres): las
pantallas y el JavaScript los usan.

## Fuentes únicas de reglas

| Regla | Fuente |
|---|---|
| Dinero (centavos, formato, columnas DECIMAL) | `Dinero` |
| Estados de factura | `EstadoFactura` (acepta los históricos `pagado` y `pagada`) |
| Métodos de pago | `Caja\MetodosPago` (claves y agrupación histórica); alquileres valida con `Alquiler\PagosAlquiler` |
| Precios y promociones vigentes | `Descuentos\PreciosPromocionales`, `Descuentos\PrecioComercial` |
| Inventario | `Inventario\Existencias` (todo cambio es un movimiento registrado) |
| Roles y permisos | `Roles`, `Permisos` (matriz habilidad → roles) |
| Turno de caja | `Caja\TurnoCaja` |
| Consecutivos | `Consecutivos` (por tipo: `pos`, `evento`) |
| Idempotencia | `Idempotencia` (tabla `operaciones_idempotentes`) |
| Acceso a mesas, facturas y eventos | `AccesoMesas`, `AccesoFacturas`, `AccesoTiempoReal` |

Diferencias deliberadas que **no** se unifican:

- El cobro de mesa guarda el estado `pagado` y la venta directa de Caja POS
  `pagada`. Ambos son históricos y `EstadoFactura` los interpreta igual.
- `MetodosPago::clasificar` agrupa nombres libres guardados antes de la etapa 04
  (`visa` → tarjeta); `PagosAlquiler` valida de forma estricta con alias
  (`nequi` → qr).
- Al reemplazar la imagen de un producto, la pantalla elimina la anterior (local
  o Cloudinary) y la API solo la de Cloudinary.

## Flujo de pedidos y cobros

1. **Pedido.** `POST /admin/mesas/{id}/pedido/add` abre una transacción:
   turno abierto (bloqueo compartido) → mesa (`FOR UPDATE`) → pedido pendiente o
   nuevo (consecutivo bloqueado) → ítems con precio del servidor → inventario
   (observer). Dos trabajadores en la misma mesa se ordenan por el bloqueo de la
   mesa. Con `idempotency_key`, el reintento no duplica.
2. **Modificaciones** (cantidad, eliminar ítem, bebidas del petaco): mismo orden
   turno → mesa → ítem → factura; un pedido pagado no se modifica; un pedido sin
   ítems se cancela. Las unidades nuevas de una línea ya preparada forman otra
   línea pendiente.
3. **Cocina** avanza los estados solo hacia adelante (`PedidosCocina`).
4. **Cobro de mesa.** `POST /admin/mesas/{id}/checkout/pay` exige `factura_id` e
   `idempotency_key`, y opcionalmente total esperado, turno y huella del pedido:
   si algo cambió desde que se abrió la pantalla, se rechaza (409). Registra
   pagos, cambio, cajero y turno (`CobroPos`).
5. **Caja POS.** Venta directa o cobro de pedidos (`CajaController::store`),
   misma idempotencia y precios del servidor. Apertura y cierre de turno con
   arqueo (`Arqueo`).
6. **Notificación.** Tras el commit, `Notificar` emite `PedidoActualizado`; un
   fallo de Pusher se registra en el log y nunca revierte la operación.

Aislamiento: `READ COMMITTED` (`config/database.php`); la exportación CSV usa
una transacción `REPEATABLE READ` de solo lectura.

## Inventario y movimientos

- Cada insumo (`inventarios`) puede estar ligado a un producto. Su stock solo
  cambia mediante movimientos (`movimientos_inventario`): venta, devolución,
  entrada, salida, conteo físico, creación.
- Los observers de `ProductoXFactura` y `PetacoProducto` descuentan y devuelven
  exactamente lo registrado (los petacos, por bebida).
- `php artisan inventario:conciliaciones` revisa diferencias históricas sin
  corregirlas automáticamente.

## Descuentos

Promociones programadas por producto o categoría, por fechas y días. El precio
de cada unidad se fija al registrarla y queda guardado con su descuento; un
cambio posterior de la promoción no altera ventas registradas. Detalle en
[descuentos.md](descuentos.md).

## Alquileres

Facturas `tipo = evento`, separadas del POS: consecutivo propio, total del
servidor, edición por línea con control de revisión (409 si otro usuario cambió
la factura) y estado derivado de los pagos (`CuentaAlquiler`). Anticipos y
abonos con registro individual e idempotencia (`PagosAlquiler`). Los ingresos
de alquiler no entran en la caja POS. Documento imprimible y PDF desde los datos
guardados (`DocumentoAlquiler`, `alquiler/print.blade.php` con CSS incrustado
para dompdf).

## Roles y permisos

Tres roles del sistema: `admin`, `cocina` y `mesero` (no se renombran ni se
eliminan). `App\Support\Permisos::MAPA` asigna cada habilidad a sus roles y
`AppServiceProvider` define un Gate por habilidad. Cada ruta usa
`permiso:<habilidad>`; sin rol reconocido no se puede iniciar sesión ni usar la
API (denegación por defecto). Siempre queda al menos un administrador
(`ProteccionAdministradores`). Las mesas administrativas solo las opera
`mesas.administrativas` y, si tienen contraseña, después de verificarla en el
servidor durante la sesión.

## Eventos y tiempo real

- Evento `PedidoActualizado` (`ShouldBroadcastNow`) en el canal privado
  `pedidos`; lo autoriza `routes/channels.php` con `realtime.ver`.
- También se guarda en `realtime_events`, que alimenta `GET /api/realtime/events`
  y el flujo SSE `/api/realtime/stream`, con el alcance de `AccesoTiempoReal`.
- **Navegador.** `resources/js/tiempo-real.js` (`window.TiempoReal`) es la única
  entrada: descarga Pusher y Echo solo en las pantallas que llaman a
  `TiempoReal.suscribir()` (dashboard, mesas, pedido y cocina). Las claves
  públicas de Pusher llegan por las variables `VITE_PUSHER_*` del build.
- **Actualizaciones parciales.** Cada pantalla pide solo sus secciones con el
  mismo permiso que la página: `/admin/dashboard/mesas`,
  `/admin/mesas/secciones`, `/admin/mesas/{id}/pedido/secciones`. Los eventos
  seguidos se agrupan y una respuesta antigua no pisa a una más reciente.
  Detalle en [rendimiento.md](rendimiento.md#tiempo-real-fase-06).

## Frontend

- `resources/css/app.css` + `tema.css` (Tailwind v4, colores de Esencia Retro,
  `boton-principal` con el degradado dorado). El cobro usa `checkout.css` y los
  alquileres `alquiler.css`.
- Módulos de página en `resources/js/pages/` (Caja, Cocina, Descuentos,
  Productos, Mesas), cada uno como entrada de `vite.config.js`. Reciben datos
  del servidor en un `<script type="application/json">` o en atributos `data-*`.
  Las funciones que usan los atributos `onclick` se exponen en `window`.
- Se conservan incrustados: el script del layout admin y el del pedido (comparten
  variables globales y se ejecutan de forma síncrona), el del cobro (flujo de
  cobros pendientes; su lógica reutilizable está en `cobros-pendientes.js`) y el
  CSS de recibos y PDF (dompdf y la ventana de impresión no cargan el CSS
  compilado).

## Imágenes

`CloudinaryHelper` sube, reemplaza y elimina las imágenes de productos para la
web y la API. La configuración se lee de `config('services.cloudinary.url')`
(`CLOUDINARY_URL`). Sin ella, o si la subida falla, la imagen se guarda en
`public/img/productos`. `Imagenes\Cloudinary` genera las URL de entrega al tamaño
mostrado sin modificar el original.

## Migraciones

`database/migrations` contiene 40 migraciones, desde la instalación inicial
hasta `2026_12_29_100000_agrega_indice_reporte_fecha_a_facturas`. Reglas:

- No se modifican migraciones ya aplicadas: cada cambio es una migración nueva.
- Ninguna migración corrige datos históricos sin una decisión explícita.
- En las bases remotas solo se ejecuta `php artisan migrate` (nunca `fresh`,
  `refresh`, `reset` ni `rollback`), con respaldo previo (ver
  [despliegue.md](despliegue.md)).

## Pruebas

| Suite | Contenido |
|---|---|
| `tests/Unit` | Funciones puras (URL de Cloudinary). |
| `tests/Feature/Seguridad` | Permisos por rol, API, login, mesas administrativas, facturas restringidas. |
| `tests/Feature/Integridad` | Ventas, cobros, caja, cocina, petacos, inventario, alquileres, imágenes, compatibilidad histórica. |
| `tests/Feature/Descuentos` | Promociones, vigencia, ventas con descuento. |
| `tests/Feature/Rendimiento` | Consultas por pantalla, actualización parcial, exportación por lotes, recursos locales. |
| `tests/Feature/Interfaz` | Diálogos propios y directivas Blade. |
| `tests/Concurrencia` | Procesos PHP y conexiones MySQL independientes (caja, consecutivos, inventario, cocina, descuentos, alquileres). |

`phpunit.xml` usa la base local `esencia_retro_testing` (MySQL, nunca una base
remota). Ejecutar con `php vendor/bin/phpunit`, y `npm run build` por separado:
el build borra `public/build` mientras se ejecuta y las pruebas HTTP de
concurrencia fallarían. No ejecutar las pruebas con `config:cache` activo,
porque se ignoraría la base de `phpunit.xml`.

`php artisan auditoria:integridad` revisa la coherencia de facturas, pagos,
inventario y turnos sin modificar datos.
