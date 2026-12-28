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

        // Auto-run schema modification to add es_admin to mesas table without migration files
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('mesas') && !\Illuminate\Support\Facades\Schema::hasColumn('mesas', 'es_admin')) {
                \Illuminate\Support\Facades\Schema::table('mesas', function ($table) {
                    $table->boolean('es_admin')->default(false);
                });
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning("Error adding es_admin column to mesas: " . $e->getMessage());
        }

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
