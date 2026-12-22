<?php

namespace App\Http\Controllers\Api;

use App\Support\Cocina\PedidosCocina;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * API de cocina sobre los pedidos reales de MySQL (mismo servicio que la pantalla
 * web /admin/cocina). Ya no usa kitchen_orders.json ni genera pedidos de ejemplo.
 *
 * Contrato (etapa 05.3; ver docs/api-cocina.md):
 *
 * GET  /api/kitchen/orders
 *      { orders: [ { id, factura_id, numero_orden, mesa:{id,nombre}, table,
 *        created_at, status, estatus, version, items:[ { item_id, producto_id,
 *        nombre, cantidad, estatus, es_petaco, componentes:[{id, producto_id,
 *        nombre, cantidad_por_petaco, total}], agregado_at, agregado_despues,
 *        name, qty } ] } ] }
 *      Sin precios, totales ni pagos.
 *
 * POST /api/kitchen/orders/{id}/status   {id} = ID de FACTURA (pedido completo)
 *      { status: "en preparacion"|"entregado", version: "<version del GET>" }
 *      Avanza todos los ítems del pedido que estén en un estado anterior; nunca
 *      retrocede ninguno. La versión es obligatoria: si el pedido cambió, 409.
 *
 * POST /api/kitchen/items/{id}/status    {id} = ID de ÍTEM (productosxfactura)
 *      { status|estatus: "pendiente"|"en preparacion"|"entregado",
 *        cantidad_esperada?: int }
 */
class KitchenController extends Controller
{
    public function index(Request $request)
    {
        $pedidos = PedidosCocina::pedidos()->map(fn ($f) => PedidosCocina::presentar($f))->values();

        return response()->json(['orders' => $pedidos]);
    }

    /** Estado de un pedido COMPLETO: {id} es el ID de la factura, nunca el de un ítem. */
    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required_without:estatus|nullable|string|max:40',
            'estatus' => 'required_without:status|nullable|string|max:40',
            'version' => 'required|string|max:64',
        ], [
            'version.required' => 'Falta la versión del pedido (campo "version" de GET /api/kitchen/orders). Sin ella no se puede saber si el pedido cambió.',
        ]);
        $estado = PedidosCocina::estadoPedido($request->input('status', $request->input('estatus')), 'status');

        $resultado = PedidosCocina::cambiarEstadoPedido((int) $id, $estado, (string) $request->input('version'));

        return response()->json([
            'success' => true,
            'cambios' => $resultado['cambios'],
            'order' => PedidosCocina::pedido($resultado['factura_id']),
        ]);
    }

    /** Estado de UN ítem: {id} es el ID de productosxfactura. */
    public function updateItemStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required_without:estatus|nullable|string|max:40',
            'estatus' => 'required_without:status|nullable|string|max:40',
            'cantidad_esperada' => 'nullable|integer|min:0|max:1000000',
        ]);
        $estado = PedidosCocina::estadoPedido($request->input('status', $request->input('estatus')), 'status');

        $resultado = PedidosCocina::cambiarEstadoItem((int) $id, $estado,
            $request->filled('cantidad_esperada') ? (int) $request->input('cantidad_esperada') : null);

        return response()->json([
            'success' => true,
            'cambio' => $resultado['cambio'],
            'estatus' => $resultado['estatus'],
            'order' => PedidosCocina::pedido($resultado['factura_id']),
        ]);
    }
}
