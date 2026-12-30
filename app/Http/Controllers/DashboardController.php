<?php

namespace App\Http\Controllers;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Inventario;
use App\Support\AccesoMesas;
use App\Support\EstadoFactura;
use App\Support\Reportes\ReporteVentas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class DashboardController extends Controller
{
    public function index()
    {
        $mesas = AccesoMesas::visiblesConUltimoPedido();
        $pedidosActivos = Factura::whereNotIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA)
            ->count();

        // Ventas del día y producto más vendido son estadísticas financieras del
        // negocio: solo se calculan (y se muestran) con "ventas.consultar".
        $ventasDia = null;
        $topProducto = null;
        $topProductoQty = 0;
        if (Gate::allows('ventas.consultar')) {
            // Misma fuente que el reporte "Diario": ventas POS cobradas hoy. Antes
            // sumaba por la columna "fecha" e incluía alquileres, y el producto
            // más vendido contaba pedidos pendientes y alquileres de todo el historial.
            $reporteHoy = ReporteVentas::desdeRequest(new Request(['periodo' => 'diario']));
            $ventasDia = $reporteHoy->ventas() / 100; // solo el total: una consulta (antes el resumen completo, tres)
            $topProductoObj = $reporteHoy->productos()->first();
            $topProducto = $topProductoObj->nombre ?? 'Ninguno';
            $topProductoQty = $topProductoObj ? (int) $topProductoObj->total_qty : 0;
        }

        // Alertas de stock bajo
        $alertasInventario = Inventario::whereRaw('stock_inicial <= stock_minimo')->count();
        $alertas = Inventario::with('producto')
            ->whereRaw('stock_inicial <= stock_minimo')
            ->get();

        $activeCaja = AperturaCaja::where('estado', 'abierta')->first();

        return view('dashboard.index', compact('mesas', 'ventasDia', 'pedidosActivos', 'topProducto', 'topProductoQty', 'alertasInventario', 'alertas', 'activeCaja'));
    }

    /**
     * Fase 06: cuadrícula de mesas del dashboard para la actualización en tiempo real
     * (antes se descargaba el dashboard completo, con sus estadísticas, en cada evento).
     */
    public function mesas()
    {
        $mesas = AccesoMesas::visiblesConUltimoPedido();
        $activeCaja = AperturaCaja::where('estado', 'abierta')->first();

        return response()->view('dashboard.partials.mesas', compact('mesas', 'activeCaja'))
            ->header('Cache-Control', 'no-store, private');
    }
}
