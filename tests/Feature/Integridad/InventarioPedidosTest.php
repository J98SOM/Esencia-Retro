<?php

namespace Tests\Feature\Integridad;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04 - Bloque B: operaciones atómicas e inventario exacto.
 */
class InventarioPedidosTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $cerveza;

    private Producto $ron;

    private Producto $petaco;

    private Producto $sinInventario;

    private Inventario $botellas;

    private Inventario $ronMl;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->ron = Producto::create(['nombre' => 'Ron', 'precio' => 12000, 'categoria' => 'bebidas']);
        $this->petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'petaco']);
        $this->sinInventario = Producto::create(['nombre' => 'Empanada', 'precio' => 3000, 'categoria' => 'comida']);
        $this->botellas = Inventario::create(['producto_id' => $this->cerveza->id, 'nombre' => 'Botella cerveza',
            'stock_inicial' => 10, 'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->ronMl = Inventario::create(['producto_id' => $this->ron->id, 'nombre' => 'Ron trago',
            'stock_inicial' => 20, 'stock_minimo' => 1, 'unidad_medida' => 'trago', 'descuento_inventario' => 2]);
    }

    private function turno(): AperturaCaja
    {
        $this->actingAs($this->admin())->post('/admin/caja/apertura', ['trabajador' => 'Turno', 'monto_inicial' => 0]);

        return AperturaCaja::where('estado', 'abierta')->firstOrFail();
    }

    private function agregar(Mesa $mesa, array $productos, array $componentes = [])
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => $productos, 'petaco_components' => $componentes]);
    }

    private function pendiente(Mesa $mesa): ?Factura
    {
        return Factura::where('mesa_id', $mesa->id)->where('estatus', 'pendiente')->first();
    }

    private function item(Factura $factura, Producto $producto): ProductoXFactura
    {
        return ProductoXFactura::where('factura_id', $factura->id)->where('producto_id', $producto->id)->firstOrFail();
    }

    private function stock(Inventario $inventario): int
    {
        return (int) $inventario->fresh()->stock_inicial;
    }

    private function cambiarCantidad(Mesa $mesa, ProductoXFactura $item, $cantidad)
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/update", ['cantidad' => $cantidad]);
    }

    // ---- Descuento atómico y sin truncado silencioso -------------------------

    public function test_inventario_insuficiente_rechaza_y_revierte_toda_la_operacion(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();

        // Cerveza (alcanza) + Ron 11 tragos x2 = 22 > 20 (no alcanza): nada se registra
        $this->agregar($mesa, [$this->cerveza->id => 3, $this->ron->id => 11])
            ->assertStatus(409)
            ->assertJsonFragment(['message' => 'Inventario insuficiente de Ron trago: disponible 20, se requieren 22 trago. No se registró ningún cambio.']);

        $this->assertSame(10, $this->stock($this->botellas));
        $this->assertSame(20, $this->stock($this->ronMl));
        $this->assertNull($this->pendiente($mesa));
        $this->assertDatabaseCount('movimientos_inventario', 0);
        $this->assertSame(0, (int) DB::table('secuencias_factura')->where('tipo', 'pos')->value('ultimo'));
    }

    public function test_ya_no_se_trunca_a_cero_ni_se_crea_stock_al_devolver(): void
    {
        // Reproducción R08: antes 12 sobre 10 dejaba 0 y al eliminar quedaban 12
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->agregar($mesa, [$this->cerveza->id => 12])->assertStatus(409);
        $this->assertSame(10, $this->stock($this->botellas));

        $this->agregar($mesa, [$this->cerveza->id => 10])->assertOk();
        $this->assertSame(0, $this->stock($this->botellas));
        $item = $this->item($this->pendiente($mesa), $this->cerveza);

        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")->assertOk();
        $this->assertSame(10, $this->stock($this->botellas));
        $this->assertNull($this->pendiente($mesa), 'Un pedido sin productos se cancela');
    }

    public function test_productos_sin_inventario_se_siguen_vendiendo(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->agregar($mesa, [$this->sinInventario->id => 500])->assertOk();

        $factura = $this->pendiente($mesa);
        $this->assertSame(1500000.0, (float) $factura->monto_total);
        $this->assertDatabaseCount('movimientos_inventario', 0);
    }

    // ---- Cambios de cantidad y devoluciones exactas --------------------------

    public function test_cambios_de_cantidad_descuentan_y_devuelven_la_diferencia_exacta(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->agregar($mesa, [$this->ron->id => 3])->assertOk(); // 6 tragos
        $this->assertSame(14, $this->stock($this->ronMl));

        // Acumular en el mismo ítem: +2 ron = +4 tragos
        $this->agregar($mesa, [$this->ron->id => 2])->assertOk();
        $factura = $this->pendiente($mesa);
        $item = $this->item($factura, $this->ron);
        $this->assertSame(5, (int) $item->cantidad);
        $this->assertSame(10, $this->stock($this->ronMl));

        $this->cambiarCantidad($mesa, $item, 2)->assertOk();
        $this->assertSame(16, $this->stock($this->ronMl));
        $this->assertSame(24000.0, (float) $factura->fresh()->monto_total);

        // No alcanza: 2 -> 12 requiere 20 tragos más con 16 disponibles. Nada cambia.
        $this->cambiarCantidad($mesa, $item, 12)->assertStatus(409);
        $this->assertSame(16, $this->stock($this->ronMl));
        $this->assertSame(2, (int) $item->fresh()->cantidad);
        $this->assertSame(24000.0, (float) $factura->fresh()->monto_total);

        // Cantidades no enteras o negativas se rechazan antes de tocar nada
        $this->cambiarCantidad($mesa, $item, '1.5')->assertStatus(422);
        $this->cambiarCantidad($mesa, $item, 1001)->assertStatus(422);

        // 0 elimina el ítem y devuelve exactamente lo descontado
        $this->cambiarCantidad($mesa, $item, 0)->assertOk();
        $this->assertSame(20, $this->stock($this->ronMl));
        $this->assertSame(0, (int) DB::table('movimientos_inventario')->sum('cantidad'), 'El libro de movimientos queda neto en cero');
    }

    public function test_la_devolucion_usa_lo_descontado_aunque_cambie_el_factor(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->agregar($mesa, [$this->ron->id => 4])->assertOk(); // 4 x 2 = 8 tragos
        $this->assertSame(12, $this->stock($this->ronMl));

        // La administración cambia el factor después de vender
        $this->ronMl->update(['descuento_inventario' => 5]);

        $item = $this->item($this->pendiente($mesa), $this->ron);
        $this->cambiarCantidad($mesa, $item, 1)->assertOk(); // devuelve 3/4 de 8 = 6
        $this->assertSame(18, $this->stock($this->ronMl));

        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")->assertOk();
        $this->assertSame(20, $this->stock($this->ronMl), 'Se devuelve lo descontado (8), no cantidad x factor actual (20)');
    }

    // ---- Petacos -------------------------------------------------------------

    public function test_petaco_descuenta_sus_bebidas_y_ajusta_con_cantidad_y_componentes(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $componentes = [$this->petaco->id => [
            ['producto_id' => $this->cerveza->id, 'cantidad' => 2],
            ['producto_id' => $this->ron->id, 'cantidad' => 1],
        ]];
        $this->agregar($mesa, [$this->petaco->id => 2], $componentes)->assertOk();
        // 2 petacos x (2 cervezas, 1 ron x factor 2)
        $this->assertSame(6, $this->stock($this->botellas));
        $this->assertSame(16, $this->stock($this->ronMl));

        $factura = $this->pendiente($mesa);
        $item = $this->item($factura, $this->petaco);

        // 2 -> 3 petacos: +2 cervezas, +2 tragos
        $this->cambiarCantidad($mesa, $item, 3)->assertOk();
        $this->assertSame(4, $this->stock($this->botellas));
        $this->assertSame(14, $this->stock($this->ronMl));

        // 3 -> 1 petaco: devuelve 2/3 de cada bebida
        $this->cambiarCantidad($mesa, $item, 1)->assertOk();
        $this->assertSame(8, $this->stock($this->botellas));
        $this->assertSame(18, $this->stock($this->ronMl));

        // Cambiar componentes: 1 petaco con 5 cervezas y sin ron
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/petaco-items", [
                'components' => [['producto_id' => $this->cerveza->id, 'cantidad' => 5]],
                // Etapa 05.3: la edición exige la versión de la composición que se estaba viendo
                'version' => \App\Support\Ventas\EdicionPetaco::version($item->fresh()),
            ])->assertOk();
        $this->assertSame(5, $this->stock($this->botellas));
        $this->assertSame(20, $this->stock($this->ronMl));

        // Componentes que no alcanzan (11 cervezas): no cambia nada
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/petaco-items", [
                'components' => [['producto_id' => $this->cerveza->id, 'cantidad' => 11]],
                'version' => \App\Support\Ventas\EdicionPetaco::version($item->fresh()),
            ])->assertStatus(409);
        $this->assertSame(5, $this->stock($this->botellas));
        $this->assertSame(1, PetacoProducto::where('productosxfactura_id', $item->id)->count());

        // Eliminar el petaco devuelve sus bebidas
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")->assertOk();
        $this->assertSame(10, $this->stock($this->botellas));
        $this->assertSame(20, $this->stock($this->ronMl));
        $this->assertDatabaseCount('petaco_productos', 0);
    }

    // ---- Cobro y facturas pagadas -------------------------------------------

    public function test_cobrar_no_vuelve_a_descontar_inventario(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->agregar($mesa, [$this->cerveza->id => 4])->assertOk();
        $factura = $this->pendiente($mesa);
        $this->assertSame(6, $this->stock($this->botellas));
        $movimientos = DB::table('movimientos_inventario')->count();

        $this->cobrarMesa($mesa, ['monto_efectivo' => 32000], $factura)->assertSessionHasNoErrors();

        $this->assertSame('pagado', $factura->fresh()->estatus);
        $this->assertSame(6, $this->stock($this->botellas));
        $this->assertSame($movimientos, DB::table('movimientos_inventario')->count());
    }

    public function test_factura_pagada_no_se_modifica_ni_elimina_por_ninguna_via(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->agregar($mesa, [$this->cerveza->id => 2])->assertOk();
        $factura = $this->pendiente($mesa);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 16000], $factura);
        $item = $this->item($factura, $this->cerveza);
        $this->assertSame(8, $this->stock($this->botellas));

        $this->actingAs($this->admin());
        $this->cambiarCantidad($mesa, $item, 1)->assertForbidden();
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")->assertForbidden();
        $this->delete("/admin/alquiler/{$factura->id}")->assertStatus(409); // AJAX: 409 explícito
        $this->post('/admin/alquiler/update', ['invoice' => json_encode([
            'factura_id' => $factura->id, 'total' => 1, 'estatus' => 'pendiente', 'items' => [],
        ])])->assertNotFound();

        Sanctum::actingAs($this->admin());
        $this->deleteJson("/api/caja/{$factura->id}")->assertStatus(409);
        $this->putJson("/api/alquiler/{$factura->id}", ['invoice' => ['total' => 1, 'items' => []]])->assertNotFound();

        $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'estatus' => 'pagado', 'monto_total' => 16000]);
        $this->assertDatabaseHas('productosxfactura', ['id' => $item->id, 'cantidad' => 2]);
        $this->assertSame(1, MetodoPago::where('factura_id', $factura->id)->count());
        $this->assertSame(8, $this->stock($this->botellas));
    }

    // ---- Eliminaciones administrativas devuelven inventario ------------------

    public function test_eliminar_pedido_pendiente_devuelve_inventario_por_web_y_api(): void
    {
        $this->turno();
        $mesaWeb = $this->mesaNormal();
        $this->agregar($mesaWeb, [$this->cerveza->id => 3])->assertOk();
        $mesaApi = $this->mesaNormal();
        $this->agregar($mesaApi, [$this->ron->id => 2], [])->assertOk();
        $this->assertSame(7, $this->stock($this->botellas));
        $this->assertSame(16, $this->stock($this->ronMl));

        // Antes: borrado masivo sin observers (no devolvía nada)
        $this->delete('/admin/alquiler/'.$this->pendiente($mesaWeb)->id)->assertRedirect();
        $this->assertSame(10, $this->stock($this->botellas));

        // Antes: cascada de la FK sin observers (R10)
        Sanctum::actingAs($this->admin());
        $this->deleteJson('/api/caja/'.$this->pendiente($mesaApi)->id)->assertOk()->assertJson(['deleted' => true]);
        $this->assertSame(20, $this->stock($this->ronMl));
        $this->assertDatabaseCount('productosxfactura', 0);
        $this->assertSame(0, (int) DB::table('movimientos_inventario')->sum('cantidad'));

        $this->deleteJson('/api/caja/999999')->assertNotFound();
    }

    public function test_eliminar_alquiler_devuelve_inventario_y_la_api_de_alquiler_no_borra_pos(): void
    {
        $alquiler = $this->facturaAlquiler();
        $this->actingAs($this->admin());
        $item = ProductoXFactura::create(['factura_id' => $alquiler->id, 'producto_id' => $this->cerveza->id,
            'cantidad' => 4, 'precio_unitario' => 8000]);
        $this->assertSame(6, $this->stock($this->botellas));

        $this->turno();
        $mesa = $this->mesaNormal();
        $this->agregar($mesa, [$this->sinInventario->id => 1])->assertOk();
        $pos = $this->pendiente($mesa);

        Sanctum::actingAs($this->admin());
        $this->deleteJson("/api/alquiler/{$pos->id}")->assertNotFound();
        $this->assertDatabaseHas('facturas', ['id' => $pos->id]);

        $this->deleteJson("/api/alquiler/{$alquiler->id}")->assertOk();
        $this->assertDatabaseMissing('productosxfactura', ['id' => $item->id]);
        $this->assertSame(10, $this->stock($this->botellas));
    }

    // ---- Concurrencia lógica: ítem modificado por otro trabajador ------------

    public function test_modificar_un_item_que_otro_trabajador_ya_retiro_no_altera_nada(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->agregar($mesa, [$this->cerveza->id => 2, $this->sinInventario->id => 1])->assertOk();
        $factura = $this->pendiente($mesa);
        $item = $this->item($factura, $this->cerveza);

        $this->actingAs($this->cocina());
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")->assertOk();
        $this->assertSame(10, $this->stock($this->botellas));

        // El segundo trabajador aún ve el ítem en pantalla y lo intenta cambiar
        $this->actingAs($this->mesero());
        $this->cambiarCantidad($mesa, $item, 5)->assertNotFound();
        $this->assertSame(10, $this->stock($this->botellas));
        $this->assertSame(3000.0, (float) $factura->fresh()->monto_total);
    }

    public function test_sin_caja_abierta_no_se_modifican_pedidos(): void
    {
        $turno = $this->turno();
        $mesa = $this->mesaNormal();
        $this->agregar($mesa, [$this->cerveza->id => 2])->assertOk();
        $item = $this->item($this->pendiente($mesa), $this->cerveza);
        $this->post('/admin/caja/cierre', ['monto_final' => 0, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')])->assertSessionHas('success');
        $this->assertSame('cerrada', $turno->fresh()->estado);

        $this->cambiarCantidad($mesa, $item, 5)->assertStatus(409);
        $this->assertSame(8, $this->stock($this->botellas));
        $this->assertSame(2, (int) $item->fresh()->cantidad);
    }

    public function test_la_validacion_de_inventario_rechaza_negativos_y_factores_decimales(): void
    {
        $this->actingAs($this->admin());
        $this->post("/admin/inventario/{$this->botellas->id}", [
            'nombre' => 'Botella cerveza', 'stock_inicial' => -5, 'stock_minimo' => 1,
            'unidad_medida' => 'und', 'descuento_inventario' => 1,
        ])->assertSessionHasErrors('stock_inicial');

        Sanctum::actingAs($this->admin());
        $this->putJson("/api/inventarios/{$this->botellas->id}", [
            'nombre' => 'Botella cerveza', 'stock_inicial' => 5, 'stock_minimo' => 1,
            'unidad_medida' => 'und', 'descuento_inventario' => 1.5,
        ])->assertStatus(422)->assertJsonValidationErrors('descuento_inventario');

        $this->assertSame(10, $this->stock($this->botellas));
    }
}
