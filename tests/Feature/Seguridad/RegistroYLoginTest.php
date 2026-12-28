<?php

namespace Tests\Feature\Seguridad;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Registro público deshabilitado, denegación por defecto para roles nulos o
 * desconocidos y límite de intentos de inicio de sesión.
 */
class RegistroYLoginTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private const CLAVE = 'clave-de-prueba-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        RateLimiter::clear('nadie@example.com|127.0.0.1');
    }

    private function usuarioConClave(?string $rol): User
    {
        $usuario = $this->usuario($rol);
        $usuario->forceFill(['password' => bcrypt(self::CLAVE)])->save();

        return $usuario;
    }

    public function test_registro_publico_por_api_no_existe(): void
    {
        $respuesta = $this->postJson('/api/register', [
            'name' => 'Externo', 'email' => 'externo@example.com',
            'password' => 'secreto-1234', 'password_confirmation' => 'secreto-1234',
            'role_id' => Role::where('name', 'admin')->value('id'),
        ]);

        $this->assertContains($respuesta->status(), [404, 405]);
        $this->assertDatabaseMissing('users', ['email' => 'externo@example.com']);
    }

    public function test_no_hay_rutas_de_registro(): void
    {
        $rutas = collect(app('router')->getRoutes())->map(fn ($r) => $r->uri());
        $this->assertFalse($rutas->contains(fn ($uri) => str_contains($uri, 'register')));
    }

    public function test_login_web_por_rol_redirige_a_su_pantalla(): void
    {
        $destinos = ['admin' => 'admin.dashboard', 'cocina' => 'admin.mesas', 'mesero' => 'admin.mesas'];

        foreach ($destinos as $rol => $ruta) {
            $usuario = $this->usuarioConClave($rol);
            $this->post('/login', ['email' => $usuario->email, 'password' => self::CLAVE])
                ->assertRedirect(route($ruta));
            $this->assertAuthenticatedAs($usuario);
            $this->post('/logout');
        }
    }

    public function test_login_web_rechaza_usuario_sin_rol_o_con_rol_desconocido(): void
    {
        foreach ([null, 'supervisor'] as $rol) {
            $usuario = $this->usuarioConClave($rol);
            $this->from('/')->post('/login', ['email' => $usuario->email, 'password' => self::CLAVE])
                ->assertRedirect('/')
                ->assertSessionHasErrors('email');
            $this->assertGuest();
        }
    }

    public function test_sesion_de_usuario_sin_rol_se_cierra_al_acceder(): void
    {
        foreach ([null, 'supervisor'] as $rol) {
            $this->actingAs($this->usuario($rol))
                ->get('/admin/dashboard')
                ->assertRedirect(route('login'))
                ->assertSessionHasErrors('email');
            $this->assertGuest();
        }
    }

    public function test_api_rechaza_usuario_sin_rol_o_con_rol_desconocido(): void
    {
        $usuarios = [$this->usuarioConClave(null), $this->usuarioConClave('supervisor')];

        // Login: no se emite token
        foreach ($usuarios as $usuario) {
            $this->postJson('/api/login', ['email' => $usuario->email, 'password' => self::CLAVE])->assertForbidden();
            $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $usuario->id]);
        }

        // Con un token ya emitido (p. ej. antes de quitarle el rol): 403 en rutas con permiso
        foreach ($usuarios as $usuario) {
            Sanctum::actingAs($usuario);
            $this->getJson('/api/mesas')->assertForbidden();
            $this->getJson('/api/productos')->assertForbidden();
        }
    }

    public function test_api_login_valido_emite_token(): void
    {
        $usuario = $this->usuarioConClave('mesero');

        $this->postJson('/api/login', ['email' => $usuario->email, 'password' => self::CLAVE])
            ->assertOk()
            ->assertJsonStructure(['token', 'user']);
    }

    public function test_login_web_limita_intentos_fallidos(): void
    {
        $usuario = $this->usuarioConClave('admin');

        for ($i = 0; $i < 5; $i++) {
            $this->from('/')->post('/login', ['email' => $usuario->email, 'password' => 'incorrecta'])
                ->assertSessionHasErrors('email');
        }

        // Sexto intento, incluso con la clave correcta, queda bloqueado
        $this->from('/')->post('/login', ['email' => $usuario->email, 'password' => self::CLAVE])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringContainsString('Demasiados intentos', session('errors')->first('email'));
    }

    public function test_login_api_limita_intentos(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'nadie@example.com', 'password' => 'x'])->assertStatus(401);
        }

        $this->postJson('/api/login', ['email' => 'nadie@example.com', 'password' => 'x'])->assertStatus(429);
    }
}
