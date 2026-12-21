<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uso en rutas: ->middleware('permiso:usuarios.administrar')
 * Con varias habilidades basta con que se cumpla una.
 *
 * - Sin sesión: 401 (JSON) o redirección al login.
 * - Usuario sin rol reconocido: se le cierra la sesión web (denegación por defecto).
 * - Sin permiso: 403 JSON para AJAX/API; en web, redirección al dashboard con mensaje.
 */
class AutorizarPermiso
{
    public const MENSAJE = 'No tienes permisos para realizar esta acción.';

    public function handle(Request $request, Closure $next, string ...$habilidades): Response
    {
        $user = $request->user();

        if (! $user) {
            return self::esJson($request)
                ? response()->json(['message' => 'No autenticado.'], 401)
                : redirect()->route('login');
        }

        if ($user->rolNormalizado() === null) {
            return self::rechazarSinRol($request);
        }

        foreach ($habilidades as $habilidad) {
            if (Gate::forUser($user)->allows($habilidad)) {
                return $next($request);
            }
        }

        return self::denegar($request);
    }

    public static function denegar(Request $request, string $mensaje = self::MENSAJE): Response
    {
        if (self::esJson($request)) {
            return response()->json(['success' => false, 'message' => $mensaje], 403);
        }

        return redirect()->route('admin.dashboard')->with('acceso_denegado', $mensaje);
    }

    public static function rechazarSinRol(Request $request): Response
    {
        $mensaje = 'Tu usuario no tiene un rol autorizado. Contacta al administrador.';

        if (self::esJson($request)) {
            return response()->json(['success' => false, 'message' => $mensaje], 403);
        }

        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('login')->withErrors(['email' => $mensaje]);
    }

    private static function esJson(Request $request): bool
    {
        return $request->expectsJson() || $request->ajax() || $request->is('api/*');
    }
}
