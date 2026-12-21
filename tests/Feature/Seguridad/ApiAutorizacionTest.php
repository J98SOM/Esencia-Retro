<?php

namespace Tests\Feature\Seguridad;

use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * La API exige autenticación y además el permiso del rol (no basta con tener token).
 */
class ApiAutorizacionTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    public function test_api_sin_autenticacion_responde_401(): void
    {
        foreach (['/api/me', '/api/users', '/api/roles', '/api/mesas', '/api/productos', '/api/inventarios',
            '/api/kitchen/orders', '/api/alquiler', '/api/caja', '/api/realtime/events'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
        $this->getJson('/api/realtime/stream')->assertUnauthorized();
    }

    /** url => [admin, cocina, mesero] */
    public static function lecturas(): array
    {
        return [
            'usuarios' => ['/api/users', true, false, false],
            'roles' => ['/api/roles', true, false, false],
            'mesas' => ['/api/mesas', true, true, true],
            'productos' => ['/api/productos', true, true, true],
            'inventarios' => ['/api/inventarios', true, false, false],
            'cocina' => ['/api/kitchen/orders', true, true, false],
            'alquiler' => ['/api/alquiler', true, false, false],
            'caja' => ['/api/caja', true, true, false],
            'eventos realtime' => ['/api/realtime/events', true, true, true],
        ];
    }

    #[DataProvider('lecturas')]
    public function test_lecturas_api_segun_rol(string $url, bool $admin, bool $cocina, bool $mesero): void
    {
        foreach (['admin' => $admin, 'cocina' => $cocina, 'mesero' => $mesero] as $rol => $permitido) {
            Sanctum::actingAs($this->usuario($rol));
            $respuesta = $this->getJson($url);

            $permitido ? $respuesta->assertOk() : $respuesta->assertForbidden();
        }
    }

    public function test_cocina_y_mesero_no_escriben_mesas_productos_ni_inventario_por_api(): void
    {
        $mesa = $this->mesaNormal();
        $producto = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $insumo = Inventario::create([
            'nombre' => 'Pan', 'stock_inicial' => 20, 'stock_minimo' => 5,
            'unidad_medida' => 'und', 'descuento_inventario' => 1,
        ]);

        foreach (['cocina', 'mesero'] as $rol) {
            Sanctum::actingAs($this->usuario($rol));

            $this->postJson('/api/mesas', ['nombre' => 'Mesa Hack', 'capacidad' => 2])->assertForbidden();
            $this->putJson("/api/mesas/{$mesa->id}", ['nombre' => 'Hack'])->assertForbidden();
            $this->deleteJson("/api/mesas/{$mesa->id}")->assertForbidden();

            $this->postJson('/api/productos', ['nombre' => 'Hack', 'precio' => 1])->assertForbidden();
            $this->putJson("/api/productos/{$producto->id}", ['precio' => 1])->assertForbidden();
            $this->deleteJson("/api/productos/{$producto->id}")->assertForbidden();

            $this->postJson('/api/inventarios', ['nombre' => 'Hack'])->assertForbidden();
            $this->putJson("/api/inventarios/{$insumo->id}", ['stock_inicial' => 999])->assertForbidden();
            $this->deleteJson("/api/inventarios/{$insumo->id}")->assertForbidden();
        }

        $this->assertDatabaseCount('mesas', 1);
        $this->assertDatabaseHas('mesas', ['id' => $mesa->id, 'nombre' => 'Mesa 1']);
        $this->assertDatabaseHas('productos', ['id' => $producto->id, 'precio' => 8000]);
        $this->assertDatabaseHas('inventarios', ['id' => $insumo->id, 'stock_inicial' => 20]);
    }

    public function test_mesero_no_opera_caja_ni_alquiler_por_api(): void
    {
        $evento = $this->facturaAlquiler();
        $pos = $this->facturaPos($this->mesaNormal());
        Sanctum::actingAs($this->mesero());

        $this->postJson('/api/caja', ['invoice' => ['tipo' => 'pos', 'items' => []]])->assertForbidden();
        $this->putJson("/api/caja/{$pos->id}", ['invoice' => ['factura_id' => $pos->id]])->assertForbidden();
        $this->deleteJson("/api/caja/{$pos->id}")->assertForbidden();
        $this->postJson('/api/alquiler', ['tipo' => 'evento'])->assertForbidden();
        $this->deleteJson("/api/alquiler/{$evento->id}")->assertForbidden();
        $this->postJson("/api/kitchen/orders/{$pos->id}/status", ['estatus' => 'listo'])->assertForbidden();

        $this->assertDatabaseCount('facturas', 2);
    }

    public function test_cocina_no_elimina_facturas_ni_gestiona_alquiler_por_api(): void
    {
        $evento = $this->facturaAlquiler();
        $pos = $this->facturaPos();
        Sanctum::actingAs($this->cocina());

        $this->deleteJson("/api/caja/{$pos->id}")->assertForbidden();
        $this->getJson("/api/alquiler/{$evento->id}")->assertForbidden();
        $this->deleteJson("/api/alquiler/{$evento->id}")->assertForbidden();
        $this->getJson("/api/alquiler/{$evento->id}/pdf")->assertForbidden();

        $this->assertDatabaseCount('facturas', 2);
    }

    public function test_mesero_no_ve_mesas_administrativas_por_api(): void
    {
        $normal = $this->mesaNormal();
        $admin = $this->mesaAdministrativa();
        Sanctum::actingAs($this->mesero());

        $ids = collect($this->getJson('/api/mesas')->assertOk()->json())->pluck('id');
        $this->assertTrue($ids->contains($normal->id));
        $this->assertFalse($ids->contains($admin->id));

        $this->getJson("/api/mesas/{$admin->id}")->assertNotFound();
        $this->getJson("/api/mesas/{$normal->id}")->assertOk();
    }

    public function test_realtime_stream_exige_rol_valido(): void
    {
        $token = $this->usuario(null)->createToken('prueba')->plainTextToken;
        $this->getJson('/api/realtime/stream?token='.urlencode($token))->assertForbidden();
        $this->getJson('/api/realtime/stream?token=token-invalido')->assertUnauthorized();
    }
}
