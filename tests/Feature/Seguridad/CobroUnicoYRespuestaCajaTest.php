<?php

namespace Tests\Feature\Seguridad;

use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Models\RealtimeEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * 1) Una factura ya pagada no se vuelve a cobrar por el flujo normal de cobro,
 *    para ningún rol (incluido el administrador), ni por web ni por API: no se
 *    duplican métodos de pago ni se toca el inventario.
 * 2) La Caja POS responde correctamente tras registrar una venta (antes usaba la
 *    ruta inexistente "alquiler.list" y devolvía 500 con la venta ya confirmada).
 */
class CobroUnicoYRespuestaCajaTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $producto;

    private Inventario $insumo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->abrirCaja();

        $this->producto = Producto::create(['nombre' => 'Hamburguesa', 'precio' => 15000, 'categoria' => 'comida']);
        $this->insumo = Inventario::create([
            'producto_id' => $this->producto->id, 'nombre' => 'Pan hamburguesa', 'stock_inicial' => 100,
            'stock_minimo' => 5, 'unidad_medida' => 'und', 'descuento_inventario' => 1,
        ]);
    }

    /** Mesa con un pedido de 2 unidades ya cobrado por el flujo normal. */
    private function mesaCobrada(): array
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin())->post("/admin/mesas/{$mesa->id}/pedido/add", [
            'producto_id' => $this->producto->id, 'cantidad' => 2,
        ]);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 40000])
            ->assertRedirect(route('admin.mesas'))->assertSessionHas('success');

        $factura = Factura::where('mesa_id', $mesa->id)->firstOrFail();
        $this->assertSame('pagado', $factura->estatus);

        return [$mesa, $factura];
    }

    private function estado(Factura $factura): array
    {
        $factura->refresh();

        return [
            'estatus' => $factura->estatus,
            'monto_total' => (string) $factura->monto_total,
            'cambio' => (string) $factura->cambio,
            'metodos' => MetodoPago::where('factura_id', $factura->id)->orderBy('id')->get(['metodo', 'valor'])->toArray(),
            'items' => ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get(['producto_id', 'cantidad', 'precio_unitario'])->toArray(),
            'stock' => (string) $this->insumo->fresh()->stock_inicial,
            'facturas' => Factura::count(),
        ];
    }

    public function test_el_cobro_normal_funciona_una_vez_y_descuenta_inventario(): void
    {
        [, $factura] = $this->mesaCobrada();

        $this->assertSame(1, MetodoPago::where('factura_id', $factura->id)->count());
        $this->assertEquals(98, $this->insumo->fresh()->stock_inicial);
    }

    public function test_nadie_vuelve_a_cobrar_una_factura_pagada_por_web(): void
    {
        [$mesa, $factura] = $this->mesaCobrada();
        $antes = $this->estado($factura);

        foreach (['admin', 'cocina'] as $rol) {
            $this->actingAs($this->usuario($rol));

            $this->post("/admin/mesas/{$mesa->id}/checkout/pay", ['monto_efectivo' => 50000, 'monto_tarjeta' => 10000])
                ->assertRedirect(route('admin.mesas'))
                ->assertSessionHas('acceso_denegado');

            $this
                ->postJson("/admin/mesas/{$mesa->id}/checkout/pay", ['monto_efectivo' => 50000], ['X-Requested-With' => 'XMLHttpRequest'])
                ->assertStatus(409)
                ->assertJson(['success' => false]);

            // Envío explícito de la factura pagada con una clave nueva: también 409
            $this->cobrarMesa($mesa, ['monto_efectivo' => 50000], $factura, [], true)
                ->assertStatus(409)->assertJson(['success' => false]);
        }

        $this->assertSame($antes, $this->estado($factura));
    }

    public function test_nadie_vuelve_a_cobrar_una_factura_pagada_por_api_de_caja(): void
    {
        [$mesa, $factura] = $this->mesaCobrada();
        $antes = $this->estado($factura);
        $recobro = [
            'factura_id' => $factura->id, 'mesa_id' => $mesa->id, 'tipo' => 'pos', 'total' => 99999,
            'items' => [['producto_id' => $this->producto->id, 'cant' => 5, 'precio' => 15000]],
            'metodos' => [['metodo' => 'efectivo', 'valor' => 99999]],
        ];

        foreach (['admin', 'cocina'] as $rol) {
            Sanctum::actingAs($this->usuario($rol));

            $this->postJson('/api/caja', ['invoice' => $recobro])->assertStatus(409)->assertJson(['success' => false]);
            $this->putJson("/api/caja/{$factura->id}", ['invoice' => $recobro])->assertStatus(409);
        }

        $this->assertSame($antes, $this->estado($factura));
    }

    public function test_variantes_del_estado_pagada_tambien_bloquean_el_recobro(): void
    {
        $factura = $this->facturaPos($this->mesaNormal());
        $factura->forceFill(['estatus' => ' PAGADA '])->save();
        $antes = $this->estado($factura);
        Sanctum::actingAs($this->admin());

        $this->putJson("/api/caja/{$factura->id}", ['invoice' => [
            'factura_id' => $factura->id, 'total' => 1, 'medio_pago' => 'efectivo',
        ]])->assertStatus(409);

        $this->assertSame($antes, $this->estado($factura));
    }

    public function test_venta_nueva_en_caja_responde_correctamente_y_queda_registrada(): void
    {
        foreach (['admin', 'cocina'] as $rol) {
            Sanctum::actingAs($this->usuario($rol));

            $respuesta = $this->postJson('/api/caja', ['invoice' => [
                'tipo' => 'pos', 'total' => 30000, 'cambio' => 0,
                'items' => [['producto_id' => $this->producto->id, 'cant' => 2, 'precio' => 15000, 'desc' => 'Hamburguesa']],
                'medio_pago' => 'efectivo', 'idempotency_key' => $this->claveUnica(),
            ]]);

            $respuesta->assertOk()
                ->assertJson(['message' => 'Venta guardada', 'redirect' => route('admin.alquiler.list')])
                ->assertJsonStructure(['factura_id', 'numero_orden']);

            $id = $respuesta->json('factura_id');
            $this->assertDatabaseHas('facturas', ['id' => $id, 'tipo' => 'pos', 'estatus' => 'pagada', 'monto_total' => 30000]);
            $this->assertSame(1, MetodoPago::where('factura_id', $id)->count());
            $this->assertSame(2, (int) ProductoXFactura::where('factura_id', $id)->sum('cantidad'));
        }

        $this->assertEquals(96, $this->insumo->fresh()->stock_inicial); // 2 ventas x 2 unidades
    }

    public function test_cobro_de_pedido_pendiente_desde_caja_responde_correctamente(): void
    {
        $mesa = $this->mesaNormal();
        $pendiente = $this->facturaPos($mesa);
        Sanctum::actingAs($this->cocina());

        $cobro = ['factura_id' => $pendiente->id, 'mesa_id' => $mesa->id, 'tipo' => 'pos', 'total' => 10000,
            'items' => [], 'medio_pago' => 'efectivo', 'idempotency_key' => $this->claveUnica()];
        $this->postJson('/api/caja', ['invoice' => $cobro])->assertOk()->assertJson(['factura_id' => $pendiente->id]);

        $this->assertDatabaseHas('facturas', ['id' => $pendiente->id, 'estatus' => 'pagada']);
        $this->assertSame(1, MetodoPago::where('factura_id', $pendiente->id)->count());

        // Reintento del MISMO cobro (doble clic / reconexión, misma clave): misma respuesta, sin duplicar
        $this->postJson('/api/caja', ['invoice' => $cobro])->assertOk()->assertJson(['factura_id' => $pendiente->id, 'repetida' => true]);
        $this->assertSame(1, MetodoPago::where('factura_id', $pendiente->id)->count());

        // Un cobro NUEVO (otra clave) de la factura ya pagada se rechaza
        $this->postJson('/api/caja', ['invoice' => ['idempotency_key' => $this->claveUnica()] + $cobro])->assertStatus(409);
        $this->assertSame(1, MetodoPago::where('factura_id', $pendiente->id)->count());
    }

    public function test_un_fallo_posterior_al_commit_no_informa_error_de_la_venta(): void
    {
        // El evento en tiempo real se registra después de confirmar la venta
        RealtimeEvent::creating(fn () => throw new \RuntimeException('fallo simulado del evento'));
        Sanctum::actingAs($this->admin());

        $respuesta = $this->postJson('/api/caja', ['invoice' => [
            'tipo' => 'pos', 'total' => 15000,
            'items' => [['producto_id' => $this->producto->id, 'cant' => 1, 'precio' => 15000]],
            'medio_pago' => 'tarjeta', 'idempotency_key' => $this->claveUnica(),
        ]]);

        $respuesta->assertOk()->assertJson(['message' => 'Venta guardada']);
        $this->assertDatabaseHas('facturas', ['id' => $respuesta->json('factura_id'), 'estatus' => 'pagada']);
        $this->assertDatabaseHas('metodos_pago', ['factura_id' => $respuesta->json('factura_id'), 'metodo' => 'tarjeta']);
    }

    public function test_actualizar_venta_pendiente_responde_correctamente(): void
    {
        $pendiente = $this->facturaPos($this->mesaNormal());
        Sanctum::actingAs($this->cocina());

        // Actualiza datos del cliente de la venta pendiente
        $this->putJson("/api/caja/{$pendiente->id}", ['invoice' => [
            'factura_id' => $pendiente->id, 'cliente' => ['nombre' => 'Cliente Mesa', 'nit' => '900'],
        ]])->assertOk()->assertJson(['message' => 'Venta actualizada']);
        $this->assertDatabaseHas('facturas', ['id' => $pendiente->id, 'persona' => 'Cliente Mesa', 'nit' => '900', 'estatus' => 'pendiente']);

        // Etapa 04: ya no registra pagos ni cambia totales de una venta no cobrada
        $this->putJson("/api/caja/{$pendiente->id}", ['invoice' => [
            'factura_id' => $pendiente->id, 'total' => 12000, 'medio_pago' => 'qr',
        ]])->assertStatus(422);
        $this->assertDatabaseCount('metodos_pago', 0);
        $this->assertDatabaseHas('facturas', ['id' => $pendiente->id, 'monto_total' => 10000]);
    }

    public function test_la_rectificacion_administrativa_sigue_separada_del_cobro(): void
    {
        [$mesa, $factura] = $this->mesaCobrada();
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();

        // Cocina no rectifica facturas pagadas
        $this->actingAs($this->cocina())
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/update", ['cantidad' => 1])
            ->assertForbidden();
        $this->assertDatabaseHas('productosxfactura', ['id' => $item->id, 'cantidad' => 2]);

        // Etapa 04: tampoco el administrador rectifica ítems de una factura pagada.
        // El permiso queda reservado para el futuro proceso formal de anulación.
        $this->actingAs($this->admin())
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/update", ['cantidad' => 1])
            ->assertForbidden();
        $this->assertDatabaseHas('productosxfactura', ['id' => $item->id, 'cantidad' => 2]);
        $this->assertTrue($this->admin()->can('facturas.modificar_pagadas'));
        $this->assertFalse($this->cocina()->can('facturas.modificar_pagadas'));
    }
}
