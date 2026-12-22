<?php

namespace Tests\Feature\Integridad;

use App\Http\Controllers\CajaController;
use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Caja\Arqueo;
use App\Support\Ventas\PedidoPos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.2 - Caja POS: venta directa, cobro de pedidos existentes,
 * idempotencia, control de turno, acceso por rol e impresión del recibo.
 */
class CajaPosVentaDirectaTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $hamburguesa;

    private Producto $gaseosa;

    private Inventario $pan;

    private Inventario $botellas;

    /** Cajero de cocina (la idempotencia es por usuario: siempre el mismo). */
    private \App\Models\User $cajero;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->cajero = $this->cocina();
        $this->hamburguesa = Producto::create(['nombre' => 'Hamburguesa', 'precio' => 20000, 'categoria' => 'comida']);
        $this->gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 5000, 'categoria' => 'bebidas']);
        $this->pan = Inventario::create(['producto_id' => $this->hamburguesa->id, 'nombre' => 'Pan', 'stock_inicial' => 10,
            'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->botellas = Inventario::create(['producto_id' => $this->gaseosa->id, 'nombre' => 'Botella', 'stock_inicial' => 20,
            'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
    }

    // ---- Utilidades ------------------------------------------------------------

    private function turno(): AperturaCaja
    {
        $this->actingAs($this->admin())->post('/admin/caja/apertura', ['trabajador' => 'Turno', 'monto_inicial' => 0])
            ->assertSessionHas('success');

        return AperturaCaja::where('estado', 'abierta')->firstOrFail();
    }

    private function cerrarTurno(AperturaCaja $turno): void
    {
        $this->actingAs($this->admin())->post('/admin/caja/cierre', ['monto_final' => 0, 'turno_id' => $turno->id])
            ->assertSessionHas('success');
    }

    /** Venta directa como la envía la pantalla de Caja POS (sesión + CSRF + clave). */
    private function vender(array $invoice, ?string $clave = null)
    {
        return $this->postJson('/admin/caja/ventas', ['invoice' => $invoice], ['Idempotency-Key' => $clave ?? $this->claveUnica()]);
    }

    private function ventaBasica(array $extra = []): array
    {
        return $extra + [
            'items' => [['producto_id' => $this->hamburguesa->id, 'cantidad' => 2], ['producto_id' => $this->gaseosa->id, 'cantidad' => 2]],
            'monto_efectivo' => '50000.00', 'monto_tarjeta' => '0.00', 'monto_qr' => '0.00',
            'total' => '50000.00',
            'turno_id' => AperturaCaja::where('estado', 'abierta')->value('id'),
        ];
    }

    private function agregarAMesa(Mesa $mesa, array $productos, array $componentes = [])
    {
        return $this->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => $productos, 'petaco_components' => $componentes])
            ->assertOk();
    }

    private function nada(): void
    {
        $this->assertSame(0, Factura::count(), 'No debe quedar ninguna factura');
        $this->assertSame(0, MetodoPago::count(), 'No debe quedar ningún pago');
        $this->assertSame(0, DB::table('movimientos_inventario')->count(), 'No debe quedar ningún movimiento');
        $this->assertSame(0, DB::table('operaciones_idempotentes')->count(), 'No debe quedar la clave registrada');
    }

    // ---- 2. Venta directa ------------------------------------------------------

    public function test_venta_directa_sin_mesa_con_precios_del_servidor_e_inventario_una_vez(): void
    {
        $turno = $this->turno();
        $this->actingAs($this->cajero);

        $r = $this->vender($this->ventaBasica())->assertOk()
            ->assertJsonPath('repetida', false)
            ->assertJsonPath('turno_id', $turno->id)
            ->assertJsonPath('total', '50000.00')
            ->assertJsonPath('cambio', '0.00');
        $factura = Factura::findOrFail($r->json('factura_id'));
        $this->assertSame(route('admin.pos.receipt', ['id' => $factura->id]), $r->json('recibo_url'));

        $this->assertNull($factura->mesa_id);
        $this->assertSame('pagada', $factura->estatus);
        $this->assertSame($turno->id, $factura->apertura_caja_id);
        $this->assertSame($this->cajero->id, $factura->cobrado_por);
        $this->assertNotNull($factura->pagada_at);
        $this->assertSame(2, ProductoXFactura::where('factura_id', $factura->id)->count());
        $this->assertDatabaseHas('productosxfactura', ['factura_id' => $factura->id, 'producto_id' => $this->hamburguesa->id, 'precio_unitario' => 20000]);
        $this->assertSame(8, (int) $this->pan->fresh()->stock_inicial);
        $this->assertSame(18, (int) $this->botellas->fresh()->stock_inicial);
        $this->assertSame(2, DB::table('movimientos_inventario')->count());
    }

    public function test_el_precio_enviado_por_el_navegador_se_ignora(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);

        $r = $this->vender([
            'items' => [['producto_id' => $this->hamburguesa->id, 'cantidad' => 1, 'precio' => 1, 'precio_unitario' => 1]],
            'medio_pago' => 'efectivo',
        ])->assertOk();
        $this->assertDatabaseHas('productosxfactura', ['factura_id' => $r->json('factura_id'), 'precio_unitario' => 20000]);
        $this->assertDatabaseHas('facturas', ['id' => $r->json('factura_id'), 'monto_total' => 20000]);
    }

    public function test_cambio_de_precio_antes_de_cobrar_se_rechaza_sin_registrar(): void
    {
        $this->turno();
        $this->actingAs($this->admin());
        $this->hamburguesa->update(['precio' => 22000]); // el formulario aún mostraba 20.000

        $this->vender($this->ventaBasica())->assertStatus(409)->assertJsonPath('codigo', 'precio_cambiado');
        $this->nada();
        $this->assertSame(10, (int) $this->pan->fresh()->stock_inicial);
    }

    // ---- 4. Métodos de pago ------------------------------------------------------

    public function test_pagos_en_efectivo_tarjeta_qr_y_mixto(): void
    {
        $turno = $this->turno();
        $this->actingAs($this->cajero);
        $this->botellas->update(['stock_inicial' => 100]);
        $venta = fn (array $pagos) => $this->vender([
            'items' => [['producto_id' => $this->hamburguesa->id, 'cantidad' => 1], ['producto_id' => $this->gaseosa->id, 'cantidad' => 10]],
            'total' => '70000.00', 'turno_id' => $turno->id,
        ] + $pagos);

        $efectivo = $venta(['monto_efectivo' => '100000'])->assertOk()->assertJsonPath('cambio', '30000.00');
        $tarjeta = $venta(['monto_tarjeta' => '70000'])->assertOk()->assertJsonPath('cambio', '0.00');
        $qr = $venta(['monto_qr' => '70000'])->assertOk()->assertJsonPath('cambio', '0.00');
        // Ejemplo de la etapa: venta 70.000; tarjeta 30.000 + efectivo recibido 50.000
        $mixto = $venta(['monto_tarjeta' => '30000', 'monto_efectivo' => '50000'])->assertOk()->assertJsonPath('cambio', '10000.00');

        $this->assertDatabaseHas('metodos_pago', ['factura_id' => $tarjeta->json('factura_id'), 'metodo' => 'tarjeta', 'valor' => 70000]);
        $this->assertDatabaseHas('metodos_pago', ['factura_id' => $qr->json('factura_id'), 'metodo' => 'qr', 'valor' => 70000]);
        $this->assertDatabaseHas('metodos_pago', ['factura_id' => $mixto->json('factura_id'), 'metodo' => 'tarjeta', 'valor' => 30000]);
        $this->assertDatabaseHas('metodos_pago', ['factura_id' => $mixto->json('factura_id'), 'metodo' => 'efectivo', 'valor' => 50000]);
        $this->assertDatabaseHas('facturas', ['id' => $efectivo->json('factura_id'), 'cambio' => 30000]);

        // Efectivo neto del mixto (50.000 - 10.000) + tarjeta = total de la venta
        $arqueo = Arqueo::calcular($turno->fresh());
        $this->assertSame(4 * 7000000, $arqueo['total_ventas']);
        $this->assertSame(7000000 + 4000000, $arqueo['ventas_netas_efectivo']);
        $this->assertSame(10000000, $arqueo['ventas_tarjeta']);
        $this->assertSame(7000000, $arqueo['ventas_qr']);
    }

    public function test_montos_negativos_insuficientes_o_con_cambio_imposible_se_rechazan(): void
    {
        $turno = $this->turno();
        $this->actingAs($this->cajero);
        $base = ['items' => [['producto_id' => $this->hamburguesa->id, 'cantidad' => 1]], 'total' => '20000.00', 'turno_id' => $turno->id];

        $this->vender($base + ['monto_efectivo' => '-20000'])->assertStatus(422);
        $this->vender($base + ['monto_efectivo' => '19999'])->assertStatus(422)->assertJsonFragment(['message' => 'Pago insuficiente: se recibieron $19.999 de $20.000.']);
        // El cambio solo sale del efectivo: tarjeta + QR por encima del total no se aceptan
        $this->vender($base + ['monto_tarjeta' => '30000'])->assertStatus(422);
        $this->vender($base + ['monto_tarjeta' => '15000', 'monto_qr' => '10000'])->assertStatus(422);
        $this->vender($base + ['monto_efectivo' => 'abc'])->assertStatus(422);

        $this->nada();
        $this->assertSame(10, (int) $this->pan->fresh()->stock_inicial);
    }

    // ---- 5. Inventario ----------------------------------------------------------

    public function test_inventario_insuficiente_rechaza_la_venta_sin_dejar_nada(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);

        $this->vender([
            'items' => [['producto_id' => $this->gaseosa->id, 'cantidad' => 1], ['producto_id' => $this->hamburguesa->id, 'cantidad' => 11]],
            'monto_efectivo' => '300000', 'turno_id' => AperturaCaja::where('estado', 'abierta')->value('id'),
        ])->assertStatus(409)->assertJsonPath('codigo', 'inventario_insuficiente');

        $this->nada();
        $this->assertSame(10, (int) $this->pan->fresh()->stock_inicial);
        $this->assertSame(20, (int) $this->botellas->fresh()->stock_inicial);
    }

    public function test_producto_sin_inventario_asociado_se_vende_sin_movimientos(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);
        $servicio = Producto::create(['nombre' => 'Descorche', 'precio' => 10000, 'categoria' => 'servicios']);

        $this->vender(['items' => [['producto_id' => $servicio->id, 'cantidad' => 3]], 'medio_pago' => 'qr'])->assertOk()
            ->assertJsonPath('total', '30000.00');
        $this->assertSame(0, DB::table('movimientos_inventario')->count());
    }

    public function test_venta_de_petaco_con_sus_bebidas(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);
        $petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'petaco']);

        $r = $this->vender([
            'items' => [['producto_id' => $petaco->id, 'cantidad' => 1, 'componentes' => [['producto_id' => $this->gaseosa->id, 'cantidad' => 6]]]],
            'monto_efectivo' => '50000', 'total' => '50000.00',
        ])->assertOk();

        $item = ProductoXFactura::where('factura_id', $r->json('factura_id'))->firstOrFail();
        $this->assertSame('50000.00', $item->getRawOriginal('precio_unitario'));
        $this->assertDatabaseHas('petaco_productos', ['productosxfactura_id' => $item->id, 'producto_id' => $this->gaseosa->id, 'cantidad' => 6]);
        $this->assertSame(14, (int) $this->botellas->fresh()->stock_inicial);

        // Un petaco dentro de un petaco sigue prohibido
        $this->vender([
            'items' => [['producto_id' => $petaco->id, 'cantidad' => 1, 'componentes' => [['producto_id' => $petaco->id, 'cantidad' => 1]]]],
            'medio_pago' => 'efectivo',
        ])->assertStatus(422);
    }

    public function test_productos_archivados_no_se_ofrecen_ni_se_venden(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);
        $this->gaseosa->forceFill(['archivado_at' => now()])->save();

        $config = $this->configDeCaja();
        $this->assertNotContains($this->gaseosa->id, array_column($config['catalogo'], 'id'));
        $this->assertContains($this->hamburguesa->id, array_column($config['catalogo'], 'id'));

        $this->vender($this->ventaBasica())->assertStatus(422);
        $this->nada();
    }

    // ---- 3. Cobro de pedidos existentes -------------------------------------------

    public function test_cobro_de_mesa_conserva_precios_historicos_sin_recrear_lineas_ni_descontar_otra_vez(): void
    {
        $turno = $this->turno();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->cajero);
        $this->agregarAMesa($mesa, [$this->hamburguesa->id => 2]);
        $factura = Factura::where('mesa_id', $mesa->id)->firstOrFail();
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();
        $movimientos = DB::table('movimientos_inventario')->count();

        $this->hamburguesa->update(['precio' => 30000]); // cambio de catálogo posterior al pedido

        $pantalla = $this->get("/admin/mesas/{$mesa->id}/checkout")->assertOk();
        $pantalla->assertSee('name="turno_id" value="'.$turno->id.'"', false);
        $pantalla->assertSee('name="huella_pedido" value="'.PedidoPos::huella($factura).'"', false);

        $this->cobrarMesa($mesa, ['monto_efectivo' => 40000], $factura, [
            'total_esperado' => '40000.00', 'turno_id' => $turno->id, 'huella_pedido' => PedidoPos::huella($factura),
        ], true)->assertOk()->assertJsonPath('total', '40000.00');

        $this->assertSame([$item->id], ProductoXFactura::where('factura_id', $factura->id)->pluck('id')->all());
        $this->assertSame('20000.00', $item->fresh()->getRawOriginal('precio_unitario'));
        $this->assertSame($movimientos, DB::table('movimientos_inventario')->count());
        $this->assertSame(8, (int) $this->pan->fresh()->stock_inicial);
        $this->assertSame($turno->id, $factura->fresh()->apertura_caja_id);
    }

    public function test_cobro_de_mesa_por_caja_api_con_factura_explicita_y_precios_registrados(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->cajero);
        $this->agregarAMesa($mesa, [$this->hamburguesa->id => 1]);
        $factura = Factura::where('mesa_id', $mesa->id)->firstOrFail();
        $this->hamburguesa->update(['precio' => 99000]);

        $this->vender(['factura_id' => $factura->id, 'medio_pago' => 'tarjeta', 'huella_pedido' => PedidoPos::huella($factura)])
            ->assertOk()->assertJsonPath('total', '20000.00');
        $this->assertSame(1, ProductoXFactura::where('factura_id', $factura->id)->count());
        // Nunca se cobra un pedido enviando ítems nuevos
        $otra = $this->mesaNormal();
        $this->agregarAMesa($otra, [$this->gaseosa->id => 1]);
        $pendiente = Factura::where('mesa_id', $otra->id)->firstOrFail();
        $this->vender(['factura_id' => $pendiente->id, 'items' => [['producto_id' => $this->gaseosa->id, 'cantidad' => 9]], 'medio_pago' => 'efectivo'])
            ->assertStatus(422);
    }

    public function test_pedido_que_cambio_antes_del_cobro_se_rechaza_aunque_el_total_sea_igual(): void
    {
        $turno = $this->turno();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->cajero);
        $petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'petaco']);
        $otraBebida = Producto::create(['nombre' => 'Agua', 'precio' => 3000, 'categoria' => 'bebidas']);
        $this->agregarAMesa($mesa, [$petaco->id => 1], [$petaco->id => [['producto_id' => $this->gaseosa->id, 'cantidad' => 2]]]);
        $factura = Factura::where('mesa_id', $mesa->id)->firstOrFail();
        $huellaVista = PedidoPos::huella($factura);
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();

        // Otro trabajador cambia las bebidas: el total sigue siendo 50.000
        $this->post("/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/petaco-items", [
            'components' => [['producto_id' => $otraBebida->id, 'cantidad' => 2]],
            // Etapa 05.3: la edición exige la versión de la composición que se estaba viendo
            'version' => \App\Support\Ventas\EdicionPetaco::version($item),
        ], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])->assertOk();
        $this->assertNotSame($huellaVista, PedidoPos::huella($factura));

        $this->cobrarMesa($mesa, ['monto_efectivo' => 50000], $factura, [
            'total_esperado' => '50000.00', 'turno_id' => $turno->id, 'huella_pedido' => $huellaVista,
        ], true)->assertStatus(409)->assertJsonPath('codigo', 'pedido_cambiado');
        $this->vender(['factura_id' => $factura->id, 'medio_pago' => 'efectivo', 'huella_pedido' => $huellaVista])
            ->assertStatus(409)->assertJsonPath('codigo', 'pedido_cambiado');

        $this->assertSame('pendiente', $factura->fresh()->estatus);
        $this->assertSame(0, MetodoPago::count());

        // Con la huella actualizada el cobro procede
        $this->cobrarMesa($mesa, ['monto_efectivo' => 50000], $factura, [
            'total_esperado' => '50000.00', 'turno_id' => $turno->id, 'huella_pedido' => PedidoPos::huella($factura),
        ], true)->assertOk();
    }

    public function test_venta_directa_nunca_toma_el_pedido_pendiente_de_una_mesa(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->cajero);
        $this->agregarAMesa($mesa, [$this->gaseosa->id => 1]);

        $this->vender(['mesa_id' => $mesa->id, 'items' => [['producto_id' => $this->hamburguesa->id, 'cantidad' => 1]], 'medio_pago' => 'efectivo'])
            ->assertStatus(409);
        $this->vender(['factura_id' => 999999, 'medio_pago' => 'efectivo'])->assertNotFound();
        $this->assertSame(1, Factura::count());
        $this->assertSame('pendiente', Factura::first()->estatus);
    }

    // ---- 6. Idempotencia y conexión ------------------------------------------------

    public function test_doble_clic_con_la_misma_clave_registra_una_sola_venta(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);
        $clave = $this->claveUnica();

        $primera = $this->vender($this->ventaBasica(), $clave)->assertOk()->assertJsonPath('repetida', false);
        $segunda = $this->vender($this->ventaBasica(), $clave)->assertOk()->assertJsonPath('repetida', true);

        $this->assertSame($primera->json('factura_id'), $segunda->json('factura_id'));
        $this->assertSame($primera->json('recibo_url'), $segunda->json('recibo_url'));
        $this->assertSame(1, Factura::count());
        $this->assertSame(8, (int) $this->pan->fresh()->stock_inicial);
    }

    public function test_dos_ventas_legitimas_iguales_con_claves_distintas_se_registran(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);

        $a = $this->vender($this->ventaBasica())->assertOk();
        $b = $this->vender($this->ventaBasica())->assertOk();

        $this->assertNotSame($a->json('factura_id'), $b->json('factura_id'));
        $this->assertNotSame($a->json('numero_orden'), $b->json('numero_orden'));
        $this->assertSame(6, (int) $this->pan->fresh()->stock_inicial);
    }

    public function test_respuesta_perdida_y_reintento_tras_cambio_de_precio_archivado_o_cierre(): void
    {
        $turno = $this->turno();
        $this->actingAs($this->cajero);
        $clave = $this->claveUnica();
        $original = $this->vender($this->ventaBasica(), $clave)->assertOk(); // la respuesta "se perdió"

        // Cambia el precio: el reintento devuelve la venta original, sin recalcular
        $this->hamburguesa->update(['precio' => 25000]);
        $this->vender($this->ventaBasica(['turno_id' => $turno->id]), $clave)->assertOk()
            ->assertJsonPath('repetida', true)->assertJsonPath('factura_id', $original->json('factura_id'))->assertJsonPath('total', '50000.00');

        // Se archiva un producto: el reintento sigue devolviendo la venta registrada
        $this->gaseosa->forceFill(['archivado_at' => now()])->save();
        $this->vender($this->ventaBasica(['turno_id' => $turno->id]), $clave)->assertOk()->assertJsonPath('repetida', true);

        // Se cierra el turno: el reintento conserva el turno original
        $this->cerrarTurno($turno);
        $this->actingAs($this->cajero);
        $this->vender($this->ventaBasica(['turno_id' => $turno->id]), $clave)->assertOk()
            ->assertJsonPath('repetida', true)->assertJsonPath('turno_id', $turno->id);

        $this->assertSame(1, Factura::count());
        $this->assertSame(1, DB::table('operaciones_idempotentes')->count());
        $this->assertSame(8, (int) $this->pan->fresh()->stock_inicial);
        $this->assertSame('50000.00', Factura::first()->getRawOriginal('monto_total'));
    }

    public function test_peticion_que_nunca_llego_no_se_registra_si_cambio_el_precio_el_catalogo_o_el_turno(): void
    {
        $turno = $this->turno();
        $this->actingAs($this->cajero);
        $operacion = $this->ventaBasica();

        $this->hamburguesa->update(['precio' => 25000]);
        $this->vender($operacion)->assertStatus(409)->assertJsonPath('codigo', 'precio_cambiado');
        $this->hamburguesa->update(['precio' => 20000]);

        $this->gaseosa->forceFill(['archivado_at' => now()])->save();
        $this->vender($operacion)->assertStatus(422);
        $this->gaseosa->forceFill(['archivado_at' => null])->save();

        $this->cerrarTurno($turno);
        $this->actingAs($this->cajero);
        $this->vender($operacion)->assertStatus(409)->assertJsonPath('codigo', 'caja_cerrada');

        $this->nada();
    }

    public function test_misma_clave_con_otros_datos_no_se_reutiliza(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);
        $clave = $this->claveUnica();
        $this->vender($this->ventaBasica(), $clave)->assertOk();

        $this->vender($this->ventaBasica(['monto_efectivo' => '60000.00']), $clave)->assertStatus(422);
        $this->assertSame(1, Factura::count());
    }

    // ---- 7. Control del turno ---------------------------------------------------------

    public function test_formulario_de_un_turno_anterior_no_registra_en_el_turno_nuevo(): void
    {
        $turnoA = $this->turno();
        $formularioAntiguo = $this->ventaBasica(); // lleva turno_id = A
        $this->cerrarTurno($turnoA);
        $turnoB = $this->turno();

        $this->actingAs($this->cajero);
        $this->vender($formularioAntiguo)->assertStatus(409)->assertJsonPath('codigo', 'turno_cambiado');
        $this->nada();

        // Cobro de mesa abierto en el turno anterior: tampoco se imputa sin revisión
        $mesa = $this->mesaNormal();
        $this->agregarAMesa($mesa, [$this->gaseosa->id => 1]);
        $factura = Factura::where('mesa_id', $mesa->id)->firstOrFail();
        $this->cobrarMesa($mesa, ['monto_efectivo' => 5000], $factura, ['turno_id' => $turnoA->id], true)
            ->assertStatus(409)->assertJsonPath('codigo', 'turno_cambiado');
        $this->assertSame('pendiente', $factura->fresh()->estatus);

        // El formulario del turno vigente sí registra
        $this->vender($this->ventaBasica(['turno_id' => $turnoB->id]))->assertOk()->assertJsonPath('turno_id', $turnoB->id);
    }

    public function test_sin_caja_abierta_no_se_vende(): void
    {
        $this->actingAs($this->admin());
        $this->vender(['items' => [['producto_id' => $this->hamburguesa->id, 'cantidad' => 1]], 'medio_pago' => 'efectivo'])
            ->assertStatus(409)->assertJsonPath('codigo', 'caja_cerrada');
        $this->get('/admin/caja')->assertOk()->assertSee('Apertura de Caja')->assertDontSee('id="caja-config"', false);
        $this->nada();
    }

    // ---- 9. Seguridad -------------------------------------------------------------------

    public function test_admin_y_cocina_ven_nueva_venta_y_mesero_no_opera_caja(): void
    {
        $this->turno();

        $admin = $this->actingAs($this->admin())->get('/admin/caja')->assertOk();
        $admin->assertSee('Nueva venta')->assertSee('id="caja-buscar"', false)->assertSee('id="arqueo"', false);

        $cocina = $this->actingAs($this->cocina())->get('/admin/caja')->assertOk();
        $cocina->assertSee('Nueva venta')->assertSee('id="btn-cobrar"', false)
            ->assertDontSee('id="arqueo"', false)->assertDontSee('Cerrar Turno / Caja');

        $this->actingAs($this->mesero());
        $this->assertDenegadoWeb($this->get('/admin/caja'));
        $this->vender($this->ventaBasica())->assertForbidden();
        $this->postJson('/alquiler/caja/preload', ['products' => [['id' => $this->hamburguesa->id, 'qty' => 1]]])->assertForbidden();
        Sanctum::actingAs($this->mesero());
        $this->postJson('/api/caja', ['invoice' => $this->ventaBasica(['idempotency_key' => $this->claveUnica()])])->assertForbidden();
        $this->nada();
    }

    public function test_solo_el_administrador_abre_y_cierra_caja(): void
    {
        $this->actingAs($this->cajero);
        $this->assertDenegadoWeb($this->post('/admin/caja/apertura', ['trabajador' => 'X', 'monto_inicial' => 0]));
        $this->assertSame(0, AperturaCaja::count());

        $turno = $this->turno();
        $this->actingAs($this->cajero);
        $this->assertDenegadoWeb($this->post('/admin/caja/cierre', ['monto_final' => 0, 'turno_id' => $turno->id]));
        $this->assertSame('abierta', $turno->fresh()->estado);
    }

    public function test_mesa_administrativa_exige_contrasena_tambien_por_api_de_caja(): void
    {
        $this->turno();
        $mesa = $this->mesaAdministrativa();
        $venta = ['mesa_id' => $mesa->id, 'items' => [['producto_id' => $this->gaseosa->id, 'cantidad' => 1]], 'monto_efectivo' => '0'];

        // Sin verificar la contraseña: ni la pantalla ni la API registran la venta
        $this->actingAs($this->admin());
        $this->vender($venta)->assertForbidden();
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/caja', ['invoice' => $venta + ['idempotency_key' => $this->claveUnica()]])->assertForbidden();
        $this->nada();

        // Cocina nunca opera mesas administrativas
        $this->actingAs($this->cajero);
        $this->vender($venta)->assertForbidden();

        // Verificada en la sesión: total 0 y sin pagos
        $this->actingAs($this->admin());
        $this->postJson("/admin/mesas/{$mesa->id}/verify-password", ['password' => 'clave-mesa-admin'])->assertOk();
        $this->vender($venta)->assertOk()->assertJsonPath('total', '0.00');
    }

    public function test_identificadores_invalidos_se_rechazan(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);

        $this->vender(['items' => [['producto_id' => 'abc', 'cantidad' => 1]], 'medio_pago' => 'efectivo'])->assertStatus(422);
        $this->vender(['items' => [['producto_id' => 999999, 'cantidad' => 1]], 'medio_pago' => 'efectivo'])->assertStatus(422);
        $this->vender(['items' => [['producto_id' => $this->gaseosa->id, 'cantidad' => 1]], 'medio_pago' => 'efectivo', 'mesa_id' => 999999])->assertNotFound();
        $this->vender($this->ventaBasica(['turno_id' => 'x']))->assertStatus(422);
        $this->vender(['items' => [['producto_id' => $this->gaseosa->id, 'cantidad' => 1]], 'medio_pago' => 'efectivo', 'huella_pedido' => str_repeat('a', 64)])->assertStatus(422);
        $this->postJson('/admin/caja/ventas', ['invoice' => $this->ventaBasica()])->assertStatus(422); // sin clave
        $this->nada();
    }

    public function test_los_nombres_de_productos_no_se_insertan_como_html(): void
    {
        $this->turno();
        Producto::create(['nombre' => '<img src=x onerror=alert(1)></script>', 'precio' => 1000, 'categoria' => 'comida']);

        $html = $this->actingAs($this->cocina())->get('/admin/caja')->assertOk()->getContent();
        $this->assertStringNotContainsString('<img src=x onerror', $html);
        $this->assertStringNotContainsString('alert(1)></script>', $html);
        $this->assertContains('<img src=x onerror=alert(1)></script>', array_column($this->configDeCaja()['catalogo'], 'nombre'));
    }

    // ---- 1 / 10. Recursos de la pantalla ---------------------------------------------------

    public function test_la_pantalla_de_caja_carga_sus_recursos_por_vite_sin_referencias_obsoletas(): void
    {
        $turno = $this->turno();
        $html = $this->actingAs($this->cocina())->get('/admin/caja')->assertOk()->getContent();

        foreach (['/js/pos-printer.js', '/js/pages/caja.js', 'caja.inline', 'localhost:5173', 'ALL_PRODUCTS', 'CAJA_PRELOAD'] as $obsoleto) {
            $this->assertStringNotContainsString($obsoleto, $html, $obsoleto);
        }
        // El script se registra en Vite (funciona con npm run dev y npm run build)
        $this->assertStringContainsString("@vite('resources/js/pages/caja.js')", file_get_contents(resource_path('views/alquiler/caja.blade.php')));
        $vite = file_get_contents(base_path('vite.config.js'));
        $this->assertStringContainsString("'resources/js/pages/caja.js'", $vite);
        $this->assertStringContainsString("'resources/js/pos-printer.js'", $vite);
        $this->assertStringNotContainsString('127.0.0.1', $vite);
        $this->assertFileExists(resource_path('js/pages/caja.js'));
        $this->assertFileExists(resource_path('js/pos-printer.js'));

        $config = $this->configDeCaja();
        $this->assertSame($turno->id, $config['turnoId']);
        $this->assertSame(route('admin.caja.ventas'), $config['urlVenta']);
        $hamburguesa = collect($config['catalogo'])->firstWhere('id', $this->hamburguesa->id);
        $this->assertSame(['id' => $this->hamburguesa->id, 'nombre' => 'Hamburguesa', 'precio' => '20000.00', 'es_petaco' => false, 'disponible' => 10], $hamburguesa);
    }

    // ---- 3. Precarga por pestaña ---------------------------------------------------------------

    public function test_precarga_por_pestana_sin_precios_y_de_un_solo_uso(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->cajero);

        $a = $this->postJson('/alquiler/caja/preload', ['mesa_id' => $mesa->id, 'products' => [['id' => $this->hamburguesa->id, 'qty' => 2]]])->assertOk();
        $b = $this->postJson('/alquiler/caja/preload', ['products' => [['id' => $this->gaseosa->id, 'qty' => 3]]])->assertOk();
        $this->assertNotSame($a->json('redirect'), $b->json('redirect'));
        $this->assertStringNotContainsString('precio', json_encode(session(CajaController::SESION_PRECARGAS)));

        // Cada pestaña recibe solo su propia precarga
        $configB = $this->configDeCaja($b->json('redirect'));
        $this->assertSame([['producto_id' => $this->gaseosa->id, 'cantidad' => 3]], $configB['precarga']['items']);
        $this->assertNull($configB['precarga']['mesa_id']);
        $configA = $this->configDeCaja($a->json('redirect'));
        $this->assertSame([['producto_id' => $this->hamburguesa->id, 'cantidad' => 2]], $configA['precarga']['items']);
        $this->assertSame($mesa->id, $configA['precarga']['mesa_id']);

        // Se consume una sola vez
        $repetida = $this->configDeCaja($a->json('redirect'));
        $this->assertNull($repetida['precarga']);
        $this->assertNotNull($repetida['avisoPrecarga']);
        // Precarga ajena o inventada: no se usa
        $this->assertNull($this->configDeCaja('/admin/caja?precarga='.str_repeat('Z', 40))['precarga']);
    }

    // ---- 8. Impresión de recibos -----------------------------------------------------------------

    public function test_recibo_de_venta_directa_despues_del_cobro_y_reimpresion_sin_duplicar(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);
        $r = $this->vender([
            'items' => [['producto_id' => $this->hamburguesa->id, 'cantidad' => 1], ['producto_id' => $this->gaseosa->id, 'cantidad' => 10]],
            'monto_tarjeta' => '30000', 'monto_efectivo' => '50000', 'total' => '70000.00',
        ])->assertOk();
        $factura = Factura::findOrFail($r->json('factura_id'));
        $this->hamburguesa->update(['nombre' => 'Hamburguesa doble', 'precio' => 99000]); // cambios posteriores del catálogo

        $html = $this->get($r->json('recibo_url'))->assertOk()->getContent();
        $this->assertStringNotContainsString('No es comprobante de pago', $html);
        $this->assertStringContainsString('if (!true) return;', $html); // impresión automática de un cobro confirmado
        foreach (['ESENCIA RETRO', 'Ticket:</span> #'.$factura->numero_orden, $factura->pagada_at->format('d/m/Y H:i'), 'Venta directa',
            'Hamburguesa', '1 x $20.000', '10 x $5.000', '$70.000', 'Efectivo recibido', '$50.000', 'Tarjeta', '$30.000', 'Cambio entregado', '$10.000', 'Efectivo neto', '$40.000'] as $texto) {
            $this->assertStringContainsString($texto, $html, $texto);
        }
        $this->assertStringNotContainsString('Hamburguesa doble', $html);
        $this->assertStringContainsString('size: 58mm auto', $html);
        $this->assertStringContainsString('size: 80mm auto', $this->get($r->json('recibo_url').'?ancho=80')->getContent());
        $this->assertStringContainsString('if (true) return;', $this->get($r->json('recibo_url').'?imprimir=0')->getContent());

        // Reimprimir no registra otra venta ni pagos
        for ($i = 0; $i < 3; $i++) {
            $this->get($r->json('recibo_url'))->assertOk();
        }
        $this->assertSame(1, Factura::count());
        $this->assertSame(2, MetodoPago::count());

        // El administrador también puede reimprimirlo
        $this->actingAs($this->admin())->get($r->json('recibo_url'))->assertOk();
    }

    public function test_recibo_de_petaco_muestra_sus_bebidas(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);
        $petaco = Producto::create(['nombre' => 'Petaco Retro', 'precio' => 50000, 'categoria' => 'petaco']);
        $r = $this->vender([
            'items' => [['producto_id' => $petaco->id, 'cantidad' => 1, 'componentes' => [['producto_id' => $this->gaseosa->id, 'cantidad' => 6]]]],
            'medio_pago' => 'efectivo',
        ])->assertOk();

        $html = $this->get($r->json('recibo_url'))->assertOk()->getContent();
        $this->assertStringContainsString('Petaco Retro', $html);
        $this->assertStringContainsString('+ 6 Gaseosa', $html);
        $this->assertSame(1, PetacoProducto::count());
    }

    // ---- 6. Operaciones pendientes y aislamiento entre usuarios -----------------------------------

    public function test_cobro_de_mesa_registrado_no_lo_reenvia_otro_usuario_y_el_original_lo_verifica(): void
    {
        $turno = $this->turno();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->cajero);
        $this->agregarAMesa($mesa, [$this->hamburguesa->id => 1]);
        $factura = Factura::where('mesa_id', $mesa->id)->firstOrFail();
        $movimientos = DB::table('movimientos_inventario')->count();
        $cobro = ['monto_efectivo' => 20000, 'factura_id' => $factura->id, 'idempotency_key' => $this->claveUnica(),
            'total_esperado' => '20000.00', 'turno_id' => $turno->id, 'huella_pedido' => PedidoPos::huella($factura)];
        $pagar = fn () => $this->postJson("/admin/mesas/{$mesa->id}/checkout/pay", $cobro, ['X-Requested-With' => 'XMLHttpRequest']);

        $pagar()->assertOk()->assertJsonPath('repetida', false); // la respuesta "se perdió"

        // Otro usuario reenvía la misma operación: no se ejecuta ni revela el resultado
        $this->actingAs($this->cocina());
        $ajena = $pagar()->assertStatus(422);
        $this->assertArrayNotHasKey('factura_id', $ajena->json());
        $this->actingAs($this->admin());
        $pagar()->assertStatus(422);

        // El usuario original, al volver a iniciar sesión, recibe su propio cobro
        $this->actingAs($this->cajero);
        $pagar()->assertOk()->assertJsonPath('repetida', true)->assertJsonPath('factura_id', $factura->id);

        $this->assertSame(1, Factura::count());
        $this->assertSame(1, MetodoPago::count());
        $this->assertSame($movimientos, DB::table('movimientos_inventario')->count());
        $this->assertSame($this->cajero->id, $factura->fresh()->cobrado_por);
    }

    public function test_cobro_de_mesa_que_nunca_llego_no_se_duplica_si_otro_usuario_cobra_la_mesa(): void
    {
        $turno = $this->turno();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->cajero);
        $this->agregarAMesa($mesa, [$this->hamburguesa->id => 1]);
        $factura = Factura::where('mesa_id', $mesa->id)->firstOrFail();
        $base = ['monto_efectivo' => 20000, 'factura_id' => $factura->id, 'total_esperado' => '20000.00',
            'turno_id' => $turno->id, 'huella_pedido' => PedidoPos::huella($factura)];
        $claveDeA = $this->claveUnica(); // el cobro de A nunca llegó al servidor

        // B cobra la mesa con su propia operación
        $otro = $this->cocina();
        $this->actingAs($otro)->postJson("/admin/mesas/{$mesa->id}/checkout/pay", $base + ['idempotency_key' => $this->claveUnica()],
            ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();

        // A verifica después su operación pendiente: se rechaza, no se cobra dos veces
        $this->actingAs($this->cajero)->postJson("/admin/mesas/{$mesa->id}/checkout/pay", $base + ['idempotency_key' => $claveDeA],
            ['X-Requested-With' => 'XMLHttpRequest'])->assertStatus(409);

        $this->assertSame(1, MetodoPago::count());
        $this->assertSame($otro->id, $factura->fresh()->cobrado_por);
        $this->assertSame(1, DB::table('operaciones_idempotentes')->count());
    }

    public function test_venta_directa_pendiente_no_la_reenvia_otro_usuario_y_el_original_la_verifica(): void
    {
        $this->turno();
        $this->actingAs($this->cajero);
        $clave = $this->claveUnica();
        $original = $this->vender($this->ventaBasica(), $clave)->assertOk(); // la respuesta "se perdió"

        $this->actingAs($this->cocina());
        $this->assertArrayNotHasKey('factura_id', $this->vender($this->ventaBasica(), $clave)->assertStatus(422)->json());
        $this->actingAs($this->admin());
        $this->vender($this->ventaBasica(), $clave)->assertStatus(422);

        $this->actingAs($this->cajero);
        $this->vender($this->ventaBasica(), $clave)->assertOk()
            ->assertJsonPath('repetida', true)->assertJsonPath('factura_id', $original->json('factura_id'));
        $this->assertSame(1, Factura::count());
        $this->assertSame(8, (int) $this->pan->fresh()->stock_inicial);
        $this->assertSame(2, DB::table('movimientos_inventario')->count());
    }

    public function test_las_operaciones_pendientes_del_navegador_se_guardan_por_usuario(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->cajero);
        $this->agregarAMesa($mesa, [$this->hamburguesa->id => 1]);

        // El cobro de mesa usa el módulo de cobros pendientes (clave por usuario y factura)
        $html = $this->get("/admin/mesas/{$mesa->id}/checkout")->assertOk()->getContent();
        $this->assertStringContainsString('const usuarioId = '.$this->cajero->id.';', $html);
        $this->assertStringNotContainsString("'esencia.cobroMesaPendiente.' + (campoFactura", $html);
        $this->assertStringNotContainsString('sessionStorage.setItem', $html);
        $vista = file_get_contents(resource_path('views/checkout/index.blade.php'));
        $this->assertStringContainsString("'resources/js/cobros-pendientes.js'", $vista);
        $this->assertStringContainsString("'resources/js/cobros-pendientes.js'", file_get_contents(base_path('vite.config.js')));

        $modulo = file_get_contents(resource_path('js/cobros-pendientes.js'));
        $this->assertStringContainsString('`${PREFIJO}${usuarioId}.${facturaId}`', $modulo);
        $this->assertStringContainsString('entero(registro.usuario) !== entero(usuarioId)', $modulo);
        $this->assertStringNotContainsString("CAMPOS = ['_token'", $modulo);

        // La venta directa conserva su clave por usuario y además comprueba el usuario guardado
        $caja = file_get_contents(resource_path('js/pages/caja.js'));
        $this->assertStringContainsString('`esencia.caja.ventaPendiente.${cfg.usuarioId}`', $caja);
        $this->assertStringContainsString('Number(op.usuario) === Number(cfg.usuarioId)', $caja);
        $this->assertSame($this->cajero->id, $this->configDeCaja()['usuarioId']);
    }

    // ---------------------------------------------------------------------------------------------

    /** Configuración JSON que la pantalla de caja entrega a resources/js/pages/caja.js. */
    private function configDeCaja(string $url = '/admin/caja'): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<script type="application/json" id="caja-config">(.*?)</script>#s', $html, $m), 'Falta la configuración de caja');

        return json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
