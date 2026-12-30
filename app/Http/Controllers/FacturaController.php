<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AutorizarPermiso;
use App\Models\Factura;
use App\Models\Mesa;
use App\Support\AccesoFacturas;
use App\Support\Alquiler\CuentaAlquiler;
use App\Support\Roles;
use App\Support\Ventas\EliminarFactura;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Consulta de facturas en la web: recibo POS, listado (facturas POS y alquileres)
 * y eliminación validada. Las rutas conservan sus URL y nombres históricos
 * (/admin/alquiler/list, admin.alquiler.delete).
 */
class FacturaController extends Controller
{
    public function recibo($id)
    {
        $factura = Factura::with(['productos.producto', 'productos.petacoItems.producto', 'metodosPago', 'mesa'])->findOrFail($id);

        // Sin permiso de alquileres solo se ven recibos POS dentro del alcance del
        // usuario (sin mesas administrativas; cocina: solo el turno de caja abierto)
        if (! Gate::allows('alquiler.gestionar') && ! AccesoFacturas::esVisible($factura)) {
            return AutorizarPermiso::denegar(request(), 'No tienes permisos para ver esta factura.');
        }

        return view('pos_receipt.index', compact('factura'));
    }

    public function listado(Request $request)
    {
        $query = Factura::query();

        if (! Gate::allows('alquiler.gestionar')) {
            // Sin permiso de alquileres: solo facturas POS de su alcance
            // (sin mesas administrativas; cocina: solo el turno de caja abierto)
            $query = AccesoFacturas::posVisibles();
        } elseif ($request->filled('tipo') && $request->tipo !== 'todos') {
            $query->where('tipo', $request->tipo);
        }

        $query->select('facturas.*');
        if (Gate::allows('alquiler.gestionar')) {
            // Estado de pago de los alquileres (derivado de los pagos registrados)
            CuentaAlquiler::conResumen($query);
        }
        $facturas = $query->orderBy('fecha', 'desc')->orderBy('id', 'desc')->paginate(20)->withQueryString();
        $mesas = Mesa::orderBy('nombre')->get();

        return view('admin_alquiler_list.index', compact('facturas', 'mesas'));
    }

    public function destroy($id)
    {
        if (auth()->user()?->rol?->name === Roles::COCINA) {
            abort(403, 'Acción no autorizada.');
        }
        // Antes: borrado masivo que omitía los observers (no devolvía inventario)
        // y permitía borrar facturas POS pagadas. Ahora transaccional y validado.
        if (! EliminarFactura::ejecutar($id)) {
            abort(404);
        }

        return redirect()->route('admin.alquiler.list')->with('status', 'Factura eliminada');
    }
}
