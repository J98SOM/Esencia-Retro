<?php

namespace App\Console\Commands;

use App\Support\EstadoFactura;
use App\Support\Inventario\Trazabilidad;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Auditoría de SOLO LECTURA de datos históricos inconsistentes (etapas 04 y 04.1).
 *
 * No modifica, renumera ni corrige nada: solo informa, para que cada caso se
 * revise y, si corresponde, se trate con un proceso formal autorizado.
 */
class AuditarIntegridad extends Command
{
    protected $signature = 'auditoria:integridad {--detalle : Muestra hasta 20 ids por hallazgo}';

    protected $description = 'Informa (sin modificar) datos de facturas, pagos, caja e inventario inconsistentes';

    public function handle(): int
    {
        $pagada = DB::raw(EstadoFactura::SQL_FACTURAS);
        $hallazgos = [];

        $hallazgos['Consecutivos duplicados (tipo + numero_orden)'] = DB::table('facturas')
            ->select(DB::raw("CONCAT(tipo, ' ', numero_orden, ' x', COUNT(*)) as id"))
            ->groupBy('tipo', 'numero_orden')->havingRaw('COUNT(*) > 1')->pluck('id');

        $hallazgos['Facturas POS pagadas sin métodos de pago'] = DB::table('facturas')
            ->where('tipo', 'pos')->whereIn($pagada, EstadoFactura::PAGADA)
            ->whereNotExists(fn ($q) => $q->from('metodos_pago')->whereColumn('metodos_pago.factura_id', 'facturas.id'))
            ->pluck('id');

        // Alquileres con pagos individuales (etapa 05.1): se revisan con pagos_alquiler (hallazgos de alquileres)
        $hallazgos['Pagadas: pagos - cambio distinto del total'] = DB::table('facturas')
            ->whereIn($pagada, EstadoFactura::PAGADA)
            ->whereNotExists(fn ($q) => $q->from('pagos_alquiler')->whereColumn('pagos_alquiler.factura_id', 'facturas.id'))
            ->join('metodos_pago', 'metodos_pago.factura_id', '=', 'facturas.id')
            ->groupBy('facturas.id', 'facturas.monto_total', 'facturas.cambio')
            ->havingRaw('ROUND(COALESCE(SUM(metodos_pago.valor), 0) - COALESCE(facturas.cambio, 0), 2) <> ROUND(facturas.monto_total, 2)')
            ->pluck('facturas.id');

        $hallazgos['Cambio mayor que el efectivo recibido (el cambio salió de otro medio)'] = DB::table('facturas')
            ->where('facturas.cambio', '>', 0)
            ->leftJoin('metodos_pago', function ($j) {
                $j->on('metodos_pago.factura_id', '=', 'facturas.id')->whereRaw("LOWER(metodos_pago.metodo) LIKE '%efectivo%'");
            })
            ->groupBy('facturas.id', 'facturas.cambio')
            ->havingRaw('COALESCE(SUM(metodos_pago.valor), 0) < facturas.cambio')
            ->pluck('facturas.id');

        $hallazgos['Métodos de pago con valor NULL'] = DB::table('metodos_pago')->whereNull('valor')->pluck('factura_id');

        $hallazgos['Total distinto de la suma de sus ítems'] = DB::table('facturas')
            ->join('productosxfactura', 'productosxfactura.factura_id', '=', 'facturas.id')
            ->groupBy('facturas.id', 'facturas.monto_total')
            ->havingRaw('ROUND(SUM(productosxfactura.cantidad * productosxfactura.precio_unitario), 2) <> ROUND(facturas.monto_total, 2)')
            ->pluck('facturas.id');

        $hallazgos['Pagadas sin fecha de cobro registrada (históricas)'] = DB::table('facturas')
            ->whereIn($pagada, EstadoFactura::PAGADA)->whereNull('pagada_at')->pluck('id');

        $hallazgos['POS pagadas sin turno de caja registrado (históricas)'] = DB::table('facturas')
            ->where('tipo', 'pos')->whereIn($pagada, EstadoFactura::PAGADA)->whereNull('apertura_caja_id')->pluck('id');

        $hallazgos['Pedidos pendientes sin ítems'] = DB::table('facturas')
            ->whereNotIn($pagada, EstadoFactura::PAGADA)
            ->whereNotExists(fn ($q) => $q->from('productosxfactura')->whereColumn('productosxfactura.factura_id', 'facturas.id'))
            ->pluck('id');

        $hallazgos['Mesas con más de un pedido POS pendiente'] = DB::table('facturas')
            ->where('tipo', 'pos')->whereNotNull('mesa_id')->whereNotIn($pagada, EstadoFactura::PAGADA)
            ->groupBy('mesa_id')->havingRaw('COUNT(*) > 1')->pluck('mesa_id');

        $hallazgos['Cajas cerradas sin arqueo congelado (anteriores a la etapa 04)'] = DB::table('aperturas_caja')
            ->where('estado', 'cerrada')->whereNull('efectivo_esperado')->pluck('id');

        $hallazgos['Inventario con existencias negativas'] = DB::table('inventarios')->where('stock_inicial', '<', 0)->pluck('id');

        $hallazgos['Ítems con producto inexistente'] = DB::table('productosxfactura')
            ->whereNotNull('producto_id')
            ->whereNotExists(fn ($q) => $q->from('productos')->whereColumn('productos.id', 'productosxfactura.producto_id'))
            ->pluck('id');

        // ---- Etapa 04.1 ------------------------------------------------------

        $hallazgos['Pagadas sin fecha de cobro ni de creación (solo fecha del pedido, sin hora)'] = DB::table('facturas')
            ->whereIn($pagada, EstadoFactura::PAGADA)->whereNull('pagada_at')->whereNull('created_at')->pluck('id');

        $hallazgos['Pagadas sin responsable del cobro registrado (históricas)'] = DB::table('facturas')
            ->whereIn($pagada, EstadoFactura::PAGADA)->whereNull('cobrado_por')->pluck('id');

        // Ítems principales de petaco ("por_componentes") nunca tienen unidades propias sin trazabilidad
        $hallazgos['Pedidos pendientes con unidades sin trazabilidad (histórica, parcial o indeterminada)'] = DB::table('productosxfactura')
            ->join('facturas', 'facturas.id', '=', 'productosxfactura.factura_id')
            ->whereNotIn($pagada, EstadoFactura::PAGADA)
            ->where(fn ($q) => $q->where('productosxfactura.cantidad_sin_trazabilidad', '>', 0)
                ->orWhereExists(fn ($e) => $e->from('petaco_productos')->whereColumn('petaco_productos.productosxfactura_id', 'productosxfactura.id')
                    ->where('petaco_productos.cantidad_sin_trazabilidad', '>', 0)))
            ->pluck('facturas.id');

        foreach ([
            Trazabilidad::HISTORICA => 'Ítems y bebidas sin trazabilidad histórica (ids de factura)',
            Trazabilidad::PARCIAL => 'Ítems y bebidas con trazabilidad parcial (ids de factura)',
            Trazabilidad::INDETERMINADA => 'Ítems y bebidas con trazabilidad indeterminada (ids de factura)',
        ] as $estado => $nombre) {
            $hallazgos[$nombre] = DB::table('productosxfactura')->where('estado_trazabilidad', $estado)->pluck('factura_id')
                ->merge(DB::table('petaco_productos')->join('productosxfactura', 'productosxfactura.id', '=', 'petaco_productos.productosxfactura_id')
                    ->where('petaco_productos.estado_trazabilidad', $estado)->pluck('productosxfactura.factura_id'));
        }

        $hallazgos['Ítems y bebidas sin estado de trazabilidad (ids de factura)'] = DB::table('productosxfactura')->whereNull('estado_trazabilidad')->pluck('factura_id')
            ->merge(DB::table('petaco_productos')->join('productosxfactura', 'productosxfactura.id', '=', 'petaco_productos.productosxfactura_id')
                ->whereNull('petaco_productos.estado_trazabilidad')->pluck('productosxfactura.factura_id'));

        $hallazgos['Conciliaciones de inventario pendientes (inventario:conciliaciones)'] = DB::table('conciliaciones_inventario')
            ->where('estado', 'pendiente')->pluck('id');

        $hallazgos['Insumos cuyo stock no coincide con su libro de movimientos'] = DB::table('inventarios')
            ->leftJoin('movimientos_inventario', 'movimientos_inventario.inventario_id', '=', 'inventarios.id')
            ->groupBy('inventarios.id', 'inventarios.stock_inicial')
            ->havingRaw('COALESCE(SUM(movimientos_inventario.cantidad), 0) <> inventarios.stock_inicial')
            ->pluck('inventarios.id');

        $hallazgos['Movimientos de inventario de insumos inexistentes'] = DB::table('movimientos_inventario')
            ->whereNotExists(fn ($q) => $q->from('inventarios')->whereColumn('inventarios.id', 'movimientos_inventario.inventario_id'))
            ->pluck('id');

        $hallazgos['Productos activos con precio negativo o fuera de rango'] = DB::table('productos')
            ->whereNull('archivado_at')
            ->where(fn ($q) => $q->where('precio', '<', 0)->orWhere('precio', '>', 99999999.99))
            ->pluck('id');

        $hallazgos['Pedidos pendientes con precios o cantidades no válidos'] = DB::table('productosxfactura')
            ->join('facturas', 'facturas.id', '=', 'productosxfactura.factura_id')
            ->whereNotIn($pagada, EstadoFactura::PAGADA)
            ->where(fn ($q) => $q->where('productosxfactura.precio_unitario', '<', 0)->orWhere('productosxfactura.cantidad', '<=', 0))
            ->pluck('facturas.id');

        $hallazgos['Pedidos pendientes en mesas archivadas'] = DB::table('facturas')
            ->join('mesas', 'mesas.id', '=', 'facturas.mesa_id')
            ->whereNotNull('mesas.archivado_at')->whereNotIn($pagada, EstadoFactura::PAGADA)
            ->pluck('facturas.id');

        $hallazgos['Pedidos pendientes con productos archivados'] = DB::table('productosxfactura')
            ->join('facturas', 'facturas.id', '=', 'productosxfactura.factura_id')
            ->join('productos', 'productos.id', '=', 'productosxfactura.producto_id')
            ->whereNotNull('productos.archivado_at')->whereNotIn($pagada, EstadoFactura::PAGADA)
            ->pluck('facturas.id');

        // Alquileres (etapa 05.1): estado derivado de los pagos individuales
        $alquileres = \App\Support\Alquiler\CuentaAlquiler::conResumen(
            DB::table('facturas')->where('facturas.tipo', 'evento')
                ->select('facturas.id', 'facturas.monto_total', 'facturas.estatus', 'facturas.pagada_at', 'facturas.cobrado_por')
        )->get()->map(fn ($f) => [$f->id, \App\Support\Alquiler\CuentaAlquiler::desdeFila($f)]);
        $hallazgos['Alquileres pagados sin pagos individuales registrados (histórico)'] = $alquileres
            ->filter(fn ($a) => $a[1]->estado === \App\Support\Alquiler\CuentaAlquiler::HISTORICO_PAGADO)->map(fn ($a) => $a[0]);
        $hallazgos['Alquileres con valores de pago históricos sin confirmar'] = $alquileres
            ->filter(fn ($a) => $a[1]->estado === \App\Support\Alquiler\CuentaAlquiler::HISTORICO_INDETERMINADO)->map(fn ($a) => $a[0]);
        $hallazgos['Alquileres con pagos que superan el total'] = $alquileres
            ->filter(fn ($a) => $a[1]->pagos > 0 && $a[1]->pagado > $a[1]->total)->map(fn ($a) => $a[0]);
        $hallazgos['Alquileres cuyo estatus no coincide con sus pagos registrados'] = $alquileres
            ->filter(fn ($a) => $a[1]->pagos > 0)
            ->filter(function ($a) {
                $estatus = DB::table('facturas')->where('id', $a[0])->value('estatus');

                return EstadoFactura::esPagada($estatus) !== ($a[1]->estado === \App\Support\Alquiler\CuentaAlquiler::PAGADO);
            })->map(fn ($a) => $a[0]);
        $hallazgos['Pagos de alquiler asociados a facturas que no son de alquiler'] = DB::table('pagos_alquiler')
            ->join('facturas', 'facturas.id', '=', 'pagos_alquiler.factura_id')
            ->where('facturas.tipo', '!=', 'evento')->pluck('facturas.id');

        $this->info('Auditoría de integridad (solo lectura) sobre la base "'.DB::connection()->getDatabaseName().'"');
        $filas = [];
        foreach ($hallazgos as $nombre => $ids) {
            $ids = collect($ids)->unique()->values();
            $filas[] = [$nombre, $ids->count(), $this->option('detalle') ? $ids->take(20)->implode(', ') : ''];
        }
        $this->table(['Hallazgo', 'Casos', $this->option('detalle') ? 'Ids (máx. 20)' : ''], $filas);
        $this->line('No se modificó ningún dato.');

        return self::SUCCESS;
    }
}
