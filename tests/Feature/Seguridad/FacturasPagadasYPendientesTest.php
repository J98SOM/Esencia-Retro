<?php

namespace Tests\Feature\Seguridad;

use App\Models\Factura;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cocina cobra y gestiona pedidos pendientes (incluso de turnos anteriores),
 * pero no modifica ni elimina facturas ya pagadas. Desde la etapa 04 tampoco la
 * administración las altera (requiere anulación formal); conserva la consulta
 * del historial completo. Se verifica en rutas web y API.
 */
class FacturasPagadasYPendientesTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    /** Pedido con dos ítems en la mesa, creado por el admin con caja abierta. */
    private function pedidoConItems(Mesa $mesa): Factura
    {
        $this->actingAs($this->admin());
        foreach (['Arepa' => 5000, 'Jugo' => 4000] as $nombre => $precio) {
            $producto = Producto::create(['nombre' => $nombre, 'precio' => $precio, 'categoria' => 'comida']);
            $this->post("/admin/mesas/{$mesa->id}/pedido/add", ['producto_id' => $producto->id, 'cantidad' => 1]);
        }

        return Factura::where('mesa_id', $mesa->id)->latest('id')->firstOrFail();
    }

    /** Factura pendiente que quedó de un turno anterior ya cerrado. */
    private function pendienteDeTurnoAnterior(Mesa $mesa): Factura
    {
        $factura = $this->facturaPos($mesa);
        $factura->forceFill(['updated_at' => now()->subDay()])->saveQuietly();

        return $factura;
    }

    private function snapshot(Factura $factura): array
    {
        $factura->refresh();

        return [
            'estatus' => $factura->estatus,
            'monto_total' => (string) $factura->monto_total,
            'cambio' => (string) $factura->cambio,
            'items' => ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get(['id', 'cantidad'])->toArray(),
            'pagos' => \App\Models\MetodoPago::where('factura_id', $factura->id)->count(),
        ];
    }

    public function test_cocina_cobra_mesa_pendiente_de_un_turno_anterior(): void
    {
        $mesa = $this->mesaNormal();
        $pendiente = $this->pendienteDeTurnoAnterior($mesa);
        $this->abrirCaja()->forceFill(['last_factura_id' => $pendiente->id])->save();

        $cocina = $this->cocina();

        // Visible en API y listado aunque sea de un turno anterior
        Sanctum::actingAs($cocina);
        $this->assertContains($pendiente->id, collect($this->getJson('/api/caja')->json('data'))->pluck('id')->all());
        $this->getJson("/api/caja/{$pendiente->id}")->assertOk();

        // Cobro desde la mesa
        $this->actingAs($cocina);
        $this->get("/admin/mesas/{$mesa->id}/checkout")->assertOk();
        $this->cobrarMesa($mesa, ['monto_efectivo' => 10000], $pendiente)->assertRedirect(route('admin.mesas'));
        $this->assertDatabaseHas('facturas', ['id' => $pendiente->id, 'estatus' => 'pagado']);

        // Tras el cobro sigue visible: se pagó (actualizó) dentro del turno abierto
        $this->getJson("/api/caja/{$pendiente->id}")->assertOk();
    }

    public function test_cocina_gestiona_items_de_pedido_pendiente_de_turno_anterior(): void
    {
        $mesa = $this->mesaNormal();
        $this->abrirCaja();
        $factura = $this->pedidoConItems($mesa);
        $factura->forceFill(['updated_at' => now()->subDay()])->saveQuietly();
        \App\Models\AperturaCaja::query()->update(['last_factura_id' => $factura->id, 'fecha_apertura' => now()]);
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();

        $this->actingAs($this->cocina())
            ->withHeader("X-Requested-With", "XMLHttpRequest")
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/update", ["cantidad" => 3])
            ->assertOk();
        $this->assertDatabaseHas('productosxfactura', ['id' => $item->id, 'cantidad' => 3]);
    }

    public function test_cocina_registra_venta_por_api_de_una_factura_pendiente_anterior(): void
    {
        $mesa = $this->mesaNormal();
        $pendiente = $this->pendienteDeTurnoAnterior($mesa);
        $this->abrirCaja()->forceFill(['last_factura_id' => $pendiente->id])->save();
        Sanctum::actingAs($this->cocina());

        $respuesta = $this->postJson('/api/caja', ['invoice' => [
            'factura_id' => $pendiente->id, 'mesa_id' => $mesa->id, 'tipo' => 'pos', 'total' => 10000,
            'items' => [], 'medio_pago' => 'efectivo', 'idempotency_key' => $this->claveUnica(),
        ]]);

        $respuesta->assertOk()->assertJson(['factura_id' => $pendiente->id]);
        $this->assertDatabaseHas('facturas', ['id' => $pendiente->id, 'estatus' => 'pagada']);
    }

    public function test_cocina_no_vuelve_a_cobrar_una_factura_pagada(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $factura = $this->facturaPos($mesa, 'pagado');
        $antes = $this->snapshot($factura);

        $this->actingAs($this->cocina());
        $this->post("/admin/mesas/{$mesa->id}/checkout/pay", ['monto_efectivo' => 50000])
            ->assertRedirect(route('admin.mesas'))->assertSessionHas('acceso_denegado');
        $this->postJson("/admin/mesas/{$mesa->id}/checkout/pay", ['monto_efectivo' => 50000])->assertStatus(409);

        $this->assertSame($antes, $this->snapshot($factura));
    }

    public function test_cocina_y_mesero_no_modifican_items_de_factura_pagada(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $factura = $this->pedidoConItems($mesa);
        $factura->forceFill(['estatus' => 'pagado'])->save();
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();
        $antes = $this->snapshot($factura);

        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")->assertForbidden();
            $this->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/update", ['cantidad' => 9])->assertForbidden();
            $this->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/petaco-items", ['items' => []])->assertForbidden();
            $this->assertDenegadoWeb($this->delete("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}"));
        }

        $this->assertSame($antes, $this->snapshot($factura));
    }

    public function test_cocina_no_modifica_ni_elimina_factura_pagada_por_api(): void
    {
        $this->abrirCaja();
        $factura = $this->facturaPos($this->mesaNormal(), 'pagado'); // del turno actual
        $antes = $this->snapshot($factura);
        Sanctum::actingAs($this->cocina());

        $this->getJson("/api/caja/{$factura->id}")->assertOk(); // puede consultarla y reimprimirla
        $this->putJson("/api/caja/{$factura->id}", ['invoice' => [
            'factura_id' => $factura->id, 'total' => 1, 'items' => [],
        ]])->assertStatus(409);
        $this->postJson('/api/caja', ['invoice' => [
            'factura_id' => $factura->id, 'tipo' => 'pos', 'total' => 1, 'items' => [],
        ]])->assertStatus(409);
        $this->deleteJson("/api/caja/{$factura->id}")->assertForbidden();

        $this->assertSame($antes, $this->snapshot($factura));
    }

    public function test_cocina_reimprime_recibo_pagado_del_turno(): void
    {
        $this->abrirCaja();
        $factura = $this->facturaPos($this->mesaNormal(), 'pagado');

        $this->actingAs($this->cocina())->get("/admin/factura/{$factura->id}/pos-receipt")->assertOk();
    }

    public function test_admin_conserva_el_historial_pero_no_altera_facturas_pagadas(): void
    {
        // Etapa 04: una factura pagada es inmutable para todos los roles. Corregirla
        // requiere un proceso formal de anulación (pendiente), no una edición directa.
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $factura = $this->pedidoConItems($mesa);
        $factura->forceFill(['estatus' => 'pagado'])->save();
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();

        $this->actingAs($this->admin())
            ->withHeader("X-Requested-With", "XMLHttpRequest")
            ->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}")
            ->assertForbidden();
        $this->assertDatabaseHas('productosxfactura', ['id' => $item->id]);

        // Historial completo, incluidas pagadas de turnos anteriores (lectura sí)
        $antigua = $this->facturaPos($this->mesaNormal(), 'pagado');
        $antigua->forceFill(['updated_at' => now()->subWeek()])->saveQuietly();
        \App\Models\AperturaCaja::query()->update(['last_factura_id' => $antigua->id + 1, 'fecha_apertura' => now()]);

        Sanctum::actingAs($this->admin());
        $this->getJson("/api/caja/{$antigua->id}")->assertOk();
        $this->deleteJson("/api/caja/{$antigua->id}")->assertStatus(409);
        $this->assertDatabaseHas('facturas', ['id' => $antigua->id]);

        // Un pedido pendiente antiguo sí se puede eliminar
        $pendiente = $this->pendienteDeTurnoAnterior($this->mesaNormal());
        $this->deleteJson("/api/caja/{$pendiente->id}")->assertOk()->assertJson(['deleted' => true]);
        $this->assertDatabaseMissing('facturas', ['id' => $pendiente->id]);
    }
}
