<?php

namespace Tests\Feature\Integridad;

use App\Events\PedidoActualizado;
use App\Models\AperturaCaja;
use App\Models\EstatusXFactura;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04.1 - puntos 5, 6 y 7: recibo solo tras el cobro confirmado, identidad
 * del turno en el cierre y estados de cocina atómicos.
 */
class CobroCierreCocinaTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    private function turno(): AperturaCaja
    {
        $this->actingAs($this->admin())->post('/admin/caja/apertura', ['trabajador' => 'T', 'monto_inicial' => 0]);

        return AperturaCaja::where('estado', 'abierta')->firstOrFail();
    }

    private function pedido(Mesa $mesa, int $cantidad = 2): Factura
    {
        $p = Producto::firstOrCreate(['nombre' => 'Hamburguesa'], ['precio' => 35000, 'categoria' => 'comida']);
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => [$p->id => $cantidad]])->assertOk();

        return Factura::where('mesa_id', $mesa->id)->latest('id')->firstOrFail();
    }

    // ---- 5. Cobro y recibo ----------------------------------------------------

    public function test_la_vista_de_cobro_no_arma_ni_imprime_recibos_antes_de_confirmar(): void
    {
        // R5: antes el recibo se construía en el navegador y se imprimía antes del envío
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->pedido($mesa);
        $html = $this->get("/admin/mesas/{$mesa->id}/checkout")->assertOk()->getContent();

        $this->assertStringNotContainsString('printWindow.document.write(html)', $html);
        $this->assertStringNotContainsString('this.submit()', $html);
        $this->assertStringContainsString('await fetch(checkoutForm.action', $html);
        // El recibo se abre desde la ruta de recibos POS con el ID confirmado por el servidor
        $this->assertStringContainsString(json_encode(route('admin.pos.receipt', ['id' => '__FACTURA__'])), $html);
        $this->assertMatchesRegularExpression('/respuesta\.ok && datos && datos\.success && datos\.factura_id\)\s*\{\s*const abierto = quiereImprimir \? abrirRecibo\(datos\.factura_id/', $html);
        $this->assertStringContainsString('id="checkout-resultado"', $html);
    }

    public function test_cobro_confirmado_devuelve_la_factura_y_el_recibo_muestra_lo_guardado(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa);
        $clave = $this->claveUnica();
        $datos = ['factura_id' => $factura->id, 'idempotency_key' => $clave, 'total_esperado' => '70000.00', 'monto_efectivo' => 50000, 'monto_tarjeta' => 30000];

        $r = $this->postJson("/admin/mesas/{$mesa->id}/checkout/pay", $datos, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertJson(['success' => true, 'repetida' => false, 'factura_id' => $factura->id, 'total' => '70000.00', 'cambio' => '10000.00']);

        // Recibo (reimprimible) con los datos guardados en el servidor
        for ($i = 0; $i < 2; $i++) {
            $this->get(route('admin.pos.receipt', ['id' => $r->json('factura_id')]))->assertOk()
                ->assertSee($factura->numero_orden)->assertSee('70.000')->assertSee('10.000');
        }

        // Reintento tras perder la respuesta (misma clave y datos): el mismo cobro, sin duplicar
        $this->postJson("/admin/mesas/{$mesa->id}/checkout/pay", $datos, ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
            ->assertJson(['success' => true, 'repetida' => true, 'factura_id' => $factura->id]);
        $this->assertSame(2, MetodoPago::where('factura_id', $factura->id)->count());
        $this->assertSame(1, Factura::whereNotNull('pagada_at')->count());
    }

    public function test_cobro_rechazado_no_deja_factura_pagada_para_imprimir(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa);

        $this->cobrarMesa($mesa, ['monto_efectivo' => 1000], $factura, [], true)->assertStatus(422)->assertJson(['success' => false]);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 80000], $factura, ['total_esperado' => '35000.00'], true)->assertStatus(409);

        $this->assertNull($factura->fresh()->pagada_at);
        $this->assertSame('pendiente', $factura->fresh()->estatus);
        $this->assertSame(0, MetodoPago::count());

        // Abrir manualmente el recibo de un pedido sin cobrar no lo presenta como pagado
        $html = $this->withHeaders(['X-Requested-With' => ''])->get(route('admin.pos.receipt', ['id' => $factura->id]))->assertOk()->getContent();
        $this->assertStringContainsString('No es comprobante de pago', $html);
        $this->assertStringContainsString('if (!false) return;', $html); // sin impresión automática
    }

    public function test_recibo_pagado_muestra_la_fecha_real_de_cobro_y_se_imprime(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 70000], $factura, [], true)->assertOk();
        $factura->refresh();

        $html = $this->withHeaders(['X-Requested-With' => ''])->get(route('admin.pos.receipt', ['id' => $factura->id]))->assertOk()->getContent();
        $this->assertStringNotContainsString('No es comprobante de pago', $html);
        $this->assertStringContainsString($factura->pagada_at->format('d/m/Y H:i'), $html);
        $this->assertStringContainsString('if (!true) return;', $html);

        // Histórica sin fecha de cobro ni de creación: no se inventa la hora actual
        $historica = Factura::create(['tipo' => 'pos', 'numero_orden' => '0901', 'fecha' => '2026-01-15', 'mesa_id' => $mesa->id, 'estatus' => 'pagado', 'monto_total' => 1000, 'cambio' => 0]);
        \Illuminate\Support\Facades\DB::table('facturas')->where('id', $historica->id)->update(['created_at' => null, 'pagada_at' => null]);
        $html = $this->get(route('admin.pos.receipt', ['id' => $historica->id]))->assertOk()->getContent();
        $this->assertStringContainsString('15/01/2026', $html);
        $this->assertStringNotContainsString(now()->format('d/m/Y H:i'), $html);
    }

    // ---- 6. Identidad del turno ---------------------------------------------

    public function test_formulario_de_cierre_antiguo_no_cierra_el_turno_nuevo(): void
    {
        // R6: antes el formulario del turno A cerraba el turno B
        $turnoA = $this->turno();
        $this->post('/admin/caja/cierre', ['monto_final' => 0, 'turno_id' => $turnoA->id])->assertSessionHas('success');
        $this->post('/admin/caja/apertura', ['trabajador' => 'B', 'monto_inicial' => 50000]);
        $turnoB = AperturaCaja::where('estado', 'abierta')->firstOrFail();

        $this->post('/admin/caja/cierre', ['monto_final' => 0, 'turno_id' => $turnoA->id])
            ->assertSessionHas('error', fn ($m) => str_contains($m, "turno #{$turnoA->id} ya fue cerrado") && str_contains($m, "turno #{$turnoB->id}"));

        $b = $turnoB->fresh();
        $this->assertSame('abierta', $b->estado);
        $this->assertNull($b->fecha_cierre);
        $this->assertNull($b->monto_final);
        $this->assertNull($b->efectivo_esperado);

        // Sin identificador: rechazado
        $this->post('/admin/caja/cierre', ['monto_final' => 0])->assertSessionHasErrors('turno_id');
        $this->assertSame('abierta', $turnoB->fresh()->estado);

        // El formulario actual sí cierra el turno B
        $html = $this->get('/admin/caja')->assertOk()->getContent();
        $this->assertStringContainsString('name="turno_id" value="'.$turnoB->id.'"', $html);
        $this->post('/admin/caja/cierre', ['monto_final' => 50000, 'turno_id' => $turnoB->id])->assertSessionHas('success');
        $this->assertSame('cerrada', $turnoB->fresh()->estado);
        $this->assertSame('cerrada', $turnoA->fresh()->estado);
    }

    // ---- 7. Estados de cocina -------------------------------------------------

    public function test_cocina_actualiza_pedido_pendiente_y_notifica_despues_del_commit(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa);
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();
        Event::fake([PedidoActualizado::class]);

        $this->actingAs($this->cocina())->withHeaders(['X-Requested-With' => ''])->post("/admin/cocina/item/{$item->id}/status", ['estatus' => 'en preparacion'])->assertSessionHas('success');

        $this->assertSame('en preparacion', EstatusXFactura::where('productosxfactura_id', $item->id)->value('estatus'));
        Event::assertDispatched(PedidoActualizado::class, fn ($e) => (int) $e->mesaId === $mesa->id);
    }

    public function test_cocina_no_modifica_items_de_facturas_cobradas(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa);
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();
        $this->cobrarMesa($mesa, ['monto_efectivo' => 70000], $factura, [], true)->assertOk();
        Event::fake([PedidoActualizado::class]);

        $this->actingAs($this->cocina())->post("/admin/cocina/item/{$item->id}/status", ['estatus' => 'pendiente'])->assertNotFound();

        $this->assertSame('entregado', EstatusXFactura::where('productosxfactura_id', $item->id)->value('estatus'));
        Event::assertNotDispatched(PedidoActualizado::class);
    }
}
