<?php

namespace Tests\Concurrencia;

use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04 - Bloque B con concurrencia REAL (procesos y conexiones MySQL
 * independientes): inventario sin actualizaciones perdidas ni sobreventa, y
 * dos trabajadores modificando el mismo pedido.
 */
class ConcurrenciaInventarioTest extends TestCase
{
    use ConUsuariosPorRol, ConcurrenciaReal;

    private Producto $cerveza;

    private Inventario $botellas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->botellas = Inventario::create(['producto_id' => $this->cerveza->id, 'nombre' => 'Botella cerveza',
            'stock_inicial' => 100, 'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
    }

    private function ventaApi(string $token, string $clave, int $cantidad): array
    {
        return [
            'metodo' => 'POST', 'uri' => '/api/caja', 'token' => $token, 'json' => true,
            'datos' => ['invoice' => [
                'items' => [['producto_id' => $this->cerveza->id, 'cant' => $cantidad]],
                'medio_pago' => 'efectivo', 'idempotency_key' => $clave,
            ]],
        ];
    }

    public function test_ventas_simultaneas_del_mismo_producto_no_pierden_descuentos(): void
    {
        // Reproducción C02: antes 8 ventas simultáneas dejaban 98 en lugar de 92
        $this->abrirCaja();
        $token = $this->cocina()->createToken('concurrencia')->plainTextToken;

        $peticiones = [];
        for ($i = 1; $i <= 8; $i++) {
            $peticiones[] = $this->ventaApi($token, "venta-inventario-{$i}", 1);
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame(array_fill(0, 8, 200), $this->estados($resultados), json_encode($resultados));
        $this->assertSame(92, (int) $this->botellas->fresh()->stock_inicial);
        $this->assertSame(8, Factura::whereNotNull('pagada_at')->count());
        $this->assertSame(-8, (int) DB::table('movimientos_inventario')->sum('cantidad'));
    }

    public function test_ventas_simultaneas_no_sobrevenden_el_inventario(): void
    {
        $this->abrirCaja();
        $this->botellas->update(['stock_inicial' => 10]);
        $token = $this->cocina()->createToken('concurrencia')->plainTextToken;

        // 6 ventas de 3 unidades sobre 10 disponibles: solo caben 3 (9 unidades)
        $peticiones = [];
        for ($i = 1; $i <= 6; $i++) {
            $peticiones[] = $this->ventaApi($token, "venta-sobreventa-{$i}", 3);
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame([200, 200, 200, 409, 409, 409], $this->estados($resultados), json_encode($resultados));
        $this->assertSame(1, (int) $this->botellas->fresh()->stock_inicial);
        $this->assertSame(3, Factura::count(), 'Las ventas rechazadas no dejan factura');
        $this->assertSame(9, (int) ProductoXFactura::sum('cantidad'));
        $this->assertSame(-9, (int) DB::table('movimientos_inventario')->sum('cantidad'));
        $this->assertSame(3, (int) DB::table('secuencias_factura')->where('tipo', 'pos')->value('ultimo'), 'Los rechazos no consumen consecutivos');
    }

    public function test_dos_trabajadores_modifican_el_mismo_pedido(): void
    {
        $this->abrirCaja();
        $mesa = Mesa::create(['nombre' => 'Mesa C', 'capacidad' => 4, 'es_admin' => false]);
        $empanada = Producto::create(['nombre' => 'Empanada', 'precio' => 3000, 'categoria' => 'comida']);
        $this->actingAs($this->admin())
            ->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => [$this->cerveza->id => 5, $empanada->id => 1]])
            ->assertOk();
        $factura = Factura::where('mesa_id', $mesa->id)->firstOrFail();
        $item = ProductoXFactura::where('factura_id', $factura->id)->where('producto_id', $this->cerveza->id)->firstOrFail();
        $this->assertSame(95, (int) $this->botellas->fresh()->stock_inicial);

        $cocina = $this->cocina();
        $mesero = $this->mesero();
        $cabeceras = ['X-Requested-With' => 'XMLHttpRequest'];
        $resultados = $this->enParalelo([
            // Uno retira la cerveza, otros cambian su cantidad y agregan más
            ['metodo' => 'DELETE', 'uri' => "/admin/mesas/{$mesa->id}/pedido/item/{$item->id}", 'usuario_id' => $cocina->id, 'cabeceras' => $cabeceras],
            ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/update", 'usuario_id' => $mesero->id, 'cabeceras' => $cabeceras, 'datos' => ['cantidad' => 8]],
            ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/update", 'usuario_id' => $cocina->id, 'cabeceras' => $cabeceras, 'datos' => ['cantidad' => 2]],
            ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/add", 'usuario_id' => $mesero->id, 'cabeceras' => $cabeceras, 'datos' => ['products' => [$this->cerveza->id => 1]]],
        ]);

        foreach ($resultados as $r) {
            $this->assertContains($r['status'], [200, 404, 409], $r['cuerpo']); // 404: el ítem ya fue retirado
        }

        // Sea cual sea el orden, el inventario coincide exactamente con lo que quedó en el pedido
        $enPedido = (int) ProductoXFactura::where('factura_id', $factura->id)->where('producto_id', $this->cerveza->id)->sum('cantidad');
        $this->assertSame(100 - $enPedido, (int) $this->botellas->fresh()->stock_inicial, json_encode($resultados));
        $this->assertSame(-$enPedido, (int) DB::table('movimientos_inventario')->sum('cantidad'));
        $this->assertSame(1, Factura::where('mesa_id', $mesa->id)->where('estatus', 'pendiente')->count());

        // El total del pedido refleja exactamente sus ítems
        $total = (float) ProductoXFactura::where('factura_id', $factura->id)->get()->sum(fn ($i) => $i->cantidad * $i->precio_unitario);
        $this->assertSame($total, (float) $factura->fresh()->monto_total);
    }
}
