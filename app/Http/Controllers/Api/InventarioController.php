<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Inventario;
use App\Support\Catalogo\Catalogo;
use App\Support\Inventario\Insumos;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Insumos por API: misma lógica que la web (App\Support\Inventario\Insumos).
 * El stock solo varía mediante movimientos registrados: POST
 * /api/inventarios/{id}/ajustes (entrada, salida, corrección por conteo).
 */
class InventarioController extends Controller
{
    public function index(Request $request)
    {
        $consulta = $request->boolean('incluir_archivados') ? Inventario::query() : Inventario::activos();

        return $consulta->with('producto')->orderBy('id', 'desc')->get();
    }

    public function store(Request $request)
    {
        return response()->json(Insumos::crear($request, true), Response::HTTP_CREATED);
    }

    public function show(Inventario $inventario)
    {
        return $inventario->load('producto');
    }

    public function update(Request $request, Inventario $inventario)
    {
        return response()->json(Insumos::actualizar($request, $inventario, true));
    }

    /** Con movimientos registrados se archiva; sin historial se elimina. */
    public function destroy(Inventario $inventario)
    {
        $resultado = Catalogo::eliminarInsumo($inventario->id);

        return response()->json(['resultado' => $resultado, 'message' => Catalogo::mensaje($resultado, 'insumo')]);
    }

    public function ajuste(Request $request, Inventario $inventario)
    {
        return response()->json(Insumos::ajustar($request, $inventario), Response::HTTP_CREATED);
    }

    public function movimientos(Inventario $inventario)
    {
        return response()->json(Insumos::movimientos($inventario->id, 500));
    }
}
