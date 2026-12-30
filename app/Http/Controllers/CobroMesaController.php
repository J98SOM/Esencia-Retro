<?php

namespace App\Http\Controllers;

use App\Exceptions\FacturaYaCobrada;
use App\Exceptions\OperacionRechazada;
use App\Models\Factura;
use App\Models\Mesa;
use App\Support\AccesoFacturas;
use App\Support\AccesoMesas;
use App\Support\Caja\TurnoCaja;
use App\Support\Descuentos\PreciosPromocionales;
use App\Support\Dinero;
use App\Support\Idempotencia;
use App\Support\Notificar;
use App\Support\Ventas\CobroPos;
use App\Support\Ventas\PedidoPos;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Cobro del pedido de una mesa (/admin/mesas/{id}/checkout). Registra el estado
 * histórico "pagado"; la venta directa de Caja POS (CajaController) registra
 * "pagada". Ambos los interpreta EstadoFactura y no se unifican.
 */
class CobroMesaController extends Controller
{
    public function show($id)
    {
        if (! TurnoCaja::actual()) {
            return redirect()->route('admin.mesas')->with('error', 'La caja se encuentra cerrada. Debes abrir caja para realizar cobros.');
        }
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) {
            return $denegado;
        }
        $factura = PedidoPos::pendienteDeMesa($mesa, false);

        if (! $factura) {
            return redirect()->route('admin.pedido', ['id' => $id])->with('error', 'No hay órdenes activas para cobrar.');
        }

        $factura->load('productos.producto');
        $totalCentavos = PedidoPos::totalCentavos($factura, $mesa);

