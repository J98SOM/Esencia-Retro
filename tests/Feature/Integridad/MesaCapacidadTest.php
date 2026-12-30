<?php

namespace Tests\Feature\Integridad;

use App\Models\Mesa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Cierre de la fase 07: registrar una mesa sin capacidad devolvía 500 porque la
 * validación web la aceptaba nula y la columna mesas.capacidad es NOT NULL sin valor
 * por defecto. Ahora es obligatoria (entero de 1 al máximo de la columna), también
 * en las mesas administrativas, y nunca se inventa un valor.
 */
class MesaCapacidadTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    public static function capacidadesNoValidas(): array
    {
        return [
            'nula' => [null, 'Indica la capacidad de la mesa.'],
            'vacía' => ['', 'Indica la capacidad de la mesa.'],
            'espacios' => ['   ', 'Indica la capacidad de la mesa.'],
            'texto' => ['cuatro', 'La capacidad debe ser un número entero.'],
            'decimal' => ['2.5', 'La capacidad debe ser un número entero.'],
            'lista' => [['4'], 'La capacidad debe ser un número entero.'],
            'cero' => ['0', 'La capacidad debe ser al menos 1.'],
            'negativa' => ['-3', 'La capacidad debe ser al menos 1.'],
            'mayor que la columna' => ['4294967296', 'La capacidad no es válida.'],
        ];
    }

    public function test_sin_campo_capacidad_se_rechaza_sin_crear_mesa(): void
    {
        $respuesta = $this->actingAs($this->admin())
            ->from('/admin/mesas')
            ->post('/admin/mesas', ['nombre' => 'Mesa sin capacidad']);

        $respuesta->assertRedirect('/admin/mesas');
        $respuesta->assertSessionHasErrors(['capacidad' => 'Indica la capacidad de la mesa.']);
        $this->assertSame(0, Mesa::withoutGlobalScopes()->count());
    }

    #[DataProvider('capacidadesNoValidas')]
    public function test_capacidad_no_valida_se_rechaza_sin_crear_mesa(mixed $capacidad, string $mensaje): void
    {
        $respuesta = $this->actingAs($this->admin())
            ->from('/admin/mesas')
            ->post('/admin/mesas', ['nombre' => 'Mesa X', 'capacidad' => $capacidad]);

        $respuesta->assertRedirect('/admin/mesas');
        $respuesta->assertSessionHasErrors(['capacidad' => $mensaje]);
        $this->assertSame(0, Mesa::withoutGlobalScopes()->count());
    }

    public function test_mesa_administrativa_tambien_exige_capacidad(): void
    {
        $respuesta = $this->actingAs($this->admin())
            ->from('/admin/mesas')
            ->post('/admin/mesas', ['nombre' => 'Gerencia', 'es_admin' => '1', 'password' => 'clave-ficticia']);

        $respuesta->assertSessionHasErrors(['capacidad' => 'Indica la capacidad de la mesa.']);
        $this->assertSame(0, Mesa::withoutGlobalScopes()->count());
    }

    public function test_el_mensaje_se_muestra_en_la_pantalla_y_conserva_lo_escrito(): void
    {
        $this->actingAs($this->admin())
            ->from('/admin/mesas')
            ->followingRedirects()
            ->post('/admin/mesas', ['nombre' => 'Terraza 9', 'capacidad' => ''])
            ->assertOk()
            ->assertSee('Indica la capacidad de la mesa.')
            ->assertSee('value="Terraza 9"', false);
    }

    public function test_el_formulario_exige_la_capacidad_en_el_navegador(): void
    {
        $html = $this->actingAs($this->admin())->get('/admin/mesas')->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/<input name="capacidad" type="number" required min="1" max="4294967295" step="1"/',
            $html
        );
    }

    public function test_capacidad_valida_crea_la_mesa(): void
    {
        $this->actingAs($this->admin())
            ->post('/admin/mesas', ['nombre' => 'Terraza 1', 'capacidad' => '6'])
            ->assertRedirect(route('admin.mesas'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Mesa registrada correctamente.');

        $mesa = Mesa::sole();
        $this->assertSame('Terraza 1', $mesa->nombre);
        $this->assertSame(6, $mesa->capacidad);
        $this->assertFalse((bool) $mesa->es_admin);
        $this->assertNull($mesa->password);
    }

    public function test_capacidad_valida_sin_nombre_usa_el_siguiente_numero(): void
    {
        Mesa::create(['nombre' => 'Mesa 3', 'capacidad' => 2, 'es_admin' => false]);

        $this->actingAs($this->admin())
            ->post('/admin/mesas', ['capacidad' => '1'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Mesa::where('nombre', 'Mesa 4')->where('capacidad', 1)->count());
    }

    public function test_capacidad_maxima_de_la_columna_se_acepta(): void
    {
        $this->actingAs($this->admin())
            ->post('/admin/mesas', ['nombre' => 'Salón', 'capacidad' => '4294967295'])
            ->assertSessionHasNoErrors();

        $this->assertSame(4294967295, Mesa::sole()->capacidad);
    }

    public function test_mesa_administrativa_valida_guarda_la_clave_cifrada(): void
    {
        $this->actingAs($this->admin())
            ->post('/admin/mesas', ['nombre' => 'Gerencia', 'capacidad' => '8', 'es_admin' => '1', 'password' => 'clave-ficticia'])
            ->assertSessionHasNoErrors();

        $mesa = Mesa::sole();
        $this->assertTrue((bool) $mesa->es_admin);
        $this->assertSame(8, $mesa->capacidad);
        $this->assertTrue(Hash::check('clave-ficticia', $mesa->password));
    }

    public function test_sin_permiso_sigue_denegado_antes_de_validar(): void
    {
        $this->actingAs($this->mesero())
            ->post('/admin/mesas', ['nombre' => 'Mesa X'])
            ->assertSessionDoesntHaveErrors('capacidad');

        $this->assertSame(0, Mesa::withoutGlobalScopes()->count());
    }
}
