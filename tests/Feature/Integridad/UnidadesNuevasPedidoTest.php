<?php

namespace Tests\Feature\Integridad;

use App\Models\EstatusXFactura;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3: las unidades pedidas después de que la cocina preparó o entregó un
 * producto forman un ítem nuevo pendiente (nunca se marcan como preparadas), con
 * el precio registrado y el inventario exactos; también al aumentar cantidades
 * desde la edición del pedido.
 */
class UnidadesNuevasPedidoTest extends TestCase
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

    public function test_unidades_nuevas_despues_de_entregar_quedan_pendientes(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 2])->assertOk();
        $factura = $this->pedidoDe($mesa);
        $primera = $this->items($factura)->first();
        $this->actingAs($this->cocina());
        $this->estadoWeb($primera, 'entregado')->assertOk();

        $this->travel(3)->minutes();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 3])->assertOk();

        $items = $this->items($factura);
        $this->assertCount(2, $items, 'no se fusionan con el ítem entregado');
        $this->assertSame([2, 3], $items->map(fn ($i) => (int) $i->cantidad)->all());
        $this->assertSame(['entregado', 'pendiente'], $items->map(fn ($i) => $this->estado($i))->all());
        $this->assertSame('8000.00', $items[1]->precio_unitario);
        $this->assertSame('40000.00', $factura->fresh()->monto_total);
        $this->assertSame(95, $this->stock($this->botellas));
        $this->assertSame(1, DB::table('movimientos_inventario')->where('productosxfactura_id', $items[1]->id)->count());

        // La cocina ve las unidades nuevas como agregadas después
        Sanctum::actingAs($this->cocina());
        $orden = $this->ordenApi($factura);
        $this->assertSame([false, true], array_column($orden['items'], 'agregado_despues'));
        $this->actingAs($this->cocina())->get('/admin/cocina')->assertOk()->assertSee('data-campo="agregado"', false);
    }

    public function test_unidades_nuevas_con_item_en_preparacion_o_pendiente(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 2, $this->gaseosa->id => 1])->assertOk();
        $factura = $this->pedidoDe($mesa);
        [$cerveza, $gaseosa] = $this->items($factura)->all();
        $this->actingAs($this->cocina());
        $this->estadoWeb($cerveza, 'en preparacion')->assertOk();

        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 1, $this->gaseosa->id => 2])->assertOk();
        $items = $this->items($factura);
        // Cerveza en preparación: ítem nuevo; gaseosa pendiente: se acumula
        $this->assertCount(3, $items);
        $this->assertSame(3, (int) $gaseosa->fresh()->cantidad);
        $this->assertSame(2, (int) $cerveza->fresh()->cantidad);
        $this->assertSame('en preparacion', $this->estado($cerveza));
        $nueva = $items->last();
        $this->assertSame([$this->cerveza->id, 1, 'pendiente'], [$nueva->producto_id, (int) $nueva->cantidad, $this->estado($nueva)]);
        $this->assertSame(97, $this->stock($this->botellas));
        $this->assertSame(97, $this->stock($this->latas));
    }

    public function test_precio_registrado_se_conserva_al_agregar_unidades(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 2])->assertOk();
        $factura = $this->pedidoDe($mesa);
        $this->cerveza->update(['precio' => 9000]);

        // Ítem aún pendiente, pero con otro precio registrado: no se mezclan precios
        $this->agregar($mesa, [$this->cerveza->id => 1])->assertOk();
        $items = $this->items($factura);
        $this->assertCount(2, $items);
        $this->assertSame(['8000.00', '9000.00'], $items->pluck('precio_unitario')->all());
        $this->assertSame('25000.00', $factura->fresh()->monto_total);
    }

    public function test_aumento_desde_la_edicion_de_un_item_ya_entregado(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 2, $this->gaseosa->id => 1])->assertOk();
        $factura = $this->pedidoDe($mesa);
        [$cerveza, $gaseosa] = $this->items($factura)->all();
        $this->actingAs($this->cocina());
        $this->estadoWeb($cerveza, 'entregado')->assertOk();
        $this->cerveza->update(['precio' => 9500]);

        $this->actingAs($this->admin());
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$cerveza->id}/update", ['cantidad' => 5])->assertOk()
            ->assertJsonPath('message', 'Se agregaron 3 unidades nuevas pendientes; las ya preparadas o entregadas no cambian.');
        $items = $this->items($factura);
        $this->assertCount(3, $items);
        $this->assertSame(2, (int) $cerveza->fresh()->cantidad);
        $this->assertSame('entregado', $this->estado($cerveza));
        $nueva = $items->last();
        // Etapa 05.3.1: las unidades nuevas usan el precio comercial VIGENTE (9.500), no el
        // registrado en la línea editada (8.000); las unidades ya registradas no cambian.
        $this->assertSame([3, 'pendiente', '9500.00'], [(int) $nueva->cantidad, $this->estado($nueva), $nueva->precio_unitario], 'precio vigente para las unidades nuevas');
        $this->assertSame('8000.00', $cerveza->fresh()->precio_unitario);
        $this->assertSame(95, $this->stock($this->botellas));
        $this->assertSame('49500.00', $factura->fresh()->monto_total);

        // Ítem pendiente: el aumento se aplica sobre el mismo ítem
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$gaseosa->id}/update", ['cantidad' => 4])->assertOk()
            ->assertJsonPath('message', 'Cantidad actualizada.');
        $this->assertCount(3, $this->items($factura));
        $this->assertSame(4, (int) $gaseosa->fresh()->cantidad);
        $this->assertSame(96, $this->stock($this->latas));

        // Disminuir un ítem entregado devuelve solo la diferencia
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$cerveza->id}/update", ['cantidad' => 1])->assertOk();
        $this->assertSame(96, $this->stock($this->botellas));
        $this->assertSame('entregado', $this->estado($cerveza));
    }

    public function test_aumento_de_un_producto_archivado_ya_entregado_se_rechaza(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->cerveza->id => 2])->assertOk();
        $factura = $this->pedidoDe($mesa);
        $item = $this->items($factura)->first();
        $this->actingAs($this->cocina());
        $this->estadoWeb($item, 'entregado')->assertOk();
        $this->cerveza->forceFill(['archivado_at' => now()])->save();

        $this->actingAs($this->admin());
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/update", ['cantidad' => 4])->assertStatus(409);
        $this->assertCount(1, $this->items($factura));
        $this->assertSame(98, $this->stock($this->botellas));
    }

    public function test_aumento_de_petacos_entregados_crea_un_petaco_nuevo_pendiente(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->petaco->id => 1], [$this->petaco->id => [
            ['producto_id' => $this->cerveza->id, 'cantidad' => 6],
            ['producto_id' => $this->gaseosa->id, 'cantidad' => 2],
        ]])->assertOk();
        $factura = $this->pedidoDe($mesa);
        $petaco = $this->items($factura)->first();
        $this->actingAs($this->cocina());
        $this->estadoWeb($petaco, 'entregado')->assertOk();
        $this->assertSame(94, $this->stock($this->botellas));

        $this->actingAs($this->admin());
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$petaco->id}/update", ['cantidad' => 3])->assertOk();
        $items = $this->items($factura);
        $this->assertCount(2, $items);
        $this->assertSame(1, (int) $petaco->fresh()->cantidad);
        $nuevo = $items->last();
        $this->assertSame([2, 'pendiente'], [(int) $nuevo->cantidad, $this->estado($nuevo)]);
        $this->assertSame([[$this->cerveza->id, 6], [$this->gaseosa->id, 2]],
            PetacoProducto::where('productosxfactura_id', $nuevo->id)->orderBy('id')->get()->map(fn ($c) => [$c->producto_id, $c->cantidad])->all());
        // Solo las unidades nuevas: 2 petacos x 6 cervezas y 2 x 2 gaseosas
        $this->assertSame(82, $this->stock($this->botellas));
        $this->assertSame(94, $this->stock($this->latas));
        $this->assertSame('270000.00', $factura->fresh()->monto_total);
    }
}
