<?php

namespace Tests\Feature\Seguridad;

use App\Events\PedidoActualizado;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Models\RealtimeEvent;
use App\Support\AccesoFacturas;
use App\Support\EstadoFactura;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PROMPT 03: accesos secundarios.
 * Cocina (lista y estados), preload de Caja, mesas administrativas en Caja POS,
 * interpretación única del estado pagado, realtime (events/stream) y canal Pusher.
 */
class AccesosSecundariosTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->abrirCaja();
    }

    private function itemEn(Factura $factura, string $producto): ProductoXFactura
    {
        return ProductoXFactura::create([
            'factura_id' => $factura->id,
            'producto_id' => Producto::create(['nombre' => $producto, 'precio' => 1000, 'categoria' => 'comida'])->id,
            'cantidad' => 1,
            'precio_unitario' => 1000,
        ]);
    }

    /** Pedido POS normal, pedido de mesa administrativa y alquiler, todos pendientes. */
    private function escenarioCocina(): array
    {
        $normal = $this->itemEn($this->facturaPos($this->mesaNormal()), 'Arepa Normal');
        $admin = $this->itemEn($this->facturaPos($this->mesaAdministrativa()), 'Plato Gerencia');
        $evento = $this->itemEn($this->facturaAlquiler(), 'Sonido Evento');

        return [$normal, $admin, $evento];
    }

    // ---- 1. Lista de pedidos en /admin/cocina -------------------------------

    public function test_cocina_no_ve_pedidos_de_alquiler_ni_de_mesas_administrativas(): void
    {
        [$normal, $admin, $evento] = $this->escenarioCocina();
        $url = fn ($item) => route('admin.cocina.item.status', ['id' => $item->id]);

        $this->actingAs($this->cocina())->get('/admin/cocina')
            ->assertOk()
            ->assertSee($url($normal), false)
            ->assertDontSee($url($admin), false)
            ->assertDontSee($url($evento), false);

        // La vista parcial (refresco AJAX) aplica la misma restricción
        $this->get('/admin/cocina?partial=1')->assertOk()
            ->assertSee($url($normal), false)->assertDontSee($url($admin), false)->assertDontSee($url($evento), false);

        // El administrador ve también las mesas administrativas, pero (etapa 05.3) la
        // cocina trabaja solo con pedidos POS, incluso para administración: ningún alquiler
        $this->actingAs($this->admin())->get('/admin/cocina')->assertOk()
            ->assertSee($url($normal), false)->assertSee($url($admin), false)->assertDontSee($url($evento), false);
    }

    public function test_cocina_no_ve_pedidos_pagados_con_variantes_de_estado(): void
    {
        $factura = $this->facturaPos($this->mesaNormal());
        $item = $this->itemEn($factura, 'Ya Cobrado');
        $factura->forceFill(['estatus' => ' PAGADA '])->save();

        $this->actingAs($this->cocina())->get('/admin/cocina')->assertOk()
            ->assertDontSee(route('admin.cocina.item.status', ['id' => $item->id]), false);
    }

    // ---- 2. Cambio de estado en cocina --------------------------------------

    public function test_cocina_solo_cambia_estado_de_pedidos_que_puede_operar(): void
    {
        [$normal, $admin, $evento] = $this->escenarioCocina();
        $this->actingAs($this->cocina());

        $this->post("/admin/cocina/item/{$admin->id}/status", ['estatus' => 'entregado'])->assertNotFound();
        $this->post("/admin/cocina/item/{$evento->id}/status", ['estatus' => 'entregado'])->assertNotFound();
        $this->assertDatabaseMissing('estatusxfactura', ['productosxfactura_id' => $admin->id, 'estatus' => 'entregado']);
        $this->assertDatabaseMissing('estatusxfactura', ['productosxfactura_id' => $evento->id, 'estatus' => 'entregado']);

        $this->post("/admin/cocina/item/{$normal->id}/status", ['estatus' => 'en preparacion'])
            ->assertRedirect(route('admin.cocina'));
        $this->assertDatabaseHas('estatusxfactura', ['productosxfactura_id' => $normal->id, 'estatus' => 'en preparacion']);
    }

    public function test_cocina_no_cambia_estado_de_pedidos_pagados(): void
    {
        $factura = $this->facturaPos($this->mesaNormal());
        $item = $this->itemEn($factura, 'Cobrado');
        $factura->forceFill(['estatus' => 'pagado'])->save();

        $this->actingAs($this->cocina())
            ->post("/admin/cocina/item/{$item->id}/status", ['estatus' => 'pendiente'])
            ->assertNotFound();
    }

    public function test_estado_de_cocina_solo_acepta_valores_validos(): void
    {
        [$normal] = $this->escenarioCocina();

        $this->actingAs($this->cocina())
            ->from('/admin/cocina')
            ->post("/admin/cocina/item/{$normal->id}/status", ['estatus' => '<script>alert(1)</script>'])
            ->assertSessionHasErrors('estatus');
        $this->assertDatabaseMissing('estatusxfactura', ['productosxfactura_id' => $normal->id, 'estatus' => '<script>alert(1)</script>']);
    }

    // ---- 3. /alquiler/caja/preload -------------------------------------------

    private function preload(array $datos)
    {
        return $this->postJson('/alquiler/caja/preload', $datos, ['X-Requested-With' => 'XMLHttpRequest']);
    }

    public function test_preload_rechaza_mesas_administrativas_sin_permiso(): void
    {
        $mesa = $this->mesaAdministrativa();
        $this->facturaPos($mesa);

        $this->actingAs($this->cocina());
        $this->preload(['mesa_id' => $mesa->id, 'products' => []])->assertForbidden();
        $this->assertNull(session('caja_preload'));
    }

    public function test_preload_de_admin_exige_mesa_administrativa_desbloqueada(): void
    {
        $mesa = $this->mesaAdministrativa();
        $factura = $this->facturaPos($mesa);
        $this->actingAs($this->admin());

        $this->preload(['mesa_id' => $mesa->id])->assertForbidden();

        $this->postJson("/admin/mesas/{$mesa->id}/verify-password", ['password' => 'clave-mesa-admin'])->assertOk();
        // Etapa 05.2: con un pedido pendiente no se precarga otra venta; se indica
        // cobrar ESE pedido (factura explícita) desde su pantalla de cobro.
        $this->preload(['mesa_id' => $mesa->id])->assertStatus(409)
            ->assertJsonPath('codigo', 'mesa_con_pedido')
            ->assertJsonPath('cobro_url', route('admin.checkout', ['id' => $mesa->id]));
        $this->assertSame([], session(\App\Http\Controllers\CajaController::SESION_PRECARGAS, []));
        $this->assertSame('pendiente', $factura->fresh()->estatus);
    }

    public function test_preload_solo_asocia_facturas_pos_pendientes(): void
    {
        $mesa = $this->mesaNormal();
        $pagada = $this->facturaPos($mesa, 'pagado');
        $evento = $this->facturaAlquiler();
        $evento->forceFill(['mesa_id' => $mesa->id])->save();

        $this->actingAs($this->cocina());
        // Sin pedido POS pendiente (la pagada y el alquiler no cuentan): venta directa para la mesa
        $this->preload(['mesa_id' => $mesa->id])->assertOk();
        $precargas = session(\App\Http\Controllers\CajaController::SESION_PRECARGAS);
        $this->assertCount(1, $precargas);
        $this->assertArrayNotHasKey('factura_id', array_values($precargas)[0]);

        // Con un pedido POS pendiente: nunca se asocia en sesión; se cobra con su factura explícita
        $pendiente = $this->facturaPos($mesa);
        $this->preload(['mesa_id' => $mesa->id])->assertStatus(409)->assertJsonPath('cobro_url', route('admin.checkout', ['id' => $mesa->id]));
        $this->assertCount(1, session(\App\Http\Controllers\CajaController::SESION_PRECARGAS));
        $this->assertSame('pendiente', $pendiente->fresh()->estatus);
        $this->assertNull(session('caja_preload'));
    }

    public function test_preload_valida_la_entrada(): void
    {
        $this->actingAs($this->cocina());

        $this->preload(['mesa_id' => 999999])->assertStatus(422);
        $this->preload(['products' => [['qty' => 1]]])->assertStatus(422);
        $this->preload(['products' => [['id' => 1, 'qty' => -5]]])->assertStatus(422);
        $this->assertNull(session('caja_preload'));
    }

    public function test_preload_denegado_a_mesero(): void
    {
        $this->actingAs($this->mesero());
        $this->preload(['mesa_id' => $this->mesaNormal()->id])->assertForbidden();
    }

    // ---- 4. Mesas administrativas en Caja POS ---------------------------------

    public function test_cocina_no_registra_ventas_de_mesas_administrativas_en_caja(): void
    {
        $mesa = $this->mesaAdministrativa();
        Sanctum::actingAs($this->cocina());

        $this->postJson('/api/caja', ['invoice' => [
            'mesa_id' => $mesa->id, 'tipo' => 'pos', 'total' => 1000, 'items' => [], 'medio_pago' => 'efectivo',
        ]])->assertForbidden();

        $this->assertDatabaseCount('facturas', 0);
    }

    // ---- 5. Interpretación única del estado pagado ----------------------------

    public function test_la_regla_de_estado_pagado_es_la_misma_en_php_y_sql(): void
    {
        foreach (['pagado', 'PAGADA', ' Pagado ', "pagada\t"] as $estatus) {
            $this->assertTrue(EstadoFactura::esPagada($estatus), "PHP: '{$estatus}'");
        }
        foreach (['pendiente', 'pagado parcial', '', null] as $estatus) {
            $this->assertFalse(EstadoFactura::esPagada($estatus), 'PHP: '.var_export($estatus, true));
        }

        $ids = [];
        foreach (['pagado', 'PAGADA', ' Pagado ', 'pendiente'] as $estatus) {
            $f = $this->facturaPos();
            $f->forceFill(['estatus' => $estatus])->save();
            $ids[$estatus] = $f->id;
        }

        $pagadasSql = Factura::whereIn(\DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA)->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$ids['pagado'], $ids['PAGADA'], $ids[' Pagado ']])->sort()->values()->all(), $pagadasSql);
    }

    public function test_cocina_no_ve_ventas_antiguas_pagadas_con_variantes_de_estado(): void
    {
        $antigua = $this->facturaPos($this->mesaNormal());
        $antigua->forceFill(['estatus' => ' PAGADA ', 'monto_total' => 555555, 'updated_at' => now()->subDay()])->saveQuietly();
        \App\Models\AperturaCaja::query()->update(['last_factura_id' => $antigua->id, 'fecha_apertura' => now()]);

        $this->actingAs($this->cocina());
        $this->assertFalse(AccesoFacturas::esVisible($antigua));
        Sanctum::actingAs($this->cocina());
        $this->getJson("/api/caja/{$antigua->id}")->assertNotFound();
    }

    public function test_agregar_productos_a_mesa_con_factura_pagada_crea_un_pedido_nuevo(): void
    {
        $mesa = $this->mesaNormal();
        $pagada = $this->facturaPos($mesa);
        $pagada->forceFill(['estatus' => ' Pagada '])->save();
        $producto = Producto::create(['nombre' => 'Jugo', 'precio' => 4000, 'categoria' => 'bebidas']);
        $itemsAntes = ProductoXFactura::where('factura_id', $pagada->id)->count();

        $this->actingAs($this->mesero())->post("/admin/mesas/{$mesa->id}/pedido/add", [
            'producto_id' => $producto->id, 'cantidad' => 1,
        ]);

        // La factura pagada no recibe ítems nuevos: se abre otro pedido
        $this->assertSame($itemsAntes, ProductoXFactura::where('factura_id', $pagada->id)->count());
        $this->assertSame(2, Factura::where('mesa_id', $mesa->id)->count());
    }

    // ---- 6. Realtime events / stream ------------------------------------------

    private function eventos(): array
    {
        $normal = $this->mesaNormal();
        $admin = $this->mesaAdministrativa();
        $evento = $this->facturaAlquiler();
        $pos = $this->facturaPos($normal);

        return [
            'pos' => RealtimeEvent::record('factura.pagada', ['entity_type' => 'factura', 'entity_id' => $pos->id, 'mesa_id' => $normal->id, 'tipo' => 'pos'])->id,
            'mesa_admin' => RealtimeEvent::record('factura.pagada', ['entity_type' => 'factura', 'entity_id' => $pos->id, 'mesa_id' => $admin->id, 'tipo' => 'pos'])->id,
            'alquiler' => RealtimeEvent::record('factura.creada', ['entity_type' => 'factura', 'entity_id' => $evento->id, 'tipo' => 'evento', 'numero_orden' => '0001'])->id,
        ];
    }

    public function test_realtime_events_no_filtra_mesas_administrativas_ni_alquileres(): void
    {
        $ids = $this->eventos();

        foreach (['cocina', 'mesero'] as $rol) {
            Sanctum::actingAs($this->usuario($rol));
            $vistos = collect($this->getJson('/api/realtime/events')->assertOk()->json('data'))->pluck('id');
            $this->assertTrue($vistos->contains($ids['pos']), $rol);
            $this->assertFalse($vistos->contains($ids['mesa_admin']), $rol);
            $this->assertFalse($vistos->contains($ids['alquiler']), $rol);

            // Filtrar por mesa no evita la restricción
            $this->assertSame([], $this->getJson('/api/realtime/events?mesa_id='.Mesa::where('es_admin', true)->value('id'))->json('data'));
        }

        Sanctum::actingAs($this->admin());
        $this->assertCount(3, $this->getJson('/api/realtime/events')->json('data'));
    }

    public function test_realtime_stream_no_acepta_token_en_la_url(): void
    {
        $token = $this->mesero()->createToken('prueba')->plainTextToken;

        $this->getJson('/api/realtime/stream?token='.urlencode($token))->assertUnauthorized();
        $this->getJson('/api/realtime/stream')->assertUnauthorized();
    }

    // ---- 7. Canal de Pusher -----------------------------------------------------

    private function usarPusherDePrueba(): void
    {
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'clave-prueba',
            'broadcasting.connections.pusher.secret' => 'secreto-prueba',
            'broadcasting.connections.pusher.app_id' => '1',
        ]);
        Broadcast::purge();
        Broadcast::forgetDrivers();
        require base_path('routes/channels.php');
    }

    public function test_el_evento_de_pedidos_se_emite_en_un_canal_privado(): void
    {
        $canales = (new PedidoActualizado($this->mesaNormal()->id, 'Se agregó Arepa'))->broadcastOn();

        $this->assertCount(1, $canales);
        $this->assertInstanceOf(PrivateChannel::class, $canales[0]);
        $this->assertSame('private-pedidos', $canales[0]->name);
    }

    public function test_el_evento_no_describe_la_actividad_de_mesas_administrativas(): void
    {
        $this->assertNull((new PedidoActualizado($this->mesaAdministrativa()->id, 'Se agregó Plato'))->broadcastWith()['message']);
        $this->assertSame('Se agregó Arepa', (new PedidoActualizado($this->mesaNormal()->id, 'Se agregó Arepa'))->broadcastWith()['message']);
    }

    public function test_solo_roles_operativos_se_suscriben_al_canal_privado(): void
    {
        $this->usarPusherDePrueba();
        $datos = ['socket_id' => '1234.5678', 'channel_name' => 'private-pedidos'];

        foreach (['admin', 'cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol))->post('/broadcasting/auth', $datos)
                ->assertOk()->assertJsonStructure(['auth']);
        }

        $this->actingAs($this->usuario(null))->post('/broadcasting/auth', $datos)->assertForbidden();
        $this->actingAs($this->usuario('supervisor'))->post('/broadcasting/auth', $datos)->assertForbidden();

        auth()->logout();
        $this->post('/broadcasting/auth', $datos)->assertForbidden();
    }
}
