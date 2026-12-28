<?php

namespace App\Events;

use App\Models\Mesa;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PedidoActualizado implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $mesaId;
    public $message;
    public $tipoCambio;

    /** Identificador único del evento: el navegador descarta los repetidos. */
    public $eventoId;

    /**
     * Create a new event instance.
     */
    public function __construct($mesaId, $message = null, $tipoCambio = 'actualizado')
    {
        $this->mesaId = $mesaId;
        $this->tipoCambio = $tipoCambio;
        $this->eventoId = (string) \Illuminate\Support\Str::uuid();

        // El canal lo reciben todos los roles operativos: la actividad de una mesa
        // administrativa no se describe (productos, nombre de mesa) en el mensaje.
        $esMesaAdministrativa = $mesaId && Mesa::whereKey($mesaId)->where('es_admin', true)->exists();
        $this->message = $esMesaAdministrativa ? null : $message;
    }

    /**
     * Canal privado "pedidos" (private-pedidos), autorizado en routes/channels.php.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('pedidos'),
        ];
    }

    /**
     * Get the data to broadcast.
     */
    public function broadcastWith(): array
    {
        return [
            'mesaId' => $this->mesaId,
            'message' => $this->message,
            'tipoCambio' => $this->tipoCambio,
            'eventoId' => $this->eventoId,
        ];
    }

    /**
     * The event's broadcast name.
     */
    public function broadcastAs(): string
    {
        return 'pedido.actualizado';
    }
}
