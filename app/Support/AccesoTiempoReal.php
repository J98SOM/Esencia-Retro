<?php

namespace App\Support;

use App\Models\Factura;
use App\Models\Mesa;
use App\Models\RealtimeEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Eventos en tiempo real (tabla realtime_events) que puede recibir un usuario.
 *
 * - Sin "mesas.administrativas": nunca eventos de mesas administrativas.
 * - Sin "alquiler.gestionar": de las facturas solo se notifican las POS
 *   (no alquileres/eventos ni facturas que ya no existen).
 *
 * Se aplica igual en /api/realtime/events y /api/realtime/stream.
 */
final class AccesoTiempoReal
{
    public static function eventosVisibles(User $user): Builder
    {
        $gate = Gate::forUser($user);
        $query = RealtimeEvent::query();

        if (! $gate->allows('mesas.administrativas')) {
            $query->where(fn ($q) => $q->whereNull('mesa_id')
                ->orWhereIn('mesa_id', Mesa::where('es_admin', false)->select('id')));
        }

        if (! $gate->allows('alquiler.gestionar')) {
            $query->where(fn ($q) => $q->whereNull('entity_type')
                ->orWhere('entity_type', '!=', 'factura')
                ->orWhereIn('entity_id', Factura::where('tipo', 'pos')->select('id')));
        }

        return $query;
    }
}
