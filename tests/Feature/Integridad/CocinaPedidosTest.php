<?php

namespace Tests\Feature\Integridad;

use App\Events\PedidoActualizado;
use App\Models\EstatusXFactura;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3: cocina sobre los pedidos reales de MySQL (web y API con el mismo
 * servicio), estados de preparación, unidades agregadas después de preparar y
 * permisos de los tres roles.
 */
class CocinaPedidosTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $cerveza;

    private Producto $gaseosa;

    private Producto $petaco;

    private Inventario $botellas;

    private Inventario $latas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 5000, 'categoria' => 'bebidas']);
        $this->petaco = Producto::create(['nombre' => 'Petaco Fiesta', 'precio' => 90000, 'categoria' => 'petaco']);
        $this->botellas = Inventario::create(['producto_id' => $this->cerveza->id, 'nombre' => 'Botella cerveza',
            'stock_inicial' => 100, 'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->latas = Inventario::create(['producto_id' => $this->gaseosa->id, 'nombre' => 'Lata gaseosa',
            'stock_inicial' => 100, 'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->abrirCaja();
    }

    // ---- utilidades -----------------------------------------------------------

    private function agregar(Mesa $mesa, array $productos, array $componentes = [])
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => $productos, 'petaco_components' => $componentes]);
    }

    private function pedidoDe(Mesa $mesa): Factura
    {
        return Factura::where('mesa_id', $mesa->id)->where('tipo', 'pos')->latest('id')->firstOrFail();
    }

    private function items(Factura $factura)
    {
        return ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get();
    }

    private function estado(ProductoXFactura $item): ?string
    {
        return EstatusXFactura::where('productosxfactura_id', $item->id)->orderByDesc('id')->value('estatus');
    }

    private function estadoWeb(ProductoXFactura $item, string $estatus, array $extra = [])
    {
        return $this->postJson("/admin/cocina/item/{$item->id}/status", ['estatus' => $estatus] + $extra, ['X-Requested-With' => 'XMLHttpRequest']);
    }

    private function stock(Inventario $insumo): int
    {
        return (int) $insumo->fresh()->stock_inicial;
    }

    private function ordenApi(Factura $factura): ?array
    {
        $ordenes = $this->getJson('/api/kitchen/orders')->assertOk()->json('orders');

        return collect($ordenes)->firstWhere('id', $factura->id);
    }

    // ---- 1. API de cocina sin pedidos ficticios --------------------------------

    public function test_api_de_cocina_no_genera_ni_lee_pedidos_de_ejemplo(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->cocina());

        $this->getJson('/api/kitchen/orders')->assertOk()->assertExactJson(['orders' => []]);
        Storage::disk('local')->assertMissing('kitchen_orders.json');
        $this->assertSame(0, Factura::count(), 'no se crean pedidos en MySQL');

        // Un JSON de ejemplo antiguo ya no se lee
        Storage::disk('local')->put('kitchen_orders.json', json_encode([['id' => 1, 'table' => 'M-01', 'items' => [['name' => 'Hamburguesa', 'qty' => 2]], 'status' => 'pending']]));
        $this->getJson('/api/kitchen/orders')->assertOk()->assertExactJson(['orders' => []]);
        $this->postJson('/api/kitchen/orders/1/status', ['status' => 'entregado', 'version' => 'x'])->assertNotFound();
        $codigo = file_get_contents(app_path('Http/Controllers/Api/KitchenController.php'));
        $this->assertStringNotContainsString('Storage::', $codigo);
        $this->assertStringNotContainsString('Hamburguesa', $codigo);
    }

    // ---- 2. Web, API y MySQL coinciden ----------------------------------------

    public function test_web_api_y_mysql_muestran_los_mismos_pedidos(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 2, $this->petaco->id => 2], [$this->petaco->id => [
            ['producto_id' => $this->cerveza->id, 'cantidad' => 6],
            ['producto_id' => $this->gaseosa->id, 'cantidad' => 1],
        ]])->assertOk();
        $factura = $this->pedidoDe($mesa);
        $items = $this->items($factura);
        $this->assertCount(2, $items);

        $cocina = $this->cocina();
        Sanctum::actingAs($cocina);
        $orden = $this->ordenApi($factura);
        $this->assertNotNull($orden);
        $this->assertSame($factura->numero_orden, $orden['numero_orden']);
        $this->assertSame(['id' => $mesa->id, 'nombre' => $mesa->nombre], $orden['mesa']);
        $this->assertSame('pendiente', $orden['status']);

        // API = MySQL: mismos ítems, cantidades y estados
        $this->assertSame($items->pluck('id')->all(), array_column($orden['items'], 'item_id'));
        foreach ($orden['items'] as $i => $linea) {
            $this->assertSame((int) $items[$i]->cantidad, $linea['cantidad']);
            $this->assertSame($this->estado($items[$i]), $linea['estatus']);
        }
        // Petaco: bebidas con cantidad por petaco y total a preparar
        $petaco = collect($orden['items'])->firstWhere('es_petaco', true);
        $this->assertSame(2, $petaco['cantidad']);
        $componentes = PetacoProducto::where('productosxfactura_id', $petaco['item_id'])->orderBy('id')->get();
        $this->assertSame($componentes->pluck('id')->all(), array_column($petaco['componentes'], 'id'));
        $this->assertSame(['Cerveza', 6, 12], [$petaco['componentes'][0]['nombre'], $petaco['componentes'][0]['cantidad_por_petaco'], $petaco['componentes'][0]['total']]);
        $this->assertSame(['Gaseosa', 1, 2], [$petaco['componentes'][1]['nombre'], $petaco['componentes'][1]['cantidad_por_petaco'], $petaco['componentes'][1]['total']]);
        // Compatibilidad con el contrato anterior
        $this->assertSame($orden['items'][0]['nombre'], $orden['items'][0]['name']);
        $this->assertSame($orden['items'][0]['cantidad'], $orden['items'][0]['qty']);

        // Web = API: misma versión de la lista y mismos ítems y composición
        $web = $this->actingAs($cocina)->get('/admin/cocina?partial=1', ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $todas = $this->getJson('/api/kitchen/orders')->json('orders');
        $this->assertSame(substr(hash('sha256', json_encode(array_column($todas, 'version', 'id'))), 0, 20), $web->headers->get('X-Cocina-Version'));
        foreach ($items as $item) {
            $web->assertSee(route('admin.cocina.item.status', ['id' => $item->id]), false);
            $web->assertSee('data-item="'.$item->id.'"', false);
        }
        $web->assertSee('data-version="'.$orden['version'].'"', false);
        $web->assertSee('2 petacos')->assertSee('Cerveza por petaco')->assertSee('Total: 12')->assertSee('Total: 2');
        $web->assertSee('Orden #'.$factura->numero_orden);
    }

    public function test_api_de_cocina_no_incluye_informacion_financiera(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 3])->assertOk();
        Sanctum::actingAs($this->cocina());

        $json = $this->getJson('/api/kitchen/orders')->assertOk()->json();
        $claves = [];
        array_walk_recursive($json, function ($valor, $clave) use (&$claves) {
            $claves[] = $clave;
        });
        $this->assertSame([], array_values(array_intersect($claves, ['precio', 'precio_unitario', 'monto_total', 'monto', 'cambio', 'metodos_pago', 'subtotal', 'pagos'])));
        $this->assertStringNotContainsString('24000', json_encode($json));
    }

    public function test_cocina_solo_trabaja_con_pedidos_pos_incluso_para_administracion(): void
    {
        $evento = $this->facturaAlquiler();
        ProductoXFactura::create(['factura_id' => $evento->id, 'producto_id' => $this->cerveza->id, 'cantidad' => 1, 'precio_unitario' => 8000, 'descripcion' => 'Cerveza']);
        $normal = $this->facturaPos($this->mesaNormal());
        $reservado = $this->facturaPos($this->mesaAdministrativa());
        $itemEvento = ProductoXFactura::where('factura_id', $evento->id)->firstOrFail();

        Sanctum::actingAs($this->admin());
        $ids = array_column($this->getJson('/api/kitchen/orders')->json('orders'), 'id');
        $this->assertContains($normal->id, $ids);
        $this->assertContains($reservado->id, $ids, 'administración ve las mesas administrativas');
        $this->assertNotContains($evento->id, $ids, 'nunca alquileres, ni para administración');
        $this->postJson("/api/kitchen/items/{$itemEvento->id}/status", ['status' => 'entregado'])->assertNotFound();

        Sanctum::actingAs($this->cocina());
        $ids = array_column($this->getJson('/api/kitchen/orders')->json('orders'), 'id');
        $this->assertSame([$normal->id], $ids, 'cocina: sin alquileres ni mesas administrativas');
        $itemReservado = ProductoXFactura::where('factura_id', $reservado->id)->firstOrFail();
        $this->postJson("/api/kitchen/items/{$itemReservado->id}/status", ['status' => 'entregado'])->assertNotFound();
        $this->assertNull($this->estado($itemReservado));
    }

    // ---- 3. Estados de preparación ---------------------------------------------

    public function test_transiciones_de_estado_hacia_adelante_y_sin_retroceso(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 1, $this->gaseosa->id => 1])->assertOk();
        [$cerveza, $gaseosa] = $this->items($this->pedidoDe($mesa))->all();
        $this->actingAs($this->cocina());

        // Directo de pendiente a entregado (transición operativa actual)
        $this->estadoWeb($cerveza, 'entregado')->assertOk()->assertJson(['success' => true, 'cambio' => true, 'estatus' => 'entregado']);
        // pendiente -> en preparación -> entregado
        $this->estadoWeb($gaseosa, 'en preparacion')->assertOk()->assertJson(['cambio' => true]);
        $this->estadoWeb($gaseosa, 'entregado')->assertOk()->assertJson(['cambio' => true]);

        // Una petición antigua no revierte un estado más reciente
        $this->estadoWeb($gaseosa, 'en preparacion')->assertStatus(409)->assertJson(['codigo' => 'estado_mas_reciente']);
        $this->estadoWeb($cerveza, 'pendiente')->assertStatus(409);
        $this->assertSame('entregado', $this->estado($gaseosa));
        $this->assertSame('entregado', $this->estado($cerveza));
        // Por formulario web (sin AJAX) el rechazo vuelve a cocina con el motivo
        $this->withHeaders(['X-Requested-With' => ''])->post("/admin/cocina/item/{$gaseosa->id}/status", ['estatus' => 'pendiente'])
            ->assertRedirect(route('admin.cocina'))->assertSessionHas('error');
        $this->assertSame(1, EstatusXFactura::where('productosxfactura_id', $gaseosa->id)->count(), 'un solo registro de estado por ítem');
    }

    public function test_repetir_un_estado_no_cambia_nada_ni_notifica(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 2])->assertOk();
        $item = $this->items($this->pedidoDe($mesa))->first();
        $this->actingAs($this->cocina());

        Event::fake([PedidoActualizado::class]);
        $this->estadoWeb($item, 'en preparacion')->assertOk()->assertJson(['cambio' => true]);
        Event::assertDispatchedTimes(PedidoActualizado::class, 1);
        Event::assertDispatched(PedidoActualizado::class, fn ($e) => $e->tipoCambio === 'estado' && $e->eventoId !== null);
        $actualizado = EstatusXFactura::where('productosxfactura_id', $item->id)->value('updated_at');
        $movimientos = DB::table('movimientos_inventario')->count();

        $this->travel(5)->seconds();
        $this->estadoWeb($item, 'en preparacion')->assertOk()->assertJson(['cambio' => false]);
        $this->estadoWeb($item, 'en preparacion')->assertOk()->assertJson(['cambio' => false]);
        Event::assertDispatchedTimes(PedidoActualizado::class, 1);
        $this->assertSame(1, EstatusXFactura::where('productosxfactura_id', $item->id)->count());
        $this->assertEquals($actualizado, EstatusXFactura::where('productosxfactura_id', $item->id)->value('updated_at'));
        $this->assertSame($movimientos, DB::table('movimientos_inventario')->count());
    }

    public function test_estado_historico_se_normaliza(): void
    {
        $factura = $this->facturaPos($this->mesaNormal());
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();
        EstatusXFactura::create(['productosxfactura_id' => $item->id, 'estatus' => 'preparando']);

        Sanctum::actingAs($this->cocina());
        $this->assertSame('en preparacion', $this->ordenApi($factura)['items'][0]['estatus']);
        $this->postJson("/api/kitchen/items/{$item->id}/status", ['status' => 'en preparacion'])->assertOk()->assertJson(['cambio' => false]);
        $this->postJson("/api/kitchen/items/{$item->id}/status", ['status' => 'pending'])->assertStatus(409);
        $this->postJson("/api/kitchen/items/{$item->id}/status", ['status' => 'listo'])->assertStatus(422);
        $this->postJson("/api/kitchen/items/{$item->id}/status", ['status' => 'delivered'])->assertOk()->assertJson(['cambio' => true, 'estatus' => 'entregado']);
    }

    public function test_cantidad_vista_distinta_se_rechaza(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 2])->assertOk();
        $item = $this->items($this->pedidoDe($mesa))->first();
        // Otro trabajador agrega 3 cervezas mientras el ítem sigue pendiente (se acumulan)
        $this->agregar($mesa, [$this->cerveza->id => 3])->assertOk();
        $this->assertSame(5, (int) $item->fresh()->cantidad);

        $this->actingAs($this->cocina());
        $this->estadoWeb($item, 'entregado', ['cantidad_esperada' => 2])->assertStatus(409)->assertJson(['codigo' => 'pedido_cambiado']);
        $this->assertNull(EstatusXFactura::where('productosxfactura_id', $item->id)->where('estatus', 'entregado')->first());
        $this->estadoWeb($item, 'entregado', ['cantidad_esperada' => 5])->assertOk();
    }

    public function test_estado_de_un_pedido_completo_por_id_de_factura(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 1, $this->gaseosa->id => 2])->assertOk();
        $factura = $this->pedidoDe($mesa);
        [$cerveza, $gaseosa] = $this->items($factura)->all();
        $this->actingAs($this->cocina());
        $this->estadoWeb($cerveza, 'entregado')->assertOk();

        Sanctum::actingAs($this->cocina());
        $version = $this->ordenApi($factura)['version'];

        $this->postJson("/api/kitchen/orders/{$factura->id}/status", ['status' => 'entregado'])->assertStatus(422)->assertJsonValidationErrors('version');
        $this->postJson("/api/kitchen/orders/{$factura->id}/status", ['status' => 'entregado', 'version' => 'otra'])->assertStatus(409);
        $this->postJson("/api/kitchen/orders/{$factura->id}/status", ['status' => 'pendiente', 'version' => $version])->assertStatus(422);
        $this->assertSame('pendiente', $this->estado($gaseosa));

        Event::fake([PedidoActualizado::class]);
        $r = $this->postJson("/api/kitchen/orders/{$factura->id}/status", ['status' => 'en preparacion', 'version' => $version])->assertOk();
        $this->assertSame(1, $r->json('cambios'), 'solo avanza la gaseosa; la cerveza entregada no retrocede');
        $this->assertSame('entregado', $this->estado($cerveza));
        $this->assertSame('en preparacion', $this->estado($gaseosa));
        $this->assertSame('en preparacion', $r->json('order.status'));

        // Repetir con la versión nueva: sin cambios ni notificación
        $nueva = $r->json('order.version');
        $this->postJson("/api/kitchen/orders/{$factura->id}/status", ['status' => 'en preparacion', 'version' => $nueva])->assertOk()->assertJson(['cambios' => 0]);
        Event::assertDispatchedTimes(PedidoActualizado::class, 1);

        // Unidades agregadas después: la versión vieja ya no sirve
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 1])->assertOk();
        Sanctum::actingAs($this->cocina());
        $this->postJson("/api/kitchen/orders/{$factura->id}/status", ['status' => 'entregado', 'version' => $nueva])->assertStatus(409);
        $this->assertSame(0, EstatusXFactura::where('estatus', 'entregado')->whereIn('productosxfactura_id', $this->items($factura)->pluck('id')->slice(1))->count());
    }

    public function test_el_id_de_pedido_no_se_reinterpreta_como_id_de_item(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 1, $this->gaseosa->id => 1])->assertOk();
        $factura = $this->pedidoDe($mesa);
        // Un ítem cuyo id no corresponde a ninguna factura
        $item = $this->items($factura)->first(fn ($i) => Factura::find($i->id) === null)
            ?? ProductoXFactura::create(['factura_id' => $factura->id, 'producto_id' => $this->gaseosa->id, 'cantidad' => 1, 'precio_unitario' => 5000, 'descripcion' => 'Gaseosa']);
        $this->assertNull(Factura::find($item->id));

        Sanctum::actingAs($this->cocina());
        $this->postJson("/api/kitchen/orders/{$item->id}/status", ['status' => 'entregado', 'version' => 'x'])->assertNotFound();
        $this->assertNotSame('entregado', $this->estado($item));
        $this->postJson("/api/kitchen/items/{$item->id}/status", ['status' => 'entregado'])->assertOk();
        $this->assertSame('entregado', $this->estado($item));
    }

    public function test_facturas_cobradas_no_se_modifican_desde_cocina(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 1])->assertOk();
        $factura = $this->pedidoDe($mesa);
        $item = $this->items($factura)->first();
        $this->cobrarMesa($mesa, ['monto_efectivo' => 8000], $factura, [], true)->assertOk();
        $this->assertSame('entregado', $this->estado($item), 'regla vigente: lo cobrado queda entregado');

        Event::fake([PedidoActualizado::class]);
        $this->actingAs($this->cocina());
        $this->estadoWeb($item, 'pendiente')->assertNotFound();
        Sanctum::actingAs($this->cocina());
        $this->getJson('/api/kitchen/orders')->assertOk()->assertExactJson(['orders' => []]);
        $this->postJson("/api/kitchen/items/{$item->id}/status", ['status' => 'en preparacion'])->assertNotFound();
        $this->postJson("/api/kitchen/orders/{$factura->id}/status", ['status' => 'entregado', 'version' => 'x'])->assertNotFound();
        $this->assertSame('entregado', $this->estado($item));
        Event::assertNotDispatched(PedidoActualizado::class);
    }

    // ---- 4. Permisos -----------------------------------------------------------

    public function test_permisos_de_los_tres_roles_en_web_y_api(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 1, $this->gaseosa->id => 1])->assertOk();
        $factura = $this->pedidoDe($mesa);
        [$cerveza, $gaseosa] = $this->items($factura)->all();

        // Mesero: gestiona pedidos, pero no cambia estados ni ve la cocina
        $mesero = $this->mesero();
        $this->actingAs($mesero)->flushHeaders(); // formularios web (sin cabeceras AJAX)
        $this->assertDenegadoWeb($this->get('/admin/cocina'));
        $this->assertDenegadoWeb($this->post("/admin/cocina/item/{$cerveza->id}/status", ['estatus' => 'entregado']));
        $this->postJson("/admin/cocina/item/{$cerveza->id}/status", ['estatus' => 'entregado'], ['X-Requested-With' => 'XMLHttpRequest'])->assertForbidden();
        Sanctum::actingAs($mesero);
        $this->getJson('/api/kitchen/orders')->assertForbidden();
        $this->postJson("/api/kitchen/items/{$cerveza->id}/status", ['status' => 'entregado'])->assertForbidden();
        $this->postJson("/api/kitchen/orders/{$factura->id}/status", ['status' => 'entregado', 'version' => 'x'])->assertForbidden();
        $this->assertNotSame('entregado', $this->estado($cerveza));
        // ...pero sí agrega productos a la mesa
        $this->actingAs($mesero);
        $this->agregar($mesa, [$this->gaseosa->id => 1])->assertOk();

        // Cocina y administración: consultan y gestionan
        foreach ([$this->cocina(), $this->admin()] as $i => $usuario) {
            $this->actingAs($usuario)->get('/admin/cocina')->assertOk();
            Sanctum::actingAs($usuario);
            $this->getJson('/api/kitchen/orders')->assertOk();
            $this->postJson('/api/kitchen/items/'.($i === 0 ? $cerveza->id : $gaseosa->id).'/status', ['status' => 'en preparacion'])->assertOk();
        }
        // Cocina no accede a alquileres
        $this->actingAs($this->cocina())->flushHeaders();
        $this->assertDenegadoWeb($this->get('/admin/alquiler'));
    }
}
