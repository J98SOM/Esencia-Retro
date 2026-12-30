<?php

namespace Tests\Feature\Seguridad;

use App\Models\Factura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Cocina y mesero no consultan ventas generales ni estadísticas financieras;
 * sí ven los totales de los pedidos que necesitan para operar.
 */
class InformacionFinancieraTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    /** Factura pagada de un turno anterior (antes de la apertura actual). */
    private function ventaDeTurnoAnterior(): Factura
    {
        $factura = $this->facturaPos($this->mesaNormal(), 'pagado');
        $factura->forceFill(['monto_total' => 987654, 'updated_at' => now()->subDay()])->saveQuietly();

        return $factura;
    }

    public function test_dashboard_oculta_ventas_y_producto_mas_vendido_a_cocina_y_mesero(): void
    {
        $this->abrirCaja();
        $this->facturaPos(null, 'pagado')->forceFill(['monto_total' => 123456])->saveQuietly();

        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol))->get('/admin/dashboard')
                ->assertOk()
                ->assertDontSee('Ventas del Día')
                ->assertDontSee('Producto Más Vendido')
                ->assertDontSee('123,456')
                ->assertSee('Pedidos Activos');
        }

        $this->actingAs($this->admin())->get('/admin/dashboard')
            ->assertOk()
            ->assertSee('Ventas del Día')
            ->assertSee('123,456')
            ->assertSee('Producto Más Vendido');
    }

    public function test_trabajadores_ven_el_total_del_pedido_de_su_mesa(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $this->facturaPos($mesa)->forceFill(['monto_total' => 45600])->saveQuietly();

        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol))->get('/admin/dashboard')->assertOk()->assertSee('45,600');
        }
        // El cobro muestra en su elemento de total el valor calculado con las líneas del pedido
        // ($10.000 en facturaPos), no el monto_total guardado (45.600). Se comprueba el elemento
        // y no solo el texto, porque $10.000 también es el precio de la línea.
        // Fase 06: antes se buscaba '45', que solo aparecía en un color de la configuración del
        // CDN de Tailwind (#46453f), no en el total.
        $html = $this->actingAs($this->cocina())->get("/admin/mesas/{$mesa->id}/checkout")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="total-to-pay-el"[^>]*>\s*\$10\.000\s*</', $html);
    }

    public function test_caja_de_cocina_no_muestra_arqueo_ni_monto_inicial(): void
    {
        $caja = $this->abrirCaja();
        $caja->forceFill(['monto_inicial' => 777000])->save();

        $this->actingAs($this->cocina())->get('/admin/caja')
            ->assertOk()
            ->assertDontSee('Productos Vendidos en el Turno')
            ->assertDontSee('Total Esperado en Caja')
            ->assertDontSee('777,000')
            ->assertDontSee('Cerrar Turno')
            ->assertDontSee(route('admin.caja.cierre'), false);

        $this->actingAs($this->admin())->get('/admin/caja')
            ->assertOk()
            ->assertSee('Productos Vendidos en el Turno')
            ->assertSee('777,000')
            ->assertSee(route('admin.caja.cierre'), false);
    }

    public function test_cocina_con_caja_cerrada_no_ve_formulario_de_apertura(): void
    {
        $this->actingAs($this->cocina())->get('/admin/caja')
            ->assertOk()
            ->assertSee('Solo el administrador puede abrir la caja')
            ->assertDontSee(route('admin.caja.apertura'), false);

        $this->actingAs($this->admin())->get('/admin/caja')
            ->assertOk()
            ->assertSee(route('admin.caja.apertura'), false);
    }

    public function test_modal_caja_cerrada_solo_ofrece_abrir_al_admin(): void
    {
        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol))->get('/admin/dashboard')
                ->assertOk()
                ->assertSee('Pide al Administrador abrir caja')
                ->assertDontSee('Abrir Caja</a>', false);
        }
        $this->actingAs($this->admin())->get('/admin/dashboard')->assertOk()->assertDontSee('Pide al Administrador abrir caja');
    }

    public function test_cocina_solo_ve_facturas_del_turno_actual(): void
    {
        $anterior = $this->ventaDeTurnoAnterior();
        $this->abrirCaja()->forceFill(['last_factura_id' => $anterior->id])->save();
        $actual = $this->facturaPos($this->mesaNormal(), 'pagado');

        $cocina = $this->cocina();

        // Web: listado y recibo
        $this->actingAs($cocina)->get('/admin/alquiler/list')->assertOk()->assertDontSee('987.654');
        $this->assertDenegadoWeb($this->get("/admin/factura/{$anterior->id}/pos-receipt"));
        $this->get("/admin/factura/{$actual->id}/pos-receipt")->assertOk();

        // API
        Sanctum::actingAs($cocina);
        $ids = collect($this->getJson('/api/caja')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($actual->id));
        $this->assertFalse($ids->contains($anterior->id));
        $this->getJson("/api/caja/{$anterior->id}")->assertNotFound();

        // Admin ve el historial completo
        $this->actingAs($this->admin())->get('/admin/alquiler/list')->assertOk()->assertSee('987.654');
        $this->get("/admin/factura/{$anterior->id}/pos-receipt")->assertOk();
    }

    public function test_cocina_sin_caja_abierta_no_ve_historial_de_ventas(): void
    {
        $venta = $this->ventaDeTurnoAnterior();
        $cocina = $this->cocina();

        $this->actingAs($cocina)->get('/admin/alquiler/list')->assertOk()->assertDontSee('987.654');
        Sanctum::actingAs($cocina);
        $this->assertSame([], $this->getJson('/api/caja')->assertOk()->json('data'));
        $this->getJson("/api/caja/{$venta->id}")->assertNotFound();
    }

    public function test_cocina_no_modifica_ventas_de_turnos_anteriores_por_api(): void
    {
        $anterior = $this->ventaDeTurnoAnterior();
        $this->abrirCaja()->forceFill(['last_factura_id' => $anterior->id])->save();
        Sanctum::actingAs($this->cocina());

        $this->putJson("/api/caja/{$anterior->id}", ['invoice' => [
            'factura_id' => $anterior->id, 'total' => 1, 'items' => [],
        ]])->assertForbidden();
        $this->postJson('/api/caja', ['invoice' => [
            'factura_id' => $anterior->id, 'tipo' => 'pos', 'total' => 1, 'items' => [],
        ]])->assertForbidden();

        $this->assertDatabaseHas('facturas', ['id' => $anterior->id, 'monto_total' => 987654]);
    }

    public function test_reportes_siguen_siendo_exclusivos_del_admin(): void
    {
        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->assertDenegadoWeb($this->get('/admin/reportes'));
            $this->assertDenegadoWeb($this->get('/admin/reportes/exportar'));
        }
    }
}
