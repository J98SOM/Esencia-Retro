<?php

namespace Tests\Feature\Integridad;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Caja\Arqueo;
use App\Support\Consecutivos;
use App\Support\Dinero;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04 - Bloque A: validación monetaria, idempotencia, consecutivos y caja.
 */
class VentasCobrosCajaTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $hamburguesa;

    private Inventario $pan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->hamburguesa = Producto::create(['nombre' => 'Hamburguesa', 'precio' => 15000, 'categoria' => 'comida']);
        $this->pan = Inventario::create(['producto_id' => $this->hamburguesa->id, 'nombre' => 'Pan', 'stock_inicial' => 50,
            'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
    }

    private function abrirTurno(int $montoInicial = 0): AperturaCaja
    {
        $this->actingAs($this->admin())->post('/admin/caja/apertura', ['trabajador' => 'Turno', 'monto_inicial' => $montoInicial])
            ->assertSessionHas('success');

        return AperturaCaja::where('estado', 'abierta')->firstOrFail();
    }

    private function pedido(Mesa $mesa, Producto $producto, int $cantidad): Factura
    {
        $this->post("/admin/mesas/{$mesa->id}/pedido/add", ['producto_id' => $producto->id, 'cantidad' => $cantidad])
            ->assertSessionHasNoErrors();

        return Factura::where('mesa_id', $mesa->id)->where('estatus', 'pendiente')->latest('id')->firstOrFail();
    }

    private function venta(array $invoice, ?string $clave = null)
    {
        return $this->postJson('/api/caja', ['invoice' => $invoice + ['idempotency_key' => $clave ?? $this->claveUnica()]]);
    }

    private function stock(): int
    {
        return (int) $this->pan->fresh()->stock_inicial;
    }

    // ---- 2. Validación monetaria --------------------------------------------

    public function test_el_precio_lo_fija_el_servidor_aunque_el_cliente_lo_manipule(): void
    {
        $this->abrirTurno();
        Sanctum::actingAs($this->cocina());

        // Precio manipulado en el ítem: se ignora y se usa el del producto
        $r = $this->venta(['items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 2, 'precio' => 1]], 'medio_pago' => 'efectivo'])->assertOk();
        $this->assertDatabaseHas('facturas', ['id' => $r->json('factura_id'), 'monto_total' => 30000]);
        $this->assertDatabaseHas('productosxfactura', ['factura_id' => $r->json('factura_id'), 'precio_unitario' => 15000]);
        $this->assertDatabaseHas('metodos_pago', ['factura_id' => $r->json('factura_id'), 'metodo' => 'efectivo', 'valor' => 30000]);

        // Total manipulado: se rechaza sin crear nada
        $facturas = Factura::count();
        $this->venta(['total' => 1, 'items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 2]], 'medio_pago' => 'efectivo'])
            ->assertStatus(409);
        $this->assertSame($facturas, Factura::count());
        $this->assertSame(48, $this->stock());
    }

    public function test_los_pedidos_conservan_el_precio_registrado_al_agregar(): void
    {
        $this->abrirTurno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, $this->hamburguesa, 1);

        $this->hamburguesa->update(['precio' => 99000]); // cambio de precio posterior
        $this->get("/admin/mesas/{$mesa->id}/checkout")->assertOk()->assertViewHas('total', 15000);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 15000], $factura)->assertSessionHas('success');

        $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'monto_total' => 15000, 'estatus' => 'pagado']);
    }

    public function test_pagos_insuficientes_o_negativos_se_rechazan_sin_cambios(): void
    {
        $this->abrirTurno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, $this->hamburguesa, 2); // 30.000

        $this->cobrarMesa($mesa, ['monto_efectivo' => 29999.99], $factura, [], true)->assertStatus(422)
            ->assertJsonFragment(['success' => false]);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 40000, 'monto_qr' => -10000], $factura, [], true)->assertStatus(422);
        $this->cobrarMesa($mesa, ['monto_efectivo' => '30.000,00'], $factura, [], true)->assertStatus(422);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 'abc'], $factura, [], true)->assertStatus(422);

        $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'estatus' => 'pendiente']);
        $this->assertDatabaseCount('metodos_pago', 0);
        $this->assertDatabaseCount('operaciones_idempotentes', 0); // los rechazos no consumen la clave
    }

    public function test_pago_mixto_y_el_cambio_solo_sale_del_efectivo(): void
    {
        $turno = $this->abrirTurno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, $this->hamburguesa, 2); // 30.000

        // Tarjeta + QR por encima del total: no se puede dar cambio de un pago electrónico
        $this->cobrarMesa($mesa, ['monto_tarjeta' => 20000, 'monto_qr' => 15000], $factura, [], true)->assertStatus(422);

        // Mixto: 20.000 efectivo + 15.000 tarjeta => cambio 5.000 (del efectivo)
        $this->cobrarMesa($mesa, ['monto_efectivo' => 20000, 'monto_tarjeta' => 15000], $factura, [], true)
            ->assertOk()->assertJson(['total' => '30000.00', 'cambio' => '5000.00']);

        $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'cambio' => 5000, 'monto_total' => 30000]);
        $arqueo = Arqueo::calcular($turno->fresh());
        $this->assertSame(2000000, $arqueo['efectivo_recibido']);
        $this->assertSame(500000, $arqueo['cambio_entregado']);
        $this->assertSame(1500000, $arqueo['ventas_netas_efectivo']);
        $this->assertSame(1500000, $arqueo['ventas_tarjeta']);
        $this->assertSame(3000000, $arqueo['total_ventas']);
    }

    public function test_conciliacion_venta_de_70000_pagada_con_100000(): void
    {
        $turno = $this->abrirTurno(50000);
        $botella = Producto::create(['nombre' => 'Botella', 'precio' => 70000, 'categoria' => 'licor']);
        $mesa = $this->mesaNormal();
        $this->pedido($mesa, $botella, 1);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 100000])->assertSessionHas('success');

        $this->post('/admin/caja/cierre', ['monto_final' => 120000, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')])->assertSessionHas('success');
        $cerrada = $turno->fresh();

        $this->assertSame('cerrada', $cerrada->estado);
        $this->assertEquals(100000, $cerrada->efectivo_recibido);
        $this->assertEquals(30000, $cerrada->cambio_entregado);
        $this->assertEquals(70000, $cerrada->ventas_efectivo);          // neto, no 100.000
        $this->assertEquals(120000, $cerrada->efectivo_esperado);       // 50.000 inicial + 70.000
        $this->assertEquals(120000, $cerrada->monto_final);
        $this->assertEquals(0, $cerrada->diferencia);
        $this->assertNotNull($cerrada->cerrada_por);
    }

    public function test_mesa_administrativa_total_cero_sin_pagos_y_con_descuento_de_inventario(): void
    {
        $this->abrirTurno();
        $mesa = $this->mesaAdministrativa(null);
        $factura = $this->pedido($mesa, $this->hamburguesa, 3);

        $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'monto_total' => 0]);
        $this->assertSame(47, $this->stock());

        $this->cobrarMesa($mesa, ['monto_efectivo' => 1000], $factura, [], true)->assertStatus(422);
        $this->cobrarMesa($mesa, [], $factura, [], true)->assertOk()->assertJson(['total' => '0.00', 'cambio' => '0.00']);
        $this->assertDatabaseCount('metodos_pago', 0);
        $this->assertSame(47, $this->stock()); // el cobro no vuelve a descontar
    }

    // ---- 3. Idempotencia ------------------------------------------------------

    public function test_reintento_de_venta_sin_mesa_con_la_misma_clave_no_duplica(): void
    {
        $this->abrirTurno();
        Sanctum::actingAs($this->cocina());
        $venta = ['items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 1]], 'medio_pago' => 'efectivo'];

        $primera = $this->venta($venta, 'clave-reintento-0001')->assertOk()->assertJson(['repetida' => false]);
        $segunda = $this->venta($venta, 'clave-reintento-0001')->assertOk()->assertJson(['repetida' => true]);

        $this->assertSame($primera->json('factura_id'), $segunda->json('factura_id'));
        $this->assertSame($primera->json('numero_orden'), $segunda->json('numero_orden'));
        $this->assertSame(1, Factura::count());
        $this->assertSame(1, MetodoPago::count());
        $this->assertSame(49, $this->stock());
    }

    public function test_dos_ventas_legitimas_identicas_se_registran_ambas(): void
    {
        $this->abrirTurno();
        Sanctum::actingAs($this->cocina());
        $venta = ['items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 1]], 'medio_pago' => 'efectivo'];

        $a = $this->venta($venta)->assertOk();
        $b = $this->venta($venta)->assertOk();

        $this->assertNotSame($a->json('factura_id'), $b->json('factura_id'));
        $this->assertSame(['0001', '0002'], Factura::orderBy('id')->pluck('numero_orden')->all());
        $this->assertSame(48, $this->stock());
    }

    public function test_misma_clave_con_otros_datos_se_rechaza(): void
    {
        $this->abrirTurno();
        Sanctum::actingAs($this->cocina());
        $this->venta(['items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 1]], 'medio_pago' => 'efectivo'], 'clave-compartida-01')->assertOk();
        $this->venta(['items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 3]], 'medio_pago' => 'efectivo'], 'clave-compartida-01')
            ->assertStatus(422);

        $this->assertSame(1, Factura::count());
        $this->assertSame(49, $this->stock());
    }

    public function test_la_venta_y_el_cobro_exigen_clave_de_idempotencia(): void
    {
        $this->abrirTurno();
        Sanctum::actingAs($this->cocina());
        $this->postJson('/api/caja', ['invoice' => ['items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 1]], 'medio_pago' => 'efectivo']])
            ->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, $this->hamburguesa, 1);
        $this->postJson("/admin/mesas/{$mesa->id}/checkout/pay", ['factura_id' => $factura->id, 'monto_efectivo' => 15000])
            ->assertStatus(422);
        $this->assertDatabaseCount('metodos_pago', 0);
    }

    public function test_doble_clic_en_cobro_de_mesa_cobra_una_sola_vez(): void
    {
        $this->abrirTurno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, $this->hamburguesa, 2);
        $envio = ['factura_id' => $factura->id, 'idempotency_key' => 'clic-unico-000001', 'monto_efectivo' => 50000];

        $this->post("/admin/mesas/{$mesa->id}/checkout/pay", $envio)->assertSessionHas('print_factura_id', $factura->id);
        $this->post("/admin/mesas/{$mesa->id}/checkout/pay", $envio)
            ->assertSessionHas('success', 'Este cobro ya se había registrado; no se duplicó.');

        $this->assertSame(1, MetodoPago::where('factura_id', $factura->id)->count());
        $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'cambio' => 20000]);
        $this->assertSame(48, $this->stock());
    }

    public function test_una_solicitud_antigua_no_cobra_el_pedido_nuevo_de_la_mesa(): void
    {
        $this->abrirTurno();
        $mesa = $this->mesaNormal();
        $vieja = $this->pedido($mesa, $this->hamburguesa, 1);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 15000], $vieja)->assertSessionHas('success');
        $nueva = $this->pedido($mesa, $this->hamburguesa, 3);

        // Reenvío de un formulario viejo (otra clave) que apunta a la factura ya cobrada
        $this->cobrarMesa($mesa, ['monto_efectivo' => 15000], $vieja, [], true)->assertStatus(409);
        // Factura de otra mesa o inexistente
        $otra = $this->mesaNormal();
        $this->cobrarMesa($otra, ['monto_efectivo' => 45000], $nueva, [], true)->assertStatus(409);
        $this->postJson("/admin/mesas/{$mesa->id}/checkout/pay", ['factura_id' => 999999, 'idempotency_key' => $this->claveUnica(), 'monto_efectivo' => 1])
            ->assertStatus(409);
        // El total que veía el cajero ya no coincide (se agregaron productos)
        $this->cobrarMesa($mesa, ['monto_efectivo' => 45000], $nueva, ['total_esperado' => '15000.00'], true)->assertStatus(409);

        $this->assertDatabaseHas('facturas', ['id' => $nueva->id, 'estatus' => 'pendiente']);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 45000], $nueva, ['total_esperado' => '45000.00'], true)->assertOk();
    }

    public function test_caja_pos_exige_factura_explicita_si_la_mesa_tiene_pedido_pendiente(): void
    {
        $this->abrirTurno();
        $mesa = $this->mesaNormal();
        $pendiente = $this->pedido($mesa, $this->hamburguesa, 1);
        Sanctum::actingAs($this->cocina());

        $this->venta(['mesa_id' => $mesa->id, 'items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 1]], 'medio_pago' => 'efectivo'])
            ->assertStatus(409);
        // Cobrar el pedido existente no acepta ítems nuevos ni los reemplaza
        $this->venta(['factura_id' => $pendiente->id, 'items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 9]], 'medio_pago' => 'efectivo'])
            ->assertStatus(422);
        $this->venta(['factura_id' => $pendiente->id, 'medio_pago' => 'efectivo'])->assertOk();

        $this->assertSame(1, (int) ProductoXFactura::where('factura_id', $pendiente->id)->sum('cantidad'));
        $this->assertSame(49, $this->stock());
    }

    // ---- 4. Consecutivos ------------------------------------------------------

    public function test_consecutivos_continuan_desde_el_historico_sin_renumerar(): void
    {
        Factura::create(['tipo' => 'pos', 'numero_orden' => '0041', 'estatus' => 'pagado', 'monto_total' => 0, 'cambio' => 0]);
        Factura::create(['tipo' => 'evento', 'numero_orden' => '0007', 'estatus' => 'pagada', 'monto_total' => 0, 'cambio' => 0]);

        $this->assertSame('0042', DB::transaction(fn () => Consecutivos::siguiente('pos')));
        $this->assertSame('0043', DB::transaction(fn () => Consecutivos::siguiente('pos')));
        $this->assertSame('0008', DB::transaction(fn () => Consecutivos::siguiente('evento')));
        $this->assertSame('0041', Factura::where('tipo', 'pos')->value('numero_orden'));

        // Un número reservado en una transacción revertida no se consume
        try {
            DB::transaction(function () {
                Consecutivos::siguiente('pos');
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }
        $this->assertSame('0044', DB::transaction(fn () => Consecutivos::siguiente('pos')));
    }

    // ---- 5. Apertura y cierre de caja ----------------------------------------

    public function test_no_se_vende_ni_se_cobra_con_caja_cerrada(): void
    {
        $turno = $this->abrirTurno();
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, $this->hamburguesa, 1);
        $this->post('/admin/caja/cierre', ['monto_final' => 0, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')])->assertSessionHas('success');
        $this->assertSame('cerrada', $turno->fresh()->estado);

        $this->cobrarMesa($mesa, ['monto_efectivo' => 15000], $factura, [], true)->assertStatus(409);
        $this->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['producto_id' => $this->hamburguesa->id, 'cantidad' => 1], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertStatus(409);
        Sanctum::actingAs($this->cocina());
        $this->venta(['items' => [['producto_id' => $this->hamburguesa->id, 'cant' => 1]], 'medio_pago' => 'efectivo'])->assertStatus(409);
        $this->venta(['factura_id' => $factura->id, 'medio_pago' => 'efectivo'])->assertStatus(409);

        $this->assertDatabaseHas('facturas', ['id' => $factura->id, 'estatus' => 'pendiente']);
        $this->assertSame(1, Factura::count());
        $this->assertSame(49, $this->stock());
    }

    public function test_solo_puede_haber_una_caja_abierta(): void
    {
        $this->abrirTurno();
        $this->post('/admin/caja/apertura', ['trabajador' => 'Otro', 'monto_inicial' => 0])->assertSessionHas('error', 'Ya existe una caja abierta.');
        $this->assertSame(1, AperturaCaja::where('estado', 'abierta')->count());

        // Garantía en la base de datos, aunque se salte la aplicación
        $this->expectException(QueryException::class);
        DB::table('aperturas_caja')->insert(['trabajador' => 'Directo', 'monto_inicial' => 0, 'fecha_apertura' => now(), 'estado' => 'abierta', 'last_factura_id' => 0]);
    }

    public function test_cobro_de_pedido_de_turno_anterior_se_imputa_al_turno_que_recibe_el_dinero(): void
    {
        $turno1 = $this->abrirTurno();
        $mesero = $this->mesero();
        $mesa = $this->mesaNormal();
        $this->actingAs($mesero);
        $factura = $this->pedido($mesa, $this->hamburguesa, 2);
        $this->actingAs($this->admin())->post('/admin/caja/cierre', ['monto_final' => 0, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')]);

        $this->travel(2)->hours();
        $turno2 = $this->abrirTurno();
        $cocina = $this->cocina();
        $this->actingAs($cocina);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 30000], $factura)->assertSessionHas('success');

        $factura->refresh();
        $this->assertSame($turno2->id, $factura->apertura_caja_id);
        $this->assertSame($mesero->id, $factura->creado_por);   // tomó el pedido
        $this->assertSame($cocina->id, $factura->cobrado_por);  // realizó el cobro
        $this->assertNotNull($factura->pagada_at);
        $this->assertSame(0, Arqueo::calcular($turno1->fresh())['total_ventas']);
        $this->assertSame(3000000, Arqueo::calcular($turno2->fresh())['total_ventas']);
    }

    public function test_turno_nocturno_que_cruza_la_medianoche(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 19)->setTime(21, 0));
        $turno = $this->abrirTurno(100000);
        $mesa = $this->mesaNormal();

        $this->travelTo(now()->setTime(23, 40));
        $this->pedido($mesa, $this->hamburguesa, 1);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 20000])->assertSessionHas('success');

        $this->travelTo(now()->addDay()->setTime(1, 30)); // 20/12 01:30
        $this->pedido($mesa, $this->hamburguesa, 2);
        $this->cobrarMesa($mesa, ['monto_tarjeta' => 30000])->assertSessionHas('success');

        $this->travelTo(now()->setTime(3, 15));
        $this->post('/admin/caja/cierre', ['monto_final' => 114000, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')])->assertSessionHas('success');

        $cerrada = $turno->fresh();
        $this->assertEquals(15000, $cerrada->ventas_efectivo);
        $this->assertEquals(30000, $cerrada->ventas_tarjeta);
        $this->assertEquals(115000, $cerrada->efectivo_esperado);
        $this->assertEquals(-1000, $cerrada->diferencia); // faltan 1.000 al contar
        $this->assertSame(2, Factura::where('apertura_caja_id', $turno->id)->count());
        $this->assertSame('2026-12-19', $cerrada->fecha_apertura->toDateString());
        $this->assertSame('2026-12-20', $cerrada->fecha_cierre->toDateString());
    }

    public function test_montos_sin_errores_de_punto_flotante(): void
    {
        $this->assertSame(30, Dinero::aCentavos('0.1') + Dinero::aCentavos('0.2'));
        $this->assertSame('0.30', Dinero::aDecimal(Dinero::aCentavos(0.1) + Dinero::aCentavos(0.2)));
        $this->assertSame(2000001, Dinero::subtotalLinea('6666.67', '3')); // 20.000,01 exactos
        $this->assertSame('$70.000', Dinero::formato(7000000));
    }
}
