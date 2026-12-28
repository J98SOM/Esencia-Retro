<?php

namespace App\Support\Ventas;

use App\Exceptions\FacturaYaCobrada;
use App\Exceptions\OperacionRechazada;
use App\Models\AperturaCaja;
use App\Models\EstatusXFactura;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\ProductoXFactura;
use App\Models\User;
use App\Support\AccesoFacturas;
use App\Support\Caja\MetodosPago;
use App\Support\Dinero;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Cobro de facturas POS con validación monetaria en el servidor.
 *
 * Reglas:
 * - El total sale de los ítems registrados (precio guardado al agregar cada
 *   producto); el navegador no fija precios ni totales.
 * - Pagos en efectivo, tarjeta, QR o mixtos; ningún monto negativo.
 * - Lo recibido debe cubrir el total (sin pagos insuficientes).
 * - El cambio solo sale del efectivo: tarjeta + QR no pueden superar el total.
 *   cambio = recibido - total, que nunca excede el efectivo recibido.
 * - Mesas administrativas: total 0 y sin pagos (el consumo sí descuenta
 *   inventario al agregarse al pedido).
 * - El cobro se imputa al turno abierto en que se recibe el dinero, con fecha
 *   real de cobro y trabajador que cobra. El inventario NO se vuelve a tocar:
 *   ya se descontó al registrar el pedido.
 */
final class CobroPos
{
    /**
     * Lee los montos por método desde un arreglo de entrada y los convierte a
     * centavos (valida formato y signo).
     *
     * @return array{efectivo:int, tarjeta:int, qr:int}
     */
    public static function pagosDesdeMontos(mixed $efectivo, mixed $tarjeta, mixed $qr): array
    {
        return [
            MetodosPago::EFECTIVO => Dinero::aCentavos($efectivo, 'monto en efectivo'),
            MetodosPago::TARJETA => Dinero::aCentavos($tarjeta, 'monto en tarjeta'),
            MetodosPago::QR => Dinero::aCentavos($qr, 'monto en QR'),
        ];
    }

    /**
     * Valida pagos contra el total y calcula el cambio (centavos).
     *
     * @param  array{efectivo:int, tarjeta:int, qr:int}  $pagos
     */
    public static function calcularCambio(int $total, array $pagos, bool $mesaAdministrativa): int
    {
        $recibido = array_sum($pagos);

        if ($mesaAdministrativa) {
            if ($recibido !== 0) {
                throw new OperacionRechazada('Las mesas administrativas tienen total $0 y no registran pagos.');
            }

            return 0;
        }

        $noEfectivo = $pagos[MetodosPago::TARJETA] + $pagos[MetodosPago::QR];
        if ($noEfectivo > $total) {
            throw new OperacionRechazada(
                'Tarjeta y QR no pueden superar el total a pagar ('.Dinero::formato($total).'): el cambio solo se entrega en efectivo.'
            );
        }
        if ($recibido < $total) {
            throw new OperacionRechazada(
                'Pago insuficiente: se recibieron '.Dinero::formato($recibido).' de '.Dinero::formato($total).'.'
            );
        }

        return $recibido - $total;
    }

    /**
     * Cobra una factura POS pendiente. Requiere transacción con el turno
     * (compartido), la mesa y la factura ya bloqueados.
     *
     * @param  array{efectivo:int, tarjeta:int, qr:int}  $pagos
     * @return array{total:int, cambio:int}
     */
    public static function cobrar(Factura $factura, ?Mesa $mesa, AperturaCaja $turno, User $cajero, array $pagos, string $estatusPagado = 'pagado'): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('El cobro debe ejecutarse dentro de una transacción.');
        }
        if (! AccesoFacturas::puedeCobrar($factura)) {
            throw new FacturaYaCobrada;
        }
        if ($factura->tipo !== 'pos') {
            throw new OperacionRechazada('Solo se cobran facturas POS desde este flujo.', 403);
        }
        if (! ProductoXFactura::where('factura_id', $factura->id)->exists()) {
            throw new OperacionRechazada('El pedido no tiene productos para cobrar.');
        }

        // Precios o cantidades históricos inválidos: no se cobra (tampoco se corrigen solos)
        foreach (ProductoXFactura::where('factura_id', $factura->id)->get(['id', 'descripcion', 'cantidad', 'precio_unitario']) as $item) {
            if (Dinero::desdeBaseDeDatos($item->getRawOriginal('precio_unitario')) < 0 || Dinero::desdeBaseDeDatos($item->getRawOriginal('cantidad')) <= 0) {
                throw OperacionRechazada::conflicto('El pedido contiene un precio o una cantidad inválidos ('.($item->descripcion ?: 'ítem #'.$item->id)
                    .'). Retira o corrige ese producto antes de cobrar.');
            }
        }

        $esAdmin = (bool) $mesa?->es_admin;
        $total = PedidoPos::totalCentavos($factura, $mesa);
        if ($total < 0 || $total > Dinero::MAXIMO_CENTAVOS) {
            throw OperacionRechazada::conflicto('El total del pedido está fuera del rango permitido; no se puede cobrar.');
        }
        $cambio = self::calcularCambio($total, $pagos, $esAdmin);
        $ahora = now();

        $factura->forceFill([
            'monto_total' => Dinero::aDecimal($total),
            'cambio' => Dinero::aDecimal($cambio),
            'estatus' => $estatusPagado,
            'pagada_at' => $ahora,
            'apertura_caja_id' => $turno->id,
            'cobrado_por' => $cajero->id,
        ])->save();

        foreach ($pagos as $metodo => $valor) {
            if ($valor > 0) {
                MetodoPago::create([
                    'factura_id' => $factura->id,
                    'metodo' => $metodo,
                    'valor' => Dinero::aDecimal($valor),
                ]);
            }
        }

        // Todo lo cobrado queda entregado (seguimiento de cocina)
        foreach (ProductoXFactura::where('factura_id', $factura->id)->pluck('id') as $itemId) {
            EstatusXFactura::updateOrCreate(['productosxfactura_id' => $itemId], ['estatus' => 'entregado']);
        }

        return ['total' => $total, 'cambio' => $cambio];
    }
}
