<?php

namespace App\Http\Controllers;

use App\Models\Inventario;
use App\Models\Producto;
use App\Support\Catalogo\Catalogo;
use App\Support\Inventario\Insumos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pantalla de inventario (web). Toda variación de stock es un movimiento registrado
 * (App\Support\Inventario\Existencias / Insumos), nunca una sobrescritura. La API
 * equivalente es Api\InventarioController.
 */
class InventarioController extends Controller
{
    public function index()
    {
        $inventarios = Inventario::activos()->with('producto')->orderBy('nombre')->get();
        $archivados = Inventario::archivados()->orderBy('nombre')->get();
        $productos = Producto::activos()->orderBy('nombre')->get();
        $alertasInventario = Inventario::activos()->whereRaw('stock_inicial <= stock_minimo')->count();
        $movimientosRecientes = DB::table('movimientos_inventario')
            ->join('inventarios', 'inventarios.id', '=', 'movimientos_inventario.inventario_id')
            ->leftJoin('users', 'users.id', '=', 'movimientos_inventario.user_id')
            ->orderByDesc('movimientos_inventario.id')->limit(15)
            ->get(['movimientos_inventario.*', 'inventarios.nombre as insumo', 'inventarios.unidad_medida', 'users.name as usuario']);
        $conciliacionesPendientes = DB::table('conciliaciones_inventario')->where('estado', 'pendiente')->count();

        return view('inventario.index', compact('inventarios', 'archivados', 'productos', 'alertasInventario', 'movimientosRecientes', 'conciliacionesPendientes'));
    }

    public function store(Request $request)
    {
        Insumos::crear($request);

        return redirect()->route('admin.inventario')->with('success', 'Insumo creado correctamente; su stock inicial quedó registrado en el historial.');
    }

    public function update(Request $request, $id)
    {
        Insumos::actualizar($request, Inventario::findOrFail($id));

        return redirect()->route('admin.inventario')->with('success', 'Insumo actualizado correctamente.');
    }

    /** Entrada de mercancía, salida manual o corrección por conteo físico. */
    public function ajuste(Request $request, $id)
    {
        $insumo = Inventario::findOrFail($id);
        $ajuste = Insumos::ajustar($request, $insumo);

        return redirect()->route('admin.inventario')->with('success', "Ajuste registrado en {$insumo->nombre}: stock {$ajuste['anterior']} → {$ajuste['resultante']}.");
    }

    public function movimientos($id)
    {
        $insumo = Inventario::with('producto')->findOrFail($id);
        $movimientos = Insumos::movimientos($insumo->id, 300);

        return view('inventario.movimientos', compact('insumo', 'movimientos'));
    }

    /** Con movimientos registrados se archiva (se necesita para devolver existencias). */
    public function destroy($id)
    {
        $resultado = Catalogo::eliminarInsumo((int) Inventario::findOrFail($id)->id);

        return redirect()->route('admin.inventario')->with('success', Catalogo::mensaje($resultado, 'insumo'));
    }

    public function restaurar($id)
    {
        Catalogo::restaurar(Inventario::class, (int) $id);

        return redirect()->route('admin.inventario')->with('success', 'Insumo restaurado.');
    }
}
