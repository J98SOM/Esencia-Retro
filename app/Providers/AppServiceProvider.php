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
use Illuminate\Support\Facades\RateLimiter;

class AppServiceProvider extends ServiceProvider
{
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
        // Login API: 5 intentos por minuto por email + IP.
        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip());
        });

        // Verificación de contraseña de mesas administrativas: 5 por minuto por usuario y mesa.
        RateLimiter::for('mesa-password', function (Request $request) {
            return Limit::perMinute(5)->by(($request->user()?->id ?? $request->ip()).'|'.$request->route('id'));
        });
    }
}
