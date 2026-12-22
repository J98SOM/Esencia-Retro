<?php

namespace App\Support\Ventas;

use App\Exceptions\OperacionRechazada;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Support\AccesoFacturas;
use App\Support\Alquiler\CuentaAlquiler;
use App\Support\Notificar;
use Illuminate\Support\Facades\DB;

/**
 * Eliminación administrativa de facturas (rutas web y API).
 *
 * Antes se usaban borrados masivos (ProductoXFactura::where()->delete(),
 * Factura::destroy o la cascada de la FK) que omitían los observers, de modo que
 * el inventario descontado nunca se devolvía. Aquí:
 *
 *  - Todo ocurre en una transacción con el orden de bloqueo mesa → factura.
 *  - Los ítems se eliminan uno a uno (Factura::booted deleting) y el observer
 *    devuelve exactamente lo descontado según el libro de movimientos.
 *  - Una factura POS pagada NO se elimina: alteraría el historial, el inventario y
 *    el arqueo de un turno. Requiere un proceso formal de anulación (pendiente).
 *  - Un alquiler (evento) solo se elimina si no tiene pagos registrados ni
 *    pagos históricos (CuentaAlquiler::bloqueaEliminacion); los demás requieren
 *    la anulación formal de la etapa 05.4.
 */
class EliminarFactura
{
    /**
     * @param  string|null  $tipo  Restringe el tipo admitido ('pos' o 'evento').
     * @return bool false si la factura no existe (o no es del tipo pedido).
     */
    public static function ejecutar(int|string $id, ?string $tipo = null): bool
    {
        $mesaId = Factura::query()
            ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
            ->whereKey($id)
            ->value('mesa_id');

        $eliminada = DB::transaction(function () use ($id, $tipo, $mesaId) {
            if ($mesaId) {
                Mesa::whereKey($mesaId)->lockForUpdate()->first();
            }

            $factura = Factura::query()
                ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
                ->whereKey($id)
                ->lockForUpdate()
                ->first();

            if (! $factura) {
                return null;
            }

            if ($factura->tipo === 'pos' && AccesoFacturas::estaPagada($factura)) {
                throw OperacionRechazada::conflicto(AccesoFacturas::MENSAJE_PAGADA);
            }

            // Alquiler con anticipos, abonos, pago completo o pagos históricos
            // pendientes de conciliación: no se elimina (anulación formal en la etapa 05.4)
            if ($factura->tipo === 'evento') {
                $cuenta = CuentaAlquiler::para($factura);
                if ($cuenta->bloqueaEliminacion()) {
                    throw OperacionRechazada::conflicto($cuenta->motivoBloqueo().' No se puede eliminar: las anulaciones y devoluciones '
                        .'de alquileres requieren el procedimiento formal (etapa 05.4). El documento sigue disponible para consulta y reimpresión.');
                }
            }

            MetodoPago::where('factura_id', $factura->id)->delete();
            $factura->delete(); // borra los ítems uno a uno: los observers devuelven el stock

            return $factura;
        }, 3);

        if (! $eliminada) {
            return false;
        }

        if ($eliminada->tipo === 'pos') {
            Notificar::pedido($eliminada->mesa_id, null, 'eliminado');
        }

        return true;
    }
}
