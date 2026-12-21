<?php

namespace App\Support\Caja;

use App\Models\AperturaCaja;
use App\Support\Dinero;
use App\Support\EstadoFactura;
use Illuminate\Support\Facades\DB;

/**
 * Arqueo de un turno de caja (todos los importes en centavos).
 *
 * Solo cuenta facturas POS cobradas EN ese turno (facturas.apertura_caja_id),
 * es decir, imputadas al turno en que realmente se recibió el dinero, aunque el
 * pedido se haya creado en un turno anterior. Los alquileres/eventos no entran
 * en el arqueo POS. Las facturas históricas sin turno registrado no se asignan
 * a ningún turno (no se inventan asociaciones).
 *
 * El cambio solo sale del efectivo: ventas netas en efectivo = efectivo
 * recibido - cambio entregado. Ejemplo: venta de 70.000 pagada con 100.000 en
 * efectivo => recibido 100.000, cambio 30.000, neto 70.000; la caja aumenta
 * 70.000, no 100.000.
 */
final class Arqueo
{
    /**
     * @return array{
     *   monto_inicial:int, efectivo_recibido:int, cambio_entregado:int, ventas_netas_efectivo:int,
     *   ventas_tarjeta:int, ventas_qr:int, total_ventas:int, cantidad_ventas:int,
     *   efectivo_esperado:int, efectivo_contado:?int, diferencia:?int
     * }
     */
    public static function calcular(AperturaCaja $turno, ?int $contadoCentavos = null): array
    {
        $cobradas = fn () => DB::table('facturas')
            ->where('facturas.apertura_caja_id', $turno->id)
            ->where('facturas.tipo', 'pos')
            ->whereIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);

        $porMetodo = [MetodosPago::EFECTIVO => 0, MetodosPago::TARJETA => 0, MetodosPago::QR => 0];
        $pagos = $cobradas()
            ->join('metodos_pago', 'metodos_pago.factura_id', '=', 'facturas.id')
            ->select('metodos_pago.metodo', DB::raw('SUM(metodos_pago.valor) as total'))
            ->groupBy('metodos_pago.metodo')
            ->get();
        foreach ($pagos as $pago) {
            $porMetodo[MetodosPago::clasificar($pago->metodo)] += Dinero::desdeBaseDeDatos($pago->total);
        }

        $resumen = $cobradas()
            ->selectRaw('COALESCE(SUM(facturas.cambio), 0) as cambio, COALESCE(SUM(facturas.monto_total), 0) as total, COUNT(*) as cantidad')
            ->first();

        $inicial = Dinero::desdeBaseDeDatos($turno->getRawOriginal('monto_inicial'));
        $cambio = Dinero::desdeBaseDeDatos($resumen->cambio);
        $netoEfectivo = $porMetodo[MetodosPago::EFECTIVO] - $cambio;
        $esperado = $inicial + $netoEfectivo;

        return [
            'monto_inicial' => $inicial,
            'efectivo_recibido' => $porMetodo[MetodosPago::EFECTIVO],
            'cambio_entregado' => $cambio,
            'ventas_netas_efectivo' => $netoEfectivo,
            'ventas_tarjeta' => $porMetodo[MetodosPago::TARJETA],
            'ventas_qr' => $porMetodo[MetodosPago::QR],
            'total_ventas' => Dinero::desdeBaseDeDatos($resumen->total),
            'cantidad_ventas' => (int) $resumen->cantidad,
            'efectivo_esperado' => $esperado,
            'efectivo_contado' => $contadoCentavos,
            'diferencia' => $contadoCentavos === null ? null : $contadoCentavos - $esperado,
        ];
    }

    /** Arqueo congelado de un turno cerrado (NULL en cierres anteriores a esta etapa). */
    public static function congelado(AperturaCaja $turno): ?array
    {
        if ($turno->efectivo_esperado === null) {
            return null;
        }
        $c = fn ($campo) => Dinero::desdeBaseDeDatos($turno->getRawOriginal($campo));

        return [
            'monto_inicial' => $c('monto_inicial'),
            'efectivo_recibido' => $c('efectivo_recibido'),
            'cambio_entregado' => $c('cambio_entregado'),
            'ventas_netas_efectivo' => $c('ventas_efectivo'),
            'ventas_tarjeta' => $c('ventas_tarjeta'),
            'ventas_qr' => $c('ventas_qr'),
            'total_ventas' => $c('ventas_efectivo') + $c('ventas_tarjeta') + $c('ventas_qr'),
            'efectivo_esperado' => $c('efectivo_esperado'),
            'efectivo_contado' => $c('monto_final'),
            'diferencia' => $c('diferencia'),
        ];
    }
}
