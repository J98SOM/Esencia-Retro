<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AccesoFacturas;
use App\Support\Ventas\EliminarFactura;

/**
 * Consulta y eliminación de facturas POS por API (/api/caja). Solo facturas tipo
 * "pos", con el alcance central de AccesoFacturas: sin mesas administrativas sin
 * permiso; cocina solo ve las del turno de caja abierto. Las ventas y cobros por
 * API están en CajaController.
 */
class FacturaPosController extends Controller
{
    public function index()
    {
        $facturas = AccesoFacturas::posVisibles()->with(['productos', 'metodosPago'])->orderBy('fecha', 'desc')->paginate(20);

        return response()->json($facturas);
    }

    public function show($id)
    {
        $factura = AccesoFacturas::posVisibles()->with(['productos', 'metodosPago'])->find($id);
        if (! $factura) {
            return response()->json(['message' => 'Factura no encontrada'], 404);
        }

        return response()->json($factura);
    }

    /** Solo pedidos POS pendientes (las pagadas → 409); devuelve inventario. */
    public function destroy($id)
    {
        $deleted = EliminarFactura::ejecutar($id, 'pos');

        return response()->json(['deleted' => $deleted], $deleted ? 200 : 404);
    }
}
