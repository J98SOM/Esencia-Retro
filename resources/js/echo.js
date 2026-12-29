// Conexión con Pusher (canal privado "pedidos"). Fase 06: este módulo se descarga solo en las
// pantallas que se suscriben al tiempo real (ver tiempo-real.js); antes Echo y Pusher se
// inicializaban en todas las páginas. Misma configuración que tenía bootstrap.js.
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

export function crearEcho() {
    window.Pusher = Pusher;

    return new Echo({
        broadcaster: 'pusher',
        key: import.meta.env.VITE_PUSHER_APP_KEY,
        cluster: import.meta.env.VITE_PUSHER_APP_CLUSTER ?? 'mt1',
        wsHost: import.meta.env.VITE_PUSHER_HOST ?? `ws-${import.meta.env.VITE_PUSHER_APP_CLUSTER}.pusher.com`,
        wsPort: import.meta.env.VITE_PUSHER_PORT ?? 80,
        wssPort: import.meta.env.VITE_PUSHER_PORT ?? 443,
        forceTLS: (import.meta.env.VITE_PUSHER_SCHEME ?? 'https') === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}
