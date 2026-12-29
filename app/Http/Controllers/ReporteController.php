<?php

namespace App\Http\Controllers;

use App\Models\AperturaCaja;
use App\Models\ProductoXFactura;
use App\Support\Caja\MetodosPago;
use App\Support\Dinero;
use App\Support\Reportes\ReporteVentas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/*
 * Reportes de ventas (etapa 04): todas las cifras salen de
 * App\Support\Reportes\ReporteVentas, la misma fuente que el dashboard y el
 * CSV. Ventas POS por fecha de cobro (o turno), métodos de pago netos de
 * cambio, alquileres aparte y personal según los datos registrados.
 */
class ReporteController extends Controller
{
    public function index(Request $request)
    {
        $reporte = ReporteVentas::desdeRequest($request);
        $resumen = $reporte->resumen();
        $pesos = fn (int $centavos) => $centavos / 100;

        $productsSold = $reporte->productos();
        $categories = $reporte->categorias();
        $afluencia = $reporte->afluencia();

        return view('reportes.index', [
            'periodo' => $reporte->periodo,
            'fechaSelect' => $request->input('fecha'),
            'fechaInicio' => $request->input('fecha_inicio'),
            'fechaFin' => $request->input('fecha_fin'),
            'turnoId' => $reporte->turno?->id,
            'etiquetaFiltro' => $reporte->etiqueta,
            'parametrosFiltro' => ReporteVentas::parametros($request),
            'turnosRecientes' => AperturaCaja::orderByDesc('id')->limit(30)->get(['id', 'fecha_apertura', 'fecha_cierre', 'estado']),
            'ventasTotales' => $pesos($resumen['ventas']),
            'pedidosCompletados' => $resumen['pedidos'],
            'ticketPromedio' => $pesos($resumen['ticket_promedio']),
            'productosVendidos' => $resumen['productos'],
            'productsSold' => $productsSold,
            'metodosPago' => [
                'efectivo_recibido' => $pesos($resumen['efectivo_recibido']),
                'cambio' => $pesos($resumen['cambio']),
                'efectivo' => $pesos($resumen['efectivo_neto']),
                'tarjeta' => $pesos($resumen['tarjeta']),
                'qr' => $pesos($resumen['qr']),
            ],
            'totalMetodosSum' => $pesos($resumen['total_metodos']),
            'alquileres' => $reporte->alquileres(),
            'afluencia' => $afluencia,
            'maxTraffic' => max($afluencia),
            'personal' => $reporte->personal(),
            'categories' => $categories,
            'totalCategorySum' => $categories->sum('total'),
            'cajasCerradas' => $reporte->cierres(),
            'calidadDatos' => $reporte->calidadDatos(),
            'descuentos' => $reporte->descuentos(),
        ]);
    }

