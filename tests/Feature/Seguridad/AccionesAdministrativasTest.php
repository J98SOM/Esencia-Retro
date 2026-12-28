<?php

namespace Tests\Feature\Seguridad;

use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cocina y mesero no pueden ejecutar acciones administrativas por POST directo,
 * y las acciones denegadas no modifican la base de datos.
 */
class AccionesAdministrativasTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    public function test_cocina_y_mesero_no_pueden_gestionar_productos(): void
    {
        $producto = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);

        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->assertDenegadoWeb($this->post('/admin/productos', ['nombre' => 'X', 'precio' => 1, 'categoria' => 'y']));
            $this->assertDenegadoWeb($this->post("/admin/productos/{$producto->id}", ['nombre' => 'Hack', 'precio' => 1, 'categoria' => 'y']));
            $this->assertDenegadoWeb($this->post("/admin/productos/{$producto->id}/delete"));
        }

        $this->assertDatabaseCount('productos', 1);
        $this->assertDatabaseHas('productos', ['id' => $producto->id, 'nombre' => 'Cerveza', 'precio' => 8000]);
    }

    public function test_cocina_y_mesero_no_pueden_modificar_inventario(): void
    {
        $insumo = Inventario::create([
            'nombre' => 'Pan', 'stock_inicial' => 20, 'stock_minimo' => 5,
            'unidad_medida' => 'und', 'descuento_inventario' => 1,
        ]);
        $datos = ['nombre' => 'Pan', 'stock_inicial' => 999, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1];

        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->assertDenegadoWeb($this->post('/admin/inventario', $datos));
            $this->assertDenegadoWeb($this->post("/admin/inventario/{$insumo->id}", $datos));
            $this->assertDenegadoWeb($this->post("/admin/inventario/{$insumo->id}/delete"));
        }

        $this->assertDatabaseCount('inventarios', 1);
        $this->assertDatabaseHas('inventarios', ['id' => $insumo->id, 'stock_inicial' => 20]);
    }

    public function test_cocina_y_mesero_no_pueden_administrar_mesas(): void
    {
        $mesa = $this->mesaNormal();

        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->assertDenegadoWeb($this->post('/admin/mesas', ['nombre' => 'Mesa X', 'capacidad' => 2]));
            $this->assertDenegadoWeb($this->post("/admin/mesas/{$mesa->id}/delete"));
        }

        $this->assertSame(1, Mesa::count());
    }

    public function test_mesero_no_puede_abrir_ni_cerrar_caja_ni_cobrar(): void
    {
        $this->actingAs($this->mesero());
        $this->assertDenegadoWeb($this->post('/admin/caja/apertura', ['trabajador' => 'X', 'monto_inicial' => 1000]));
        $this->assertDatabaseCount('aperturas_caja', 0);

        $caja = $this->abrirCaja();
        $this->assertDenegadoWeb($this->post('/admin/caja/cierre', []));
        $this->assertDatabaseHas('aperturas_caja', ['id' => $caja->id, 'estado' => 'abierta']);

        $mesa = $this->mesaNormal();
        $factura = $this->facturaPos($mesa);
        $this->assertDenegadoWeb($this->post("/admin/mesas/{$mesa->id}/checkout/pay", ['monto_efectivo' => 10000]));
        $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'estatus' => 'pendiente']);
        $this->assertDatabaseCount('metodos_pago', 0);
    }

    public function test_cobro_ajax_denegado_responde_403_json(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $this->facturaPos($mesa);

        $this->actingAs($this->mesero())
            ->postJson("/admin/mesas/{$mesa->id}/checkout/pay", ['monto_efectivo' => 10000])
            ->assertForbidden()
            ->assertJson(['success' => false]);
    }

    public function test_solo_admin_abre_y_cierra_caja(): void
    {
        // Cocina: apertura denegada, sin cambios
        $this->actingAs($this->cocina());
        $this->assertDenegadoWeb($this->post('/admin/caja/apertura', ['trabajador' => 'Cocina', 'monto_inicial' => 1000]));
        $this->assertDatabaseCount('aperturas_caja', 0);

        // Admin: apertura permitida
        $this->actingAs($this->admin());
        $this->post('/admin/caja/apertura', ['trabajador' => 'Admin', 'monto_inicial' => 1000])->assertSessionHas('success');
        $caja = \App\Models\AperturaCaja::where('estado', 'abierta')->firstOrFail();

        // Cocina: cierre denegado, la caja sigue abierta
        $this->actingAs($this->cocina());
        $this->assertDenegadoWeb($this->post('/admin/caja/cierre', ['monto_final' => 0, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')]));
        $this->assertDatabaseHas('aperturas_caja', ['id' => $caja->id, 'estado' => 'abierta']);

        // Admin: cierre permitido
        $this->actingAs($this->admin());
        $this->post('/admin/caja/cierre', ['monto_final' => 1000, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')]);
        $this->assertDatabaseMissing('aperturas_caja', ['id' => $caja->id, 'estado' => 'abierta']);
    }

    public function test_cocina_cobra_mesas_con_caja_abierta_por_admin(): void
    {
        $this->abrirCaja();
        $this->actingAs($this->cocina());

        $mesa = $this->mesaNormal();
        $factura = $this->facturaPos($mesa);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 10000], $factura)->assertRedirect(route('admin.mesas'));
        $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'estatus' => 'pagado']);
    }

    public function test_mesero_no_accede_a_cocina_ni_cambia_estados(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin())->post("/admin/mesas/{$mesa->id}/pedido/add", [
            'producto_id' => Producto::create(['nombre' => 'Arepa', 'precio' => 5000, 'categoria' => 'comida'])->id,
            'cantidad' => 1,
        ]);
        $item = \App\Models\ProductoXFactura::firstOrFail();

        $this->actingAs($this->mesero());
        $this->assertDenegadoWeb($this->post("/admin/cocina/item/{$item->id}/status", ['estatus' => 'entregado']));
        $this->assertDatabaseHas('estatusxfactura', ['productosxfactura_id' => $item->id, 'estatus' => 'pendiente']);

        $this->actingAs($this->cocina())
            ->post("/admin/cocina/item/{$item->id}/status", ['estatus' => 'en preparacion'])
            ->assertRedirect(route('admin.cocina'));
        $this->assertDatabaseHas('estatusxfactura', ['productosxfactura_id' => $item->id, 'estatus' => 'en preparacion']);
    }

    public function test_cocina_y_mesero_no_gestionan_alquileres(): void
    {
        $alquiler = $this->facturaAlquiler();
        $invoice = json_encode(['cliente' => ['nombre' => 'Hack'], 'items' => [], 'total' => 1]);

        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->assertDenegadoWeb($this->get("/admin/alquiler/{$alquiler->id}/edit"));
            $this->assertDenegadoWeb($this->post('/admin/alquiler/store', ['invoice' => $invoice]));
            $this->assertDenegadoWeb($this->post('/admin/alquiler/update', ['invoice' => $invoice]));
            $this->assertDenegadoWeb($this->delete("/admin/alquiler/{$alquiler->id}"));
        }

        $this->assertDatabaseCount('facturas', 1);
        $this->assertDatabaseHas('facturas', ['id' => $alquiler->id, 'persona' => 'Cliente Evento']);
    }
}
