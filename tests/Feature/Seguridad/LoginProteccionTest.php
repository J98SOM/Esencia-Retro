<?php

namespace Tests\Feature\Seguridad;

use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Protección del inicio de sesión (web y API): tipo y longitud del correo antes de
 * la validación de formato (bail), tope por IP antes de validar, límite existente
 * por correo + IP, usuarios legítimos que comparten la red del bar e IP detrás del
 * proxy de Railway.
 */
class LoginProteccionTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private const CLAVE = 'clave-de-prueba-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    private function usuarioConClave(string $rol): \App\Models\User
    {
        $usuario = $this->usuario($rol);
        $usuario->forceFill(['password' => bcrypt(self::CLAVE)])->save();

        return $usuario;
    }

    /** Correo de $largo caracteres con formato válido salvo por la longitud. */
    private function correoLargo(int $largo): string
    {
        return str_repeat('a', $largo - strlen('@example.com')).'@example.com';
    }

    private function mensajesWebDelCorreo(\Illuminate\Testing\TestResponse $respuesta): array
    {
        $respuesta->assertSessionHasErrors("email");
        $errores = session('errors');

        return match (true) {
            $errores instanceof \Illuminate\Support\ViewErrorBag => $errores->get('email'),
            is_array($errores) => (array) ($errores['email'] ?? []),
            default => [],
        };
    }

    // ---------------------------------------------------------------- validación

    public function test_web_correo_que_no_es_texto_se_rechaza_sin_error_500(): void
    {
        $this->from('/')->post('/login', ['email' => ['a@example.com'], 'password' => 'x'])
            ->assertRedirect('/')
            ->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_web_contrasena_que_no_es_texto_se_rechaza_sin_error_500(): void
    {
        $usuario = $this->usuarioConClave('admin');

        $this->from('/')->post('/login', ['email' => $usuario->email, 'password' => [self::CLAVE]])
            ->assertRedirect('/')
            ->assertSessionHasErrors('password');
        $this->assertGuest();
    }

    public function test_web_correo_demasiado_largo_se_detiene_en_la_longitud(): void
    {
        // Mensaje que produce la regla de formato, para comprobar que NO se ejecuta
        $mensajeFormato = $this->mensajesWebDelCorreo($this->from('/')->post('/login', ['email' => 'no-es-un-correo', 'password' => 'x']))[0];

        $mensajes = $this->mensajesWebDelCorreo($this->from('/')->post('/login', ['email' => $this->correoLargo(256).'ñ', 'password' => 'x']));

        $this->assertCount(1, $mensajes, 'bail: solo debe quedar el error de longitud');
        $this->assertNotSame($mensajeFormato, $mensajes[0]);
        $this->assertStringContainsString('255', $mensajes[0]);
        $this->assertGuest();
    }

    public function test_web_correo_largo_y_valido_sigue_permitido(): void
    {
        // 64 caracteres de usuario (máximo RFC) y dominio largo: 200 caracteres en total
        $correo = str_repeat('u', 64).'@'.str_repeat('d', 40).'.'.str_repeat('e', 40).'.'.str_repeat('f', 40).'.'.str_repeat('g', 8).'.com';
        $this->assertSame(200, strlen($correo));
        $usuario = $this->usuarioConClave('admin');
        $usuario->forceFill(['email' => $correo])->save();

        $this->post('/login', ['email' => $usuario->email, 'password' => self::CLAVE])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertAuthenticatedAs($usuario);
    }

    public function test_api_correo_que_no_es_texto_responde_422_y_no_500(): void
    {
        $this->postJson('/api/login', ['email' => ['a@example.com'], 'password' => 'x'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->postJson('/api/login', ['email' => 'a@example.com', 'password' => ['x']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_api_correo_demasiado_largo_se_detiene_en_la_longitud(): void
    {
        $respuesta = $this->postJson('/api/login', ['email' => $this->correoLargo(5000), 'password' => 'x'])
            ->assertStatus(422);

        $this->assertCount(1, $respuesta->json('errors.email'));
        $this->assertStringContainsString('255', $respuesta->json('errors.email.0'));
    }

    // ---------------------------------------------------------------- tope por IP

    public function test_web_tope_por_ip_se_aplica_antes_de_validar(): void
    {
        // Un atacante cambia de correo en cada intento: el límite por correo no lo frena
        for ($i = 0; $i < AppServiceProvider::LOGIN_INTENTOS_POR_IP; $i++) {
            $this->from('/')->post('/login', ['email' => "intruso{$i}@example.com", 'password' => 'x'])
                ->assertSessionHasErrors('email');
        }

        // El siguiente se corta antes de validar: ni siquiera un correo enorme llega a la validación
        $bloqueo = $this->from('/')->post('/login', ['email' => $this->correoLargo(5000), 'password' => 'x'])
            ->assertRedirect(route('login'));
        $mensajes = $this->mensajesWebDelCorreo($bloqueo);
        $this->assertCount(1, $mensajes);
        $this->assertStringContainsString('desde esta red', $mensajes[0]);
        $this->assertGuest();
    }

    public function test_api_tope_por_ip_se_aplica_antes_de_validar(): void
    {
        for ($i = 0; $i < AppServiceProvider::LOGIN_INTENTOS_POR_IP; $i++) {
            $this->postJson('/api/login', ['email' => "intruso{$i}@example.com", 'password' => 'x'])->assertStatus(401);
        }

        $this->postJson('/api/login', ['email' => $this->correoLargo(5000), 'password' => 'x'])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'desde esta red'));
    }

    public function test_tope_de_una_ip_no_afecta_a_otra_ip(): void
    {
        $usuario = $this->usuarioConClave('mesero');

        for ($i = 0; $i <= AppServiceProvider::LOGIN_INTENTOS_POR_IP; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
                ->postJson('/api/login', ['email' => "intruso{$i}@example.com", 'password' => 'x']);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->postJson('/api/login', ['email' => $usuario->email, 'password' => self::CLAVE])->assertStatus(429);

        // El bar (otra IP) entra con normalidad
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->postJson('/api/login', ['email' => $usuario->email, 'password' => self::CLAVE])->assertOk();
    }

    // ------------------------------------------- usuarios legítimos de la misma red

    public function test_personal_que_comparte_la_red_del_bar_puede_iniciar_sesion(): void
    {
        // Inicio de turno: 12 personas desde la misma IP pública, con un error de clave cada una
        $personal = collect(range(1, 12))->map(fn ($i) => $this->usuarioConClave($i % 3 === 0 ? 'cocina' : 'mesero'));

        foreach ($personal as $usuario) {
            $this->from('/')->post('/login', ['email' => $usuario->email, 'password' => 'equivocada'])
                ->assertSessionHasErrors('email');
            $this->from('/')->post('/login', ['email' => $usuario->email, 'password' => self::CLAVE])
                ->assertRedirect(route('admin.mesas'));
            $this->assertAuthenticatedAs($usuario);
            $this->post('/logout');
        }
    }

    public function test_bloqueo_por_correo_de_un_usuario_no_bloquea_a_sus_companeros(): void
    {
        $bloqueado = $this->usuarioConClave('mesero');
        $companero = $this->usuarioConClave('cocina');

        for ($i = 0; $i < 6; $i++) {
            $r = $this->from('/')->post('/login', ['email' => $bloqueado->email, 'password' => 'equivocada']);
        }
        $this->assertStringContainsString('Demasiados intentos', $this->mensajesWebDelCorreo($r)[0]);

        // Misma IP, otro correo: entra
        $this->post('/login', ['email' => $companero->email, 'password' => self::CLAVE])
            ->assertRedirect(route('admin.mesas'));
        $this->assertAuthenticatedAs($companero);
    }

    // -------------------------------------------------------- IP detrás del proxy

    public function test_fuera_de_railway_la_ip_sale_del_proxy_inmediato(): void
    {
        // Proxy estándar (REMOTE_ADDR) que agrega la IP real al final de X-Forwarded-For:
        // lo que el cliente ponga antes en esa cabecera no cambia su IP.
        config(['app.confiar_x_real_ip' => false]);
        $proxy = ['REMOTE_ADDR' => '10.0.0.5'];

        for ($i = 0; $i < AppServiceProvider::LOGIN_INTENTOS_POR_IP; $i++) {
            $this->withServerVariables($proxy)
                ->withHeader('X-Forwarded-For', "192.0.2.{$i}, 203.0.113.99")
                ->postJson('/api/login', ['email' => "intruso{$i}@example.com", 'password' => 'x'])
                ->assertStatus(401);
        }

        // Sigue siendo 203.0.113.99 aunque falsee otra IP delante: bloqueado
        $this->withServerVariables($proxy)
            ->withHeader('X-Forwarded-For', '192.0.2.250, 203.0.113.99')
            ->postJson('/api/login', ['email' => 'otro@example.com', 'password' => 'x'])
            ->assertStatus(429);

        // Otro cliente detrás del mismo proxy no queda afectado
        $this->withServerVariables($proxy)
            ->withHeader('X-Forwarded-For', '203.0.113.100')
            ->postJson('/api/login', ['email' => 'otro@example.com', 'password' => 'x'])
            ->assertStatus(401);
    }

    public function test_en_railway_los_limites_usan_x_real_ip_y_no_x_forwarded_for(): void
    {
        // En Railway, un X-Forwarded-For enviado por el cliente hacía variar la IP en
        // cada petición. Con X-Real-IP (fijada por el proxy de Railway) no hay escape.
        config(['app.confiar_x_real_ip' => true]);
        $proxy = ['REMOTE_ADDR' => '10.0.0.5'];

        for ($i = 0; $i < AppServiceProvider::LOGIN_INTENTOS_POR_IP; $i++) {
            $this->withServerVariables($proxy)
                ->withHeaders(['X-Real-IP' => '203.0.113.50', 'X-Forwarded-For' => "192.0.2.{$i}"])
                ->postJson('/api/login', ['email' => "intruso{$i}@example.com", 'password' => 'x'])
                ->assertStatus(401);
        }

        $this->withServerVariables($proxy)
            ->withHeaders(['X-Real-IP' => '203.0.113.50', 'X-Forwarded-For' => '198.51.100.1'])
            ->postJson('/api/login', ['email' => 'otro@example.com', 'password' => 'x'])
            ->assertStatus(429);

        // Otro cliente (otra X-Real-IP) detrás del mismo proxy entra con normalidad
        $usuario = $this->usuarioConClave('mesero');
        $this->withServerVariables($proxy)
            ->withHeaders(['X-Real-IP' => '203.0.113.60', 'X-Forwarded-For' => '198.51.100.1'])
            ->postJson('/api/login', ['email' => $usuario->email, 'password' => self::CLAVE])
            ->assertOk();
    }

    public function test_en_railway_el_limite_por_correo_del_login_web_usa_x_real_ip(): void
    {
        config(['app.confiar_x_real_ip' => true]);
        $usuario = $this->usuarioConClave('admin');

        for ($i = 0; $i < 5; $i++) {
            $this->withHeaders(['X-Real-IP' => '203.0.113.70', 'X-Forwarded-For' => "192.0.2.{$i}"])
                ->from('/')->post('/login', ['email' => $usuario->email, 'password' => 'incorrecta']);
        }

        // Cambiar X-Forwarded-For no evita el bloqueo, ni siquiera con la clave correcta
        $r = $this->withHeaders(['X-Real-IP' => '203.0.113.70', 'X-Forwarded-For' => '192.0.2.99'])
            ->from('/')->post('/login', ['email' => $usuario->email, 'password' => self::CLAVE]);
        $this->assertStringContainsString('Demasiados intentos', $this->mensajesWebDelCorreo($r)[0]);
        $this->assertGuest();
    }

    public function test_fuera_de_railway_x_real_ip_se_ignora(): void
    {
        // Sin el proxy de Railway, X-Real-IP la pondría el propio cliente: no se usa
        config(['app.confiar_x_real_ip' => false]);

        for ($i = 0; $i < AppServiceProvider::LOGIN_INTENTOS_POR_IP; $i++) {
            $this->withHeader('X-Real-IP', "192.0.2.{$i}")
                ->postJson('/api/login', ['email' => "intruso{$i}@example.com", 'password' => 'x'])
                ->assertStatus(401);
        }

        $this->withHeader('X-Real-IP', '192.0.2.250')
            ->postJson('/api/login', ['email' => 'otro@example.com', 'password' => 'x'])
            ->assertStatus(429);
    }
}
