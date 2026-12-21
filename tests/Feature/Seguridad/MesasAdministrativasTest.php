<?php

namespace Tests\Feature\Seguridad;

use App\Models\Producto;
use App\Models\ProductoXFactura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Mesas administrativas: acceso solo para administración, con contraseña
 * verificada en el servidor y sin manipulación de ítems de otras mesas.
 */
class MesasAdministrativasTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->abrirCaja();
    }

    private function producto(): Producto
    {
        return Producto::create(['nombre' => 'Arepa', 'precio' => 5000, 'categoria' => 'comida']);
    }

    public function test_cocina_y_mesero_no_acceden_a_mesa_administrativa(): void
    {
        $mesa = $this->mesaAdministrativa();
        $producto = $this->producto();

        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol));

            $this->assertDenegadoWeb($this->get("/admin/mesas/{$mesa->id}/pedido"));
            $this->assertDenegadoWeb($this->post("/admin/mesas/{$mesa->id}/pedido/add", ['producto_id' => $producto->id, 'cantidad' => 1]));
            $this->postJson("/admin/mesas/{$mesa->id}/verify-password", ['password' => 'clave-mesa-admin'])->assertForbidden();
        }

        $this->assertDatabaseCount('facturas', 0);
    }

    public function test_cocina_y_mesero_no_ven_mesas_administrativas_en_listados(): void
    {
        $this->mesaNormal();
        $this->mesaAdministrativa();

        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->get('/admin/mesas')->assertOk()->assertSee('Mesa 1')->assertDontSee('Reservado Gerencia');
            $this->get('/admin/dashboard')->assertOk()->assertDontSee('Reservado Gerencia');
        }

        $this->actingAs($this->admin())->get('/admin/mesas')->assertOk()->assertSee('Reservado Gerencia');
    }

    public function test_admin_debe_verificar_la_contrasena_en_el_servidor(): void
    {
        $mesa = $this->mesaAdministrativa();
        $this->actingAs($this->admin());

        // Sin verificar: acceso directo por URL bloqueado
        $this->get("/admin/mesas/{$mesa->id}/pedido")
            ->assertRedirect(route('admin.mesas'))
            ->assertSessionHas('acceso_denegado');

        // Contraseña incorrecta
        $this->postJson("/admin/mesas/{$mesa->id}/verify-password", ['password' => 'incorrecta'])
            ->assertForbidden()->assertJson(['success' => false]);
        $this->get("/admin/mesas/{$mesa->id}/pedido")->assertRedirect(route('admin.mesas'));

        // Contraseña no textual (manipulación del payload)
        $this->postJson("/admin/mesas/{$mesa->id}/verify-password", ['password' => ['clave-mesa-admin']])
            ->assertForbidden();

        // Contraseña correcta: queda desbloqueada en la sesión
        $this->postJson("/admin/mesas/{$mesa->id}/verify-password", ['password' => 'clave-mesa-admin'])
            ->assertOk()->assertJson(['success' => true]);
        $this->get("/admin/mesas/{$mesa->id}/pedido")->assertOk();
    }

    public function test_mesa_administrativa_sin_contrasena_es_accesible_para_admin(): void
    {
        $mesa = $this->mesaAdministrativa(null);

        $this->actingAs($this->admin())->get("/admin/mesas/{$mesa->id}/pedido")->assertOk();
        $this->assertDenegadoWeb($this->actingAs($this->mesero())->get("/admin/mesas/{$mesa->id}/pedido"));
    }

    public function test_verificacion_de_contrasena_limita_intentos(): void
    {
        $mesa = $this->mesaAdministrativa();
        $this->actingAs($this->admin());

        for ($i = 0; $i < 5; $i++) {
            $this->postJson("/admin/mesas/{$mesa->id}/verify-password", ['password' => "mala-{$i}"])->assertForbidden();
        }

        $this->postJson("/admin/mesas/{$mesa->id}/verify-password", ['password' => 'clave-mesa-admin'])
            ->assertStatus(429);
    }

    public function test_no_se_pueden_manipular_items_de_otra_mesa(): void
    {
        $admin = $this->admin();
        $mesaAdmin = $this->mesaAdministrativa(null);
        $mesaNormal = $this->mesaNormal();
        $producto = $this->producto();

        $this->actingAs($admin)->post("/admin/mesas/{$mesaAdmin->id}/pedido/add", ['producto_id' => $producto->id, 'cantidad' => 1]);
        $item = ProductoXFactura::firstOrFail();

        // Un mesero usa su mesa normal en la URL para tocar el ítem de la mesa administrativa
        $this->actingAs($this->mesero());
        $this->delete("/admin/mesas/{$mesaNormal->id}/pedido/item/{$item->id}")->assertNotFound();
        $this->post("/admin/mesas/{$mesaNormal->id}/pedido/item/{$item->id}/update", ['cantidad' => 99])->assertNotFound();
        $this->post("/admin/mesas/{$mesaNormal->id}/pedido/item/{$item->id}/petaco-items", ['items' => []])->assertNotFound();

        $this->assertDatabaseHas('productosxfactura', ['id' => $item->id, 'cantidad' => 1]);
    }
}
