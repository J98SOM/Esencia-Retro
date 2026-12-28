<?php

namespace App\Support;

use App\Events\PedidoActualizado;
use App\Models\RealtimeEvent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notificaciones en tiempo real posteriores al commit.
 *
 * Se invocan solo después de confirmar la transacción. Un fallo del broadcaster
 * (Pusher caído, credenciales, red) o del registro de eventos se escribe en el
 * log, pero nunca convierte una venta, cobro o pedido exitoso en un error.
 */
final class Notificar
{
    public static function pedido(?int $mesaId, ?string $mensaje = null, string $tipo = 'actualizado'): void
    {
        if (! $mesaId) {
            return;
        }
        try {
            event(new PedidoActualizado($mesaId, $mensaje, $tipo));
        } catch (Throwable $e) {
            Log::warning('Operación confirmada, pero falló la notificación en tiempo real: '.$e->getMessage(), ['mesa_id' => $mesaId]);
        }
    }

    public static function evento(string $clave, array $datos): void
    {
        try {
            RealtimeEvent::record($clave, $datos);
        } catch (Throwable $e) {
            Log::warning('Operación confirmada, pero no se pudo registrar el evento en tiempo real: '.$e->getMessage(), [
                'evento' => $clave, 'entity_id' => $datos['entity_id'] ?? null,
            ]);
        }
    }
}
