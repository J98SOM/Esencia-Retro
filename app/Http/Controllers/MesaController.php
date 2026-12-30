<?php

namespace App\Http\Controllers;

use App\Models\AperturaCaja;
use App\Models\Mesa;
use App\Support\AccesoMesas;
use App\Support\Catalogo\Catalogo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;

/**
 * Pantalla de mesas (web). La API equivalente es Api\MesaController.
 */
class MesaController extends Controller
{
    private const CAPACIDAD_MAXIMA = 4294967295;

    public function index()
    {
        $mesas = AccesoMesas::visiblesConUltimoPedido();
        $mesasArchivadas = Gate::allows('mesas.administrar') ? Mesa::archivados()->orderBy('nombre')->get() : collect();
        $activeCaja = AperturaCaja::where('estado', 'abierta')->exists();

        return view('admin_mesas.index', compact('mesas', 'mesasArchivadas', 'activeCaja'));
    }

    /**
     * Fase 06: filtros y cuadrícula de Mesas para la actualización en tiempo real
     * (antes se descargaba la página completa en cada evento).
     */
    public function secciones()
    {
        $mesas = AccesoMesas::visiblesConUltimoPedido();
        $activeCaja = AperturaCaja::where('estado', 'abierta')->exists();

        return response()->view('admin_mesas.secciones', compact('mesas', 'activeCaja'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request)
    {
        // La capacidad es obligatoria (columna NOT NULL sin valor por defecto), también
        // en las mesas administrativas; el máximo es el de la columna unsigned int.
        $data = $request->validate([
            'nombre' => 'nullable|string|max:255',
            'capacidad' => 'required|integer|min:1|max:'.self::CAPACIDAD_MAXIMA,
            'password' => 'nullable|string',
        ], [
            'capacidad.required' => 'Indica la capacidad de la mesa.',
            'capacidad.integer' => 'La capacidad debe ser un número entero.',
            'capacidad.min' => 'La capacidad debe ser al menos 1.',
            'capacidad.max' => 'La capacidad no es válida.',
        ]);

        $data['nombre'] = ! empty($data['nombre']) ? $data['nombre'] : null;
        $data['es_admin'] = $request->has('es_admin') ? 1 : 0;

        if (! empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            $data['password'] = null;
        }

        if (empty($data['nombre'])) {
            // Siguiente número libre entre las mesas llamadas "Mesa <número>"
            $mesas = Mesa::all();
            $maxNumber = 0;
            foreach ($mesas as $mesa) {
                if (preg_match('/^Mesa\s+(\d+)$/i', trim($mesa->nombre), $matches)) {
                    $num = (int) $matches[1];
                    if ($num > $maxNumber) {
                        $maxNumber = $num;
                    }
                }
            }
            $data['nombre'] = 'Mesa '.($maxNumber + 1);
        }

        Mesa::create($data);

        return redirect()->route('admin.mesas')->with('success', 'Mesa registrada correctamente.');
    }

    /** Con pedido pendiente: rechazado. Con historial: se archiva. Sin historial: se elimina. */
    public function destroy($id)
    {
        $resultado = Catalogo::eliminarMesa((int) Mesa::findOrFail($id)->id);

        return redirect()->route('admin.mesas')->with('success', Catalogo::mensaje($resultado, 'mesa', true));
    }

    public function restaurar($id)
    {
        Catalogo::restaurar(Mesa::class, (int) $id);

        return redirect()->route('admin.mesas')->with('success', 'Mesa restaurada.');
    }

    /** Desbloqueo de una mesa administrativa con contraseña (queda registrado en la sesión). */
    public function verificarClave(Request $request, $id)
    {
        $mesa = Mesa::findOrFail($id);

        if (! $mesa->es_admin) {
            return response()->json(['success' => true]);
        }

        // Solo administradores pueden desbloquear mesas administrativas
        if (! Gate::allows('mesas.administrativas')) {
            return response()->json(['success' => false, 'message' => 'No tienes permisos para acceder a esta mesa.'], 403);
        }

        if (empty($mesa->password)) {
            return response()->json(['success' => true]);
        }

        if (is_string($request->password) && Hash::check($request->password, $mesa->password)) {
            // El desbloqueo queda registrado en la sesión y se exige en el servidor (AccesoMesas)
            AccesoMesas::desbloquear($request, $mesa);

            return response()->json(['success' => true]);
        }

        return response()->json(['success' => false, 'message' => 'Contraseña incorrecta'], 403);
    }
}