    public function exportar(Request $request)
    {
        $reporte = ReporteVentas::desdeRequest($request);
        $R = ReporteVentas::class;

        // Exportación por lotes (etapa 05.4): antes se cargaban en memoria todas las facturas,
        // pagos e inconsistencias del periodo (~150 MB por un año de 40.000 facturas, por encima
        // del límite habitual de PHP). Ahora se obtiene la lista ordenada de ids y cada lote de
        // LOTE facturas trae sus filas, cantidades, descuentos, pagos y observaciones. Mismo
        // contenido y mismo orden (FECHA_SQL, id).
        // Todo se lee en UNA transacción de solo lectura con instantánea consistente
        // (REPEATABLE READ): un cobro simultáneo no puede duplicar ni omitir filas entre lotes.
        $LOTE = 1000;
        if (DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'); // solo la próxima transacción
        }
        DB::beginTransaction();
        $instantanea = (object) ['abierta' => true];
        try {
            $ids = $reporte->facturas()
                ->orderBy(DB::raw($R::FECHA_SQL))
                ->orderBy('facturas.id')
                ->pluck('facturas.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $lote = function (array $idsLote) use ($reporte) {
            // Los ids salieron del filtro en esta misma instantánea: se buscan por clave primaria
            $filas = $reporte->facturasPorId($idsLote)
                ->leftJoin('mesas', 'mesas.id', '=', 'facturas.mesa_id')
                ->leftJoin('users as tomador', 'tomador.id', '=', 'facturas.creado_por')
                ->leftJoin('users as cajero', 'cajero.id', '=', 'facturas.cobrado_por')
                ->select('facturas.*', 'mesas.nombre as mesa_nombre', 'tomador.name as tomado_por', 'cajero.name as cobrado_por_nombre')
                ->get()
                ->keyBy('id');
            $cantidades = ProductoXFactura::whereIn('factura_id', $idsLote)->groupBy('factura_id')->selectRaw('factura_id, SUM(cantidad) as total')->pluck('total', 'factura_id');
            // Descuentos comerciales registrados por factura (etapa 05.3.1; las anteriores no tienen)
            $descuentos = ProductoXFactura::whereIn('factura_id', $idsLote)->whereNotNull('promocion_id')->groupBy('factura_id')
                ->selectRaw('factura_id, SUM(cantidad * descuento_unitario) as total')->pluck('total', 'factura_id');
            $pagos = [];
            foreach (DB::table('metodos_pago')->whereIn('factura_id', $idsLote)->orderBy('id')->get(['factura_id', 'metodo', 'valor']) as $pago) {
                $metodo = MetodosPago::clasificar($pago->metodo);
                $pagos[$pago->factura_id][$metodo] = ($pagos[$pago->factura_id][$metodo] ?? 0) + Dinero::desdeBaseDeDatos($pago->valor);
            }

            return [$filas, $cantidades, $descuentos, $pagos, $reporte->inconsistenciasDe($idsLote)];
        };

        $sufijo = match ($reporte->periodo) {
            'turno' => 'turno_'.$reporte->turno->id,
            'rango' => $reporte->desde->format('Ymd_Hi').'_a_'.$reporte->hasta->format('Ymd_Hi'),
            'fecha' => $reporte->desde->format('Y-m-d'),
            default => $reporte->periodo.'_'.now()->format('Ymd_His'),
        };

        $headers = [
            'Content-type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=reporte_ventas_{$sufijo}.csv",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        // Las fechas estimadas (históricas sin fecha de cobro) se identifican como tales
        $columnas = ['ID Pedido', 'Nro. Orden', 'Creado', 'Cobrado', 'Fecha de referencia', 'Origen de la fecha', 'Turno de caja', 'Mesa', 'Estatus', 'Cant. Productos',
            'Monto Total', 'Efectivo recibido', 'Cambio', 'Efectivo neto', 'Tarjeta', 'QR', 'Tomado por', 'Cobrado por', 'Observaciones',
            // Etapa 05.3.1 (al final para no mover las columnas existentes)
            'Subtotal antes de descuentos', 'Descuentos'];
        $callback = function () use ($ids, $lote, $LOTE, $columnas, $R, $instantanea) {
            try {
                $file = fopen('php://output', 'w');
                fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8 para Excel
                fputcsv($file, $columnas, ';');

                $dec = fn (int $c) => Dinero::aDecimal($c);
                foreach (array_chunk($ids, $LOTE) as $idsLote) {
                    [$facturas, $cantidades, $descuentosPorFactura, $pagos, $inconsistencias] = $lote($idsLote);
                    foreach ($idsLote as $idFactura) {
                        $f = $facturas[$idFactura];
                        $p = $pagos[$f->id] ?? [];
                        $efectivo = $p[MetodosPago::EFECTIVO] ?? 0;
                        $cambio = Dinero::desdeBaseDeDatos($f->cambio);
                        fputcsv($file, array_map([$R, 'celdaCsv'], [
                            $f->id,
                            $f->numero_orden ?? 'N/A',
                            $R::fechaODato($f->created_at),
                            $R::fechaODato($f->pagada_at),
                            $R::fechaReferencia($f),
                            $R::origenFecha($f),
                            $f->apertura_caja_id ? '#'.$f->apertura_caja_id : $R::NO_DISPONIBLE,
                            $f->mesa_nombre ?? ($f->mesa_id ? 'Mesa '.$f->mesa_id : 'Venta directa'),
                            $f->estatus,
                            (int) ($cantidades[$f->id] ?? 0),
                            $dec(Dinero::desdeBaseDeDatos($f->monto_total)),
                            $dec($efectivo),
                            $dec($cambio),
                            $dec($efectivo - $cambio),
                            $dec($p[MetodosPago::TARJETA] ?? 0),
                            $dec($p[MetodosPago::QR] ?? 0),
                            $f->tomado_por ?? $R::NO_DISPONIBLE,
                            $f->cobrado_por_nombre ?? $R::NO_DISPONIBLE,
                            $inconsistencias[$f->id] ?? '',
                            $dec(Dinero::desdeBaseDeDatos($f->monto_total) + Dinero::desdeBaseDeDatos($descuentosPorFactura[$f->id] ?? '0')),
                            $dec(Dinero::desdeBaseDeDatos($descuentosPorFactura[$f->id] ?? '0')),
                        ]), ';');
                    }
                    flush();
                }

                fclose($file);
                DB::commit();
                $instantanea->abierta = false;
            } finally {
                if ($instantanea->abierta) {
                    $instantanea->abierta = false;
                    DB::rollBack(); // solo lectura: cerrar la instantánea también si algo falló
                }
            }
        };

        return response()->stream($callback, 200, $headers);
    }
}
