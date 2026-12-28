<?php

namespace App\Support\Seguridad;

use Illuminate\Http\Request;

/**
 * IP del cliente para los límites de intentos.
 *
 * En Railway, X-Forwarded-For no es fiable para esto: si el cliente envía esa
 * cabecera, la IP que resuelve Laravel cambia en cada petición y los límites se
 * pueden esquivar (comprobado en Testing el 2026-12-28). Railway documenta
 * X-Real-IP como la cabecera que identifica al cliente, y su proxy la fija en
 * cada petición; por eso, solo cuando la aplicación corre en Railway, se usa
 * X-Real-IP. En cualquier otro entorno se usa $request->ip().
 */
final class IpCliente
{
    public static function de(Request $request): string
    {
        if (config('app.confiar_x_real_ip')) {
            $real = trim((string) $request->headers->get('X-Real-IP', ''));
            if (filter_var($real, FILTER_VALIDATE_IP) !== false) {
                return $real;
            }
        }

        return (string) $request->ip();
    }
}
