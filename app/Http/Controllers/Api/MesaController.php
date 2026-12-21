<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\MesaRequest;
use App\Models\Mesa;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class MesaController extends Controller
{
    public function index(): JsonResponse
    {
        $query = Mesa::with(['latestFactura'])
            ->orderByRaw('LENGTH(nombre) ASC')
            ->orderBy('nombre', 'ASC');
            
        if (! Gate::allows('mesas.administrativas')) {
            $query->where('es_admin', false);
        }
        
        $mesas = $query->get();
        return response()->json($mesas);
    }

    public function store(MesaRequest $request): JsonResponse
    {
        $mesa = Mesa::create($request->validated());

        return response()->json($mesa, 201);
    }

    public function show(Mesa $mesa): JsonResponse
    {
        // Las mesas administrativas no existen para quien no tiene permiso sobre ellas
        if ($mesa->es_admin && ! Gate::allows('mesas.administrativas')) {
            return response()->json(['message' => 'Mesa no encontrada'], 404);
        }

        return response()->json($mesa);
    }

    public function update(MesaRequest $request, Mesa $mesa): JsonResponse
    {
        $mesa->update($request->validated());

        return response()->json($mesa);
    }

    public function destroy(Mesa $mesa): JsonResponse
    {
        $mesa->delete();

        return response()->json(null, 204);
    }
}
