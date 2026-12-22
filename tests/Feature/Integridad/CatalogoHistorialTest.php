<?php

namespace Tests\Feature\Integridad;

use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04.1 - puntos 3 y 4: historial del catálogo (archivado en lugar de
 * eliminación) y validación monetaria única de productos (web y API).
 */
class CatalogoHistorialTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    private function turno(): void
    {
        $this->actingAs($this->admin())->post('/admin/caja/apertura', ['trabajador' => 'T', 'monto_inicial' => 0]);
    }

    private function agregar(Mesa $mesa, array $productos, array $componentes = [])
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => $productos, 'petaco_components' => $componentes]);
    }

    // ---- 3. Historial del catálogo ------------------------------------------

    public function test_producto_vendido_se_archiva_y_conserva_petacos_y_facturas(): void
    {
        // R3a: antes se borraban las bebidas del petaco y el ítem pagado quedaba sin producto
        $this->turno();
        $mesa = $this->mesaNormal();
        $petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'petaco']);
        $gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 3000, 'categoria' => 'bebidas']);
        $this->agregar($mesa, [$petaco->id => 1, $gaseosa->id => 1], [$petaco->id => [['producto_id' => $gaseosa->id, 'cantidad' => 2]]])->assertOk();
        $this->cobrarMesa($mesa, ['monto_efectivo' => 53000], null, [], true)->assertOk();

        $this->withHeaders(['X-Requested-With' => ''])->post("/admin/productos/{$gaseosa->id}/delete")->assertSessionHas('success');

        $this->assertNotNull($gaseosa->fresh()->archivado_at);
        $this->assertSame(1, PetacoProducto::where('producto_id', $gaseosa->id)->count());
        $this->assertSame(0, ProductoXFactura::whereNull('producto_id')->count());
        $item = ProductoXFactura::where('producto_id', $gaseosa->id)->firstOrFail();
        $this->assertSame('Gaseosa', $item->producto->nombre);
        $this->assertSame('3000.00', (string) $item->precio_unitario);

        // Ya no está disponible para nuevas ventas ni en el catálogo de pedidos
        $this->agregar($this->mesaNormal2(), [$gaseosa->id => 1])->assertStatus(422)->assertJsonFragment(['products' => ['El producto Gaseosa ya no está disponible (archivado).']]);
        $this->agregar($this->mesaNormal2(), [$petaco->id => 1], [$petaco->id => [['producto_id' => $gaseosa->id, 'cantidad' => 1]]])->assertStatus(422);
        Sanctum::actingAs($this->mesero());
        $this->assertNotContains($gaseosa->id, $this->getJson('/api/productos')->assertOk()->collect()->pluck('id')->all());

        // Restaurar lo vuelve a habilitar
        $this->actingAs($this->admin())->post("/admin/productos/{$gaseosa->id}/restaurar")->assertSessionHas('success');
        $this->assertNull($gaseosa->fresh()->archivado_at);
    }

    private function mesaNormal2(): Mesa
    {
        return Mesa::create(['nombre' => 'Mesa '.random_int(100, 999), 'capacidad' => 2, 'es_admin' => false]);
    }

    public function test_producto_sin_historial_se_elimina(): void
    {
        $this->actingAs($this->admin());
        $p = Producto::create(['nombre' => 'Nuevo', 'precio' => 1000, 'categoria' => 'comida']);
        $this->post("/admin/productos/{$p->id}/delete")->assertSessionHas('success', 'Producto eliminado correctamente.');
        $this->assertNull(Producto::find($p->id));

        Sanctum::actingAs($this->admin());
        $q = Producto::create(['nombre' => 'Otro', 'precio' => 1000, 'categoria' => 'comida']);
        $this->deleteJson("/api/productos/{$q->id}")->assertOk()->assertJson(['resultado' => 'eliminado']);
    }

    public function test_api_archiva_producto_con_historial(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->agregar($mesa, [$p->id => 1])->assertOk();
        Sanctum::actingAs($this->admin());
        $this->deleteJson("/api/productos/{$p->id}")->assertOk()->assertJson(['resultado' => 'archivado']);
        $this->assertNotNull($p->fresh()->archivado_at);
        $this->actingAs($this->admin());
        // No se pueden agregar más unidades de un producto archivado al pedido existente
        $item = ProductoXFactura::where('producto_id', $p->id)->firstOrFail();
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/update", ['cantidad' => 2])->assertStatus(409);
        $this->assertSame('1.00', (string) $item->fresh()->cantidad);
        // El pedido pendiente conserva el producto y se puede cobrar
        $this->cobrarMesa($mesa, ['monto_efectivo' => 8000], null, [], true)->assertOk();
    }

    public function test_base_de_datos_rechaza_eliminacion_directa_con_historial(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->agregar($mesa, [$p->id => 1])->assertOk();

        $this->expectException(QueryException::class);
        DB::table('productos')->where('id', $p->id)->delete();
    }

    public function test_mesa_con_pedido_pendiente_no_se_elimina_y_con_historial_se_archiva(): void
    {
        // R3b: antes se eliminaba y el pedido quedaba sin mesa
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->agregar($mesa, [$p->id => 1])->assertOk();

        $this->withHeaders(['X-Requested-With' => ''])->post("/admin/mesas/{$mesa->id}/delete")->assertSessionHas('error');
        $this->assertNotNull(Mesa::find($mesa->id));
        $this->assertSame($mesa->id, (int) Factura::first()->mesa_id);
        Sanctum::actingAs($this->admin());
        $this->deleteJson("/api/mesas/{$mesa->id}")->assertStatus(409);

        // Cobrada: la mesa tiene historial y se archiva (la factura conserva su mesa)
        $this->actingAs($this->admin());
        $this->cobrarMesa($mesa, ['monto_efectivo' => 8000], null, [], true)->assertOk();
        $this->withHeaders(['X-Requested-With' => ''])->post("/admin/mesas/{$mesa->id}/delete")->assertSessionHas('success');
        $this->assertNotNull($mesa->fresh()->archivado_at);
        $this->assertSame($mesa->id, (int) Factura::first()->mesa_id);

        // Una mesa archivada no aparece ni admite pedidos nuevos
        $this->agregar($mesa, [$p->id => 1])->assertStatus(409);
        $this->get('/admin/mesas')->assertOk()->assertDontSee('href="'.route('admin.pedido', ['id' => $mesa->id]).'"', false);
        Sanctum::actingAs($this->mesero());
        $this->assertNotContains($mesa->id, $this->getJson('/api/mesas')->assertOk()->collect()->pluck('id')->all());

        // Sin historial: se elimina
        $this->actingAs($this->admin());
        $vacia = Mesa::create(['nombre' => 'Mesa vacía', 'capacidad' => 2, 'es_admin' => false]);
        $this->post("/admin/mesas/{$vacia->id}/delete")->assertSessionHas('success', 'Mesa eliminada correctamente.');
        $this->assertNull(Mesa::find($vacia->id));
    }

    public function test_insumo_con_movimientos_se_archiva_y_sigue_recibiendo_devoluciones(): void
    {
        // R3c: antes se eliminaba y las devoluciones iban a un insumo inexistente
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $inv = Inventario::create(['producto_id' => $p->id, 'nombre' => 'Botella', 'stock_inicial' => 10, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->agregar($mesa, [$p->id => 4])->assertOk();

        $this->post("/admin/inventario/{$inv->id}/delete")->assertSessionHas('success');
        $this->assertNotNull($inv->fresh()->archivado_at);

        // Un insumo archivado no descuenta ventas nuevas...
        $this->agregar($this->mesaNormal2(), [$p->id => 2])->assertOk();
        $this->assertSame(6, (int) $inv->fresh()->stock_inicial);
        // ...pero recibe la devolución exacta de lo que descontó
        $item = ProductoXFactura::where('factura_id', Factura::where('mesa_id', $mesa->id)->value('id'))->firstOrFail();
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")->assertOk();
        $this->assertSame(10, (int) $inv->fresh()->stock_inicial);
        // Y no admite ajustes hasta restaurarlo
        $this->withHeaders(['X-Requested-With' => ''])->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'entrada', 'cantidad' => 1, 'motivo' => 'Compra'])->assertSessionHas('error');
        $this->post("/admin/inventario/{$inv->id}/restaurar")->assertSessionHas('success');
        $this->assertNull($inv->fresh()->archivado_at);
    }

    public function test_cambio_de_categoria_petaco_con_pedido_pendiente_se_rechaza(): void
    {
        // R3d: antes las bebidas se borraban por cascada sin devolver inventario
        $this->turno();
        $mesa = $this->mesaNormal();
        $petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'petaco']);
        $gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 3000, 'categoria' => 'bebidas']);
        $lata = Inventario::create(['producto_id' => $gaseosa->id, 'nombre' => 'Lata', 'stock_inicial' => 10, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->agregar($mesa, [$petaco->id => 1], [$petaco->id => [['producto_id' => $gaseosa->id, 'cantidad' => 2]]])->assertOk();

        $this->withHeaders(['X-Requested-With' => ''])->post("/admin/productos/{$petaco->id}", ['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'bebidas'])->assertSessionHasErrors('categoria');
        $this->post("/admin/productos/{$gaseosa->id}", ['nombre' => 'Gaseosa', 'precio' => 3000, 'categoria' => 'petaco'])->assertSessionHasErrors('categoria');
        Sanctum::actingAs($this->admin());
        $this->putJson("/api/productos/{$petaco->id}", ['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'bebidas'])->assertStatus(422);
        $this->assertSame('petaco', $petaco->fresh()->categoria);

        // Retirar el petaco devuelve sus bebidas
        $this->actingAs($this->admin());
        $item = ProductoXFactura::where('producto_id', $petaco->id)->firstOrFail();
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")->assertOk();
        $this->assertSame(10, (int) $lata->fresh()->stock_inicial);

        // Sin pedidos pendientes el cambio sí se permite; otros cambios de categoría no se restringen
        $this->post("/admin/productos/{$gaseosa->id}", ['nombre' => 'Gaseosa', 'precio' => 3000, 'categoria' => 'refrescos'])->assertSessionHas('success');
    }

    public function test_item_con_bebidas_se_trata_como_petaco_aunque_cambie_la_categoria(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'petaco']);
        $gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 3000, 'categoria' => 'bebidas']);
        $lata = Inventario::create(['producto_id' => $gaseosa->id, 'nombre' => 'Lata', 'stock_inicial' => 10, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->agregar($mesa, [$petaco->id => 1], [$petaco->id => [['producto_id' => $gaseosa->id, 'cantidad' => 2]]])->assertOk();
        DB::table('productos')->where('id', $petaco->id)->update(['categoria' => 'bebidas']); // cambio directo en la base

        $item = ProductoXFactura::where('producto_id', $petaco->id)->firstOrFail();
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")->assertOk();
        $this->assertSame(10, (int) $lata->fresh()->stock_inicial);
        $this->assertSame(0, PetacoProducto::count());
    }

    // ---- 4. Validación monetaria ---------------------------------------------

    public function test_api_y_web_rechazan_precios_invalidos(): void
    {
        // R4/R4b: antes la API aceptaba -5000 y 1e12 daba error 500 (web y API)
        Sanctum::actingAs($this->admin());
        foreach ([-5000, '-1', '1e12', '1e3', '99999999999', '100000000', '12.345', '8.000,50', 'abc', '', true] as $precio) {
            $this->postJson('/api/productos', ['nombre' => 'X', 'categoria' => 'comida', 'precio' => $precio])->assertStatus(422)->assertJsonValidationErrors('precio');
        }
        $ok = $this->postJson('/api/productos', ['nombre' => 'Límite', 'categoria' => 'comida', 'precio' => '99999999.99'])->assertCreated()->json('id');
        $this->putJson("/api/productos/{$ok}", ['nombre' => 'Límite', 'categoria' => 'comida', 'precio' => -1])->assertStatus(422);
        $this->postJson('/api/productos', ['nombre' => 'Gratis', 'categoria' => 'comida', 'precio' => 0])->assertCreated();

        $this->actingAs($this->admin());
        $this->post('/admin/productos', ['nombre' => 'Enorme', 'precio' => '99999999999', 'categoria' => 'comida'])->assertSessionHasErrors('precio');
        $this->post('/admin/productos', ['nombre' => 'Negativo', 'precio' => '-10', 'categoria' => 'comida'])->assertSessionHasErrors('precio');
        $this->post("/admin/productos/{$ok}", ['nombre' => 'Límite', 'precio' => '1e12', 'categoria' => 'comida'])->assertSessionHasErrors('precio');
        $this->post('/admin/productos', ['nombre' => 'Bueno', 'precio' => '8500.50', 'categoria' => 'comida'])->assertSessionHas('success');
        $this->assertSame('8500.50', (string) Producto::where('nombre', 'Bueno')->value('precio'));
        $this->assertSame(0, Producto::where('precio', '<', 0)->count());
    }

    public function test_precio_historico_invalido_no_se_vende_ni_se_cobra(): void
    {
        // R4c: antes se vendía y cobraba un producto con precio negativo
        $this->turno();
        $mesa = $this->mesaNormal();
        $neg = Producto::create(['nombre' => 'Negativo', 'precio' => -5000, 'categoria' => 'comida']);
        $ok = Producto::create(['nombre' => 'Plato', 'precio' => 20000, 'categoria' => 'comida']);
        $this->agregar($mesa, [$ok->id => 1, $neg->id => 1])->assertStatus(422);
        $this->assertSame(0, Factura::count());

        // Ítem histórico con precio negativo en un pedido pendiente: el cobro se rechaza y no se corrige solo
        $this->agregar($mesa, [$ok->id => 1])->assertOk();
        $factura = Factura::firstOrFail();
        DB::table('productosxfactura')->insert(['factura_id' => $factura->id, 'producto_id' => $neg->id, 'cantidad' => 1, 'precio_unitario' => -5000,
            'descripcion' => 'Negativo', 'created_at' => now(), 'updated_at' => now()]);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 20000], $factura, [], true)->assertStatus(409);
        $this->assertSame('pendiente', $factura->fresh()->estatus);
        $this->assertSame(1, DB::table('productosxfactura')->where('precio_unitario', '<', 0)->count());
    }

    public function test_total_fuera_de_rango_se_rechaza_sin_error_500(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $caro = Producto::create(['nombre' => 'Caro', 'precio' => '99999999.99', 'categoria' => 'comida']);
        $otro = Producto::create(['nombre' => 'Caro 2', 'precio' => '99999999.99', 'categoria' => 'comida']);
        // 2 x 1000 x 99.999.999,99 supera el máximo por operación
        $this->agregar($mesa, [$caro->id => 1000, $otro->id => 1000])->assertStatus(422);
        $this->assertSame(0, Factura::count());
    }
}
