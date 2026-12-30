<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\URL;
use App\Models\ProductoXFactura;
use App\Models\PetacoProducto;
use App\Observers\ProductoXFacturaObserver;
use App\Observers\PetacoProductoObserver;
use App\Models\User;
use App\Support\Permisos;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use App\Support\Seguridad\IpCliente;
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends ServiceProvider
{
    /** Intentos de inicio de sesión por minuto desde una misma IP (web y API). */
    public const LOGIN_INTENTOS_POR_IP = 30;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ProductoXFactura::observe(ProductoXFacturaObserver::class);
        PetacoProducto::observe(PetacoProductoObserver::class);

        $this->registrarAutorizacion();
        $this->registrarLimitesDeIntentos();

        // La columna mesas.es_admin la crea la migración 2026_07_28_064040_add_admin_fields_to_mesas_table
        // (antes se comprobaba y modificaba el esquema en cada arranque: dos consultas a
        // information_schema por petición y un ALTER TABLE implícito fuera de las migraciones).

        // Obligar a usar HTTPS en producción
        if (config('app.env') === 'production') {
            URL::forceScheme('https');
        }
    }

    /**
     * Registra cada habilidad de la matriz de permisos como Gate.
     * Un usuario sin rol reconocido no obtiene ninguna habilidad.
     */
    private function registrarAutorizacion(): void
    {
        foreach (Permisos::MAPA as $habilidad => $roles) {
            Gate::define($habilidad, fn (User $user) => $user->tieneRol(...$roles));
        }
    }

    /**
     * Límites de intentos para autenticación y verificación de contraseñas.
     */
    private function registrarLimitesDeIntentos(): void
    {
        // Login API: 5 intentos por minuto por email + IP. El correo puede llegar con
        // cualquier tipo (p. ej. un arreglo): solo se usa si es texto y recortado.
        RateLimiter::for('login', function (Request $request) {
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(mb_substr($email, 0, 255)) : '';

            return Limit::perMinute(5)->by($email.'|'.IpCliente::de($request));
        });

        // Login web y API: tope por IP que se aplica ANTES de validar el correo, para
        // que nadie pueda forzar validaciones costosas cambiando de correo en cada
        // intento. Es holgado (30/min) porque el personal del bar comparte la misma
        // IP pública; el límite fino sigue siendo el de 5/min por correo + IP.
        RateLimiter::for('login-ip', function (Request $request) {
            return Limit::perMinute(self::LOGIN_INTENTOS_POR_IP)
                ->by('login-ip|'.IpCliente::de($request))
                ->response(function (Request $request, array $headers) {
                    $segundos = (int) ($headers['Retry-After'] ?? 60);
                    $mensaje = "Demasiados intentos de inicio de sesión desde esta red. Intenta de nuevo en {$segundos} segundos.";

                    if ($request->expectsJson()) {
                        return response()->json(['message' => $mensaje], 429, $headers);
                    }

                    return redirect()->route('login')->withErrors(['email' => $mensaje])->withHeaders($headers);
                });
        });

        // Verificación de contraseña de mesas administrativas: 5 por minuto por usuario y mesa.
        RateLimiter::for('mesa-password', function (Request $request) {
            return Limit::perMinute(5)->by(($request->user()?->id ?? IpCliente::de($request)).'|'.$request->route('id'));
        });
    }
}
