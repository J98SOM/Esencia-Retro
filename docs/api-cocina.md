# API de cocina (etapa 05.3)

La API de cocina lee los pedidos reales de MySQL con el mismo servicio que la
pantalla web `/admin/cocina` (`App\Support\Cocina\PedidosCocina`). Ya no usa
`storage/app/kitchen_orders.json` ni genera pedidos de ejemplo.

Permiso requerido: `cocina.gestionar` (administración y cocina). Mesero: 403.

## Alcance

- Solo facturas **POS** pendientes de cobro, para todos los roles (también
  administración: la cocina nunca muestra alquileres).
- Sin el permiso `mesas.administrativas`, nunca pedidos de mesas administrativas.
- Las facturas cobradas desaparecen de la lista y no se pueden modificar (404).
- Sin datos financieros: no incluye precios, totales, pagos ni cambio.

## GET /api/kitchen/orders

```json
{
  "orders": [
    {
      "id": 41, "factura_id": 41, "numero_orden": "0012",
      "mesa": { "id": 4, "nombre": "Mesa 4" }, "table": "Mesa 4",
      "created_at": "2026-12-22T21:05:00-05:00",
      "status": "en preparacion", "estatus": "en preparacion",
      "version": "3f1c9a0b2d7e4c5a6b8d",
      "items": [
        {
          "item_id": 120, "producto_id": 6, "nombre": "Cerveza", "cantidad": 2,
          "estatus": "entregado", "es_petaco": false, "componentes": [],
          "agregado_at": "2026-12-22T21:05:00-05:00", "agregado_despues": false,
          "name": "Cerveza", "qty": 2
        },
        {
          "item_id": 125, "producto_id": 10, "nombre": "Petaco", "cantidad": 2,
          "estatus": "pendiente", "es_petaco": true,
          "componentes": [
            { "id": 33, "producto_id": 6, "nombre": "Cerveza", "cantidad_por_petaco": 6, "total": 12 }
          ],
          "agregado_at": "2026-12-22T21:20:00-05:00", "agregado_despues": true,
          "name": "Petaco", "qty": 2
        }
      ]
    }
  ]
}
```

- `status` / `estatus` del pedido: el del ítem más atrasado.
- `version`: huella del pedido (ítems, cantidades, estados y bebidas). Cambia
  si algo se agrega, retira o actualiza.
- `agregado_despues`: el ítem se agregó al menos 60 s después del primero del
  pedido (unidades nuevas).

## POST /api/kitchen/orders/{id}/status — pedido completo

`{id}` es el **ID de la factura** y nunca se interpreta como el de un ítem. Un
ID que no es un pedido de cocina responde 404.

```json
{ "status": "entregado", "version": "3f1c9a0b2d7e4c5a6b8d" }
```

- `status` (o `estatus`): `en preparacion` o `entregado`. Se aceptan los alias
  `preparing`/`preparando` y `delivered`. Un pedido no vuelve a `pendiente` (422).
- `version` es **obligatoria**: si el pedido cambió desde el GET, responde 409
  sin cambios (por ejemplo, la mesa pidió más unidades).
- Avanza cada ítem que esté en un estado anterior y nunca retrocede ninguno.
- Respuesta: `{ "success": true, "cambios": 1, "order": { ...pedido actualizado } }`.

## POST /api/kitchen/items/{id}/status — un ítem (nuevo)

`{id}` es el ID de `productosxfactura`.

```json
{ "status": "en preparacion", "cantidad_esperada": 2 }
```

- Transiciones permitidas: pendiente → en preparación → entregado, y
  pendiente → entregado.
- Pedir un estado anterior al registrado responde 409 (`codigo:
  estado_mas_reciente`). Una petición tardía no revierte un estado más reciente.
- Repetir el estado actual responde 200 con `"cambio": false`, sin escribir ni
  notificar.
- `cantidad_esperada` (opcional): si el ítem ya no tiene esas unidades, responde
  409 (`codigo: pedido_cambiado`).

## Cambios respecto al contrato anterior

| Antes (stub sobre JSON) | Ahora |
|---|---|
| Pedidos de ejemplo (`Hamburguesa`, `M-01`) | Pedidos reales de MySQL |
| `status` libre (`pending`, `ready`...) | Solo los tres estados (se aceptan alias en inglés) |
| `POST orders/{id}/status` cambiaba la orden del JSON | Cambia todos los ítems de la factura `{id}`, exige `version` y nunca retrocede |
| Sin endpoint por ítem | `POST items/{id}/status` |
| `orders[].items[]` = `{name, qty}` | Se conservan `name` y `qty`; se añaden `item_id`, `estatus`, `componentes`... |
| Respuesta del POST: `{orders: [...]}` | `{success, cambios / cambio, order}` |

La pantalla web usa `POST /admin/cocina/item/{id}/status` (sesión y CSRF), con
las mismas reglas que el endpoint por ítem.

## Notificaciones en tiempo real

El canal privado `pedidos` (`pedido.actualizado`) incluye ahora `eventoId`, con
el que el cliente descarta los eventos repetidos. `tipoCambio` vale `estado` en
los cambios de preparación y `cobrado` cuando se cobra un pedido; en ambos casos
la cocina actualiza la lista sin sonido ni aviso. Si nada cambió, no se envía
ningún evento.

## Petacos según su estado de preparación

La cocina recibe la composición de cada petaco en `componentes`. Desde la
pantalla del pedido (`/admin/mesas/{mesa}/pedido`) se aplican estas reglas,
validadas en el servidor (`App\Support\Ventas\EdicionPetaco`) y reflejadas en
la interfaz:

| Estado del petaco | Cambiar bebidas | Aumentar petacos | Disminuir o eliminar |
|---|---|---|---|
| pendiente | Sí; solo se mueve inventario por las diferencias | Sí, en la misma línea | Sí; se devuelve según el libro de movimientos |
| en preparación | No (409 `petaco_preparado`) | Sí; línea nueva **pendiente** con la misma composición | No (409 `petaco_preparado`) |
| entregado | No (409 `petaco_preparado`) | Sí; línea nueva **pendiente** con la misma composición | No (409 `petaco_preparado`) |

- *En preparación* se trata igual que *entregado*: la cocina ya está sirviendo
  esas bebidas y el estado no puede volver a pendiente.
- No se puede eludir la regla retirando todas las bebidas y creándolas de nuevo:
  cualquier diferencia en la composición de un petaco preparado se rechaza antes
  de mover inventario.
- El estado se lee con el ítem bloqueado, el mismo bloqueo que usa la cocina para
  cambiar estados; una edición y un cambio de estado simultáneos se ordenan.
- Las anulaciones y rectificaciones de petacos (y productos) ya preparados o
  entregados quedan para el procedimiento formal de la etapa 05.4.
