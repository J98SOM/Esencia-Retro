<?php

namespace App\Http\Controllers;

use App\Support\Cocina\PedidosCocina;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Pantalla web de cocina (/admin/cocina). Usa el mismo servicio que la API
 * (PedidosCocina): mismos pedidos, mismos estados y las mismas reglas.
 */
class CocinaController extends Controller
{
    public function index(Request $request)
    {
        $pedidos = PedidosCocina::pedidos()->map(fn ($f) => PedidosCocina::presentar($f))->all();
        // Marca de la lista completa: el navegador no vuelve a pintar si nada cambió
        $marca = substr(hash('sha256', json_encode(array_column($pedidos, 'version', 'id'))), 0, 20);

        if ($request->ajax() || $request->has('partial')) {
            return response()->view('cocina.partials.list', compact('pedidos'))
                ->header('X-Cocina-Version', $marca)
                ->header('Cache-Control', 'no-store');
        }

        return view('cocina.index', compact('pedidos', 'marca'));
    }

    public function estadoItem(Request $request, $id)
    {
        $datos = $request->validate([
            'estatus' => 'required|string|in:'.implode(',', PedidosCocina::ESTADOS),
            'cantidad_esperada' => 'nullable|integer|min:0|max:1000000',
        ]);

        $resultado = PedidosCocina::cambiarEstadoItem(
            (int) $id,
            $datos['estatus'],
            isset($datos['cantidad_esperada']) ? (int) $datos['cantidad_esperada'] : null
        );
        $mensaje = $resultado['cambio']
            ? 'Estatus del producto actualizado.'
            : 'El producto ya estaba en ese estado; no se cambió nada.';

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['success' => true, 'cambio' => $resultado['cambio'], 'estatus' => $resultado['estatus'], 'message' => $mensaje]);
        }

        return redirect()->route('admin.cocina')->with('success', $mensaje);
    }
}
