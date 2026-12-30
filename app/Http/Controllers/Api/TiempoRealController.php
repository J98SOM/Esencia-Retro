<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\RealtimeEvent;
use App\Support\AccesoTiempoReal;
use Illuminate\Http\Request;

/**
 * Eventos en tiempo real guardados en realtime_events (alternativa a Pusher):
 * consulta puntual (eventos) y flujo Server-Sent Events (stream). Cada usuario ve
 * solo los eventos de su alcance (AccesoTiempoReal).
 */
class TiempoRealController extends Controller
{
    /**
     * Flujo SSE. Autenticación con auth:sanctum (cookie de sesión del mismo origen o
     * cabecera Authorization: Bearer). Ya NO se acepta el token en la URL (?token=...),
     * porque quedaba expuesto en logs, historial y cabeceras Referer.
     */
    public function stream(Request $request)
    {
        $visibles = AccesoTiempoReal::eventosVisibles($request->user());

        $afterId = (int) $request->integer('after_id', 0);
        $mesaId = $request->integer('mesa_id') ?: null;
        $eventKey = $request->string('event_key')->trim()->toString();

        return response()->stream(function () use ($visibles, $afterId, $mesaId, $eventKey): void {
            ignore_user_abort(true);
            set_time_limit(0);

            echo "retry: 3000\n\n";
            @ob_flush();
            @flush();

            $lastId = $afterId;

            while (! connection_aborted()) {
                $events = (clone $visibles)
                    ->when($lastId > 0, fn ($query) => $query->where('id', '>', $lastId))
                    ->when($mesaId, fn ($query) => $query->where('mesa_id', $mesaId))
                    ->when($eventKey !== '', fn ($query) => $query->where('event_key', $eventKey))
                    ->orderBy('id')
                    ->limit(50)
                    ->get();

                foreach ($events as $event) {
                    $lastId = $event->id;
                    echo 'id: '.$event->id."\n";
                    echo 'event: '.$event->event_key."\n";
                    echo 'data: '.json_encode($event->toRealtimeArray(), JSON_UNESCAPED_UNICODE)."\n\n";
                }

                if ($events->isEmpty()) {
                    echo ": ping\n\n";
                }

                @ob_flush();
                @flush();
                sleep(2);
            }
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    public function eventos(Request $request)
    {
        $afterId = $request->integer('after_id') ?: 0;
        $mesaId = $request->integer('mesa_id') ?: null;
        $eventKey = $request->string('event_key')->trim()->toString();

        $events = AccesoTiempoReal::eventosVisibles($request->user())
            ->when($afterId > 0, fn ($query) => $query->where('id', '>', $afterId))
            ->when($mesaId, fn ($query) => $query->where('mesa_id', $mesaId))
            ->when($eventKey !== '', fn ($query) => $query->where('event_key', $eventKey))
            ->orderBy('id')
            ->limit(200)
            ->get();

        return response()->json([
            'data' => $events->map(fn (RealtimeEvent $event) => $event->toRealtimeArray())->values(),
            'last_id' => $events->last()?->id,
        ]);
    }
}
