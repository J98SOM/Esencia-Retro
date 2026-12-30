<?php

namespace App\Http\Controllers;

use App\Support\Roles;
use App\Support\Seguridad\IpCliente;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Inicio y cierre de sesión web (sesión de Laravel). La API usa Api\AuthController.
 */
class AutenticacionController extends Controller
{
    /** Formulario de acceso; con sesión iniciada, al dashboard. */
    public function formulario()
    {
        if (Auth::check()) {
            return redirect()->route('admin.dashboard');
        }

        return view('login');
    }

    public function login(Request $request)
    {
        // Tipo y longitud antes del formato (bail): un correo enorme o que no es texto
        // se rechaza sin llegar a la validación RFC, que es la costosa.
        $credentials = $request->validate([
            'email' => ['bail', 'required', 'string', 'max:255', 'email'],
            'password' => ['bail', 'required', 'string'],
        ]);

        // Límite de intentos: 5 por minuto por email + IP
        $throttleKey = strtolower($credentials['email']).'|'.IpCliente::de($request);
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $segundos = RateLimiter::availableIn($throttleKey);

            return back()->onlyInput('email')->withErrors([
                'email' => "Demasiados intentos de inicio de sesión. Intenta de nuevo en {$segundos} segundos.",
            ]);
        }

        if (Auth::attempt($credentials)) {
            RateLimiter::clear($throttleKey);
            $user = Auth::user();

            // Denegación por defecto: un usuario sin rol reconocido no puede iniciar sesión
            if ($user->rolNormalizado() === null) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return back()->onlyInput('email')->withErrors([
                    'email' => 'Tu usuario no tiene un rol autorizado. Contacta al administrador.',
                ]);
            }

            $request->session()->regenerate();

            // Pantalla inicial según el rol
            $routeMap = [
                Roles::ADMIN => 'admin.dashboard',
                Roles::MESERO => 'admin.mesas',
                Roles::COCINA => 'admin.mesas',
            ];

            return redirect()->route($routeMap[$user->rolNormalizado()]);
        }

        RateLimiter::hit($throttleKey, 60);

        return back()->onlyInput('email')->withErrors([
            'email' => 'Las credenciales no coinciden con nuestros registros.',
        ]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /** /dashboard (compatibilidad): redirige a /admin/dashboard. */
    public function irAlDashboard()
    {
        return redirect()->route('admin.dashboard');
    }
}
