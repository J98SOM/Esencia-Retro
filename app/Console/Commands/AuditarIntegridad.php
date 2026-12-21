<?php

namespace App\Console\Commands;

use App\Support\EstadoFactura;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Auditoría de SOLO LECTURA de datos históricos inconsistentes (etapa 04).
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

        $hallazgos['Pagadas: pagos - cambio distinto del total'] = DB::table('facturas')
            ->whereIn($pagada, EstadoFactura::PAGADA)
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