        return view('checkout.index', [
            'mesa' => $mesa,
            'mesaId' => $id,
            'factura' => $factura,
            'items' => $factura->productos,
            'subtotal' => $totalCentavos / 100,
            'resumenDescuentos' => $mesa->es_admin ? null : PreciosPromocionales::resumen($factura->productos),
            'servicio' => 0,
            'total' => $totalCentavos / 100,
            // El formulario identifica explícitamente la factura y el total que el
            // cajero ve; la clave hace idempotente el envío (doble clic/reenvío).
            'totalEsperado' => Dinero::aDecimal($totalCentavos),
            'claveCobro' => (string) Str::uuid(),
            // Turno y contenido exacto del pedido que el cajero está viendo
            'turnoId' => TurnoCaja::actual()?->id,
            'huellaPedido' => PedidoPos::huella($factura),
        ]);
    }

    /*
     * Cobro de la mesa. Exige factura_id (la factura que el cajero está viendo) y
     * idempotency_key. Una solicitud antigua nunca cobra un pedido nuevo de la
     * misma mesa: si la factura indicada ya no es el pedido pendiente actual, o
     * su total cambió, se rechaza. Los montos se validan en el servidor.
     */
    public function pagar(Request $request, $id)
    {
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar($request, $mesa)) {
            return $denegado;
        }
        $urlCobro = route('admin.checkout', ['id' => $id]);

        // Cobro normal: una factura ya pagada nunca se vuelve a cobrar, para ningún rol.
        $indicada = $request->filled('factura_id')
            ? Factura::whereKey($request->input('factura_id'))->where('mesa_id', $mesa->id)->first()
            : null;
        if (($indicada && AccesoFacturas::estaPagada($indicada) && ! $request->filled('idempotency_key'))
            || (! $request->filled('factura_id') && ! PedidoPos::pendienteDeMesa($mesa, false) && AccesoFacturas::estaPagada($mesa->latestFactura))) {
            return AccesoFacturas::respuestaYaCobrada($request);
        }

        $datos = $request->validate([
            'factura_id' => 'required|integer',
            'idempotency_key' => ['required', 'string', 'regex:'.Idempotencia::PATRON],
            'total_esperado' => 'nullable|string|max:20',
            'turno_id' => 'nullable|integer|min:1',
            'huella_pedido' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'monto_efectivo' => 'nullable',
            'monto_tarjeta' => 'nullable',
            'monto_qr' => 'nullable',
        ]);
        $pagos = CobroPos::pagosDesdeMontos($datos['monto_efectivo'] ?? 0, $datos['monto_tarjeta'] ?? 0, $datos['monto_qr'] ?? 0);
        $totalEsperado = isset($datos['total_esperado']) && $datos['total_esperado'] !== ''
            ? Dinero::aCentavos($datos['total_esperado'], 'total esperado') : null;
        $facturaId = (int) $datos['factura_id'];
        $cajero = $request->user();
        $turnoEsperado = isset($datos['turno_id']) ? (int) $datos['turno_id'] : null;
        $huellaPedido = $datos['huella_pedido'] ?? null;

        $resultado = Idempotencia::ejecutar(
            'cobro_mesa',
            $datos['idempotency_key'],
            [(int) $mesa->id, $facturaId, $pagos, $totalEsperado, $turnoEsperado, $huellaPedido],
            function () use ($mesa, $facturaId, $pagos, $totalEsperado, $cajero, $urlCobro, $turnoEsperado, $huellaPedido) {
                $turno = TurnoCaja::paraOperar(route('admin.mesas'));
                // Un formulario abierto en un turno anterior no cobra en el turno actual sin revisión
                if ($turnoEsperado !== null && (int) $turno->id !== $turnoEsperado) {
                    throw OperacionRechazada::conflicto('El turno de caja cambió desde que abriste el cobro (turno #'.$turnoEsperado.'; ahora está abierto el turno #'.$turno->id.'). No se registró el cobro: revisa el pedido y cóbralo de nuevo.', $urlCobro)->conCodigo('turno_cambiado');
                }
                $mesaBloqueada = Mesa::whereKey($mesa->id)->lockForUpdate()->firstOrFail();
                $factura = Factura::whereKey($facturaId)->lockForUpdate()->first();

                if (! $factura || (int) $factura->mesa_id !== (int) $mesaBloqueada->id || $factura->tipo !== 'pos') {
                    throw OperacionRechazada::conflicto('La factura indicada no corresponde a esta mesa.', route('admin.mesas'));
                }
                if (! AccesoFacturas::puedeCobrar($factura)) {
                    throw new FacturaYaCobrada;
                }
                $actual = PedidoPos::pendienteDeMesa($mesaBloqueada);
                if (! $actual || $actual->id !== $factura->id) {
                    throw PedidoPos::pedidoCambiado();
                }
                if ($totalEsperado !== null && $totalEsperado !== PedidoPos::totalCentavos($factura, $mesaBloqueada)) {
                    throw OperacionRechazada::conflicto('El total del pedido cambió desde que abriste el cobro. Revisa el nuevo total antes de cobrar.', $urlCobro)->conCodigo('pedido_cambiado');
                }
                // Mismo total pero distinto contenido (p. ej. otras bebidas en un petaco)
                if ($huellaPedido !== null && ! hash_equals(PedidoPos::huella($factura), $huellaPedido)) {
                    throw OperacionRechazada::conflicto('Los productos del pedido cambiaron desde que abriste el cobro. Revisa el pedido actualizado antes de cobrar; no se registró el cobro.', $urlCobro)->conCodigo('pedido_cambiado');
                }

                $cobro = CobroPos::cobrar($factura, $mesaBloqueada, $turno, $cajero, $pagos, 'pagado');

                return ['factura_id' => $factura->id, 'total' => $cobro['total'], 'cambio' => $cobro['cambio']];
            }
        );
        $datosCobro = $resultado['datos'];

        if (! $resultado['repetida']) {
            Notificar::pedido((int) $id, null, 'cobrado'); // la cocina retira el pedido sin aviso sonoro
        }

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'success' => true,
                'repetida' => $resultado['repetida'],
                'factura_id' => $datosCobro['factura_id'],
                'total' => Dinero::aDecimal($datosCobro['total']),
                'cambio' => Dinero::aDecimal($datosCobro['cambio']),
            ]);
        }

        return redirect()->route('admin.mesas')
            ->with('success', $resultado['repetida'] ? 'Este cobro ya se había registrado; no se duplicó.' : 'Factura cobrada y mesa liberada.')
            ->with('print_factura_id', $datosCobro['factura_id']);
    }
}
