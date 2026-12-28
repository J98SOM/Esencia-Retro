<?php

namespace Tests\Feature\Seguridad;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Las rutas de facturas POS no exponen ni modifican facturas de alquiler, ni
 * facturas de mesas administrativas para quien no tiene ese permiso.
 */
class FacturasRestringidasTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        // Cocina solo ve facturas del turno de caja abierto (AccesoFacturas)
        $this->abrirCaja();
    }

    public function test_recibo_pos_permitido_a_cocina_y_admin_denegado_a_mesero(): void
    {
        $factura = $this->facturaPos($this->mesaNormal(), 'pagado');

        $this->actingAs($this->admin())->get("/admin/factura/{$factura->id}/pos-receipt")->assertOk();
        $this->actingAs($this->cocina())->get("/admin/factura/{$factura->id}/pos-receipt")->assertOk();
        $this->assertDenegadoWeb($this->actingAs($this->mesero())->get("/admin/factura/{$factura->id}/pos-receipt"));
    }

    public function test_cocina_no_ve_recibo_de_alquiler_ni_de_mesa_administrativa(): void
    {
        $evento = $this->facturaAlquiler();
        $deMesaAdmin = $this->facturaPos($this->mesaAdministrativa(), 'pagado');

        $this->actingAs($this->cocina());
        $this->assertDenegadoWeb($this->get("/admin/factura/{$evento->id}/pos-receipt"));
        $this->assertDenegadoWeb($this->get("/admin/factura/{$deMesaAdmin->id}/pos-receipt"));

        $this->actingAs($this->admin())->get("/admin/factura/{$evento->id}/pos-receipt")->assertOk();
    }

    public function test_listado_de_facturas_de_cocina_solo_muestra_pos(): void
    {
        $this->facturaAlquiler();
        $this->facturaPos($this->mesaNormal(), 'pagado');

        $this->actingAs($this->cocina())
            ->get('/admin/alquiler/list?tipo=evento')
            ->assertOk()
            ->assertDontSee('Cliente Evento');
    }

    public function test_api_caja_no_expone_alquileres_a_cocina(): void
    {
        $evento = $this->facturaAlquiler();
        $pos = $this->facturaPos($this->mesaNormal());
        $deMesaAdmin = $this->facturaPos($this->mesaAdministrativa());
        Sanctum::actingAs($this->cocina());

        $ids = collect($this->getJson('/api/caja')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($pos->id));
        $this->assertFalse($ids->contains($evento->id));
        $this->assertFalse($ids->contains($deMesaAdmin->id));

        $this->getJson("/api/caja/{$pos->id}")->assertOk();
        $this->getJson("/api/caja/{$evento->id}")->assertNotFound();
        $this->getJson("/api/caja/{$deMesaAdmin->id}")->assertNotFound();
    }

    public function test_api_caja_no_modifica_alquileres(): void
    {
        $evento = $this->facturaAlquiler();
        Sanctum::actingAs($this->cocina());

        $this->putJson("/api/caja/{$evento->id}", ['invoice' => [
            'factura_id' => $evento->id, 'total' => 1, 'items' => [], 'estatus' => 'pagado',
        ]])->assertForbidden();

        $this->postJson('/api/caja', ['invoice' => [
            'factura_id' => $evento->id, 'tipo' => 'pos', 'total' => 1, 'items' => [],
        ]])->assertForbidden();

        $this->postJson('/api/caja', ['invoice' => [
            'tipo' => 'evento', 'total' => 1, 'items' => [],
        ]])->assertForbidden();

        $this->assertDatabaseCount('facturas', 1);
        $this->assertDatabaseHas('facturas', [
            'id' => $evento->id, 'tipo' => 'evento', 'monto_total' => 350000, 'estatus' => 'pendiente',
        ]);
    }

    public function test_admin_no_puede_borrar_alquiler_desde_api_de_caja(): void
    {
        $evento = $this->facturaAlquiler();
        Sanctum::actingAs($this->admin());

        $this->deleteJson("/api/caja/{$evento->id}");

        $this->assertDatabaseHas('facturas', ['id' => $evento->id]);
    }
}
