<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

/*
| Canales de difusión (Pusher).
|
| "pedidos" es privado (el cliente se suscribe a "private-pedidos"): solo
| usuarios autenticados con un rol que tenga "realtime.ver" (admin, cocina,
| mesero) reciben las notificaciones de pedidos. Sustituye al antiguo canal
| público "pedidos-canal", al que podía suscribirse cualquiera con la clave
| pública de Pusher.
*/
Broadcast::channel('pedidos', fn (User $user) => Gate::forUser($user)->allows('realtime.ver'));
