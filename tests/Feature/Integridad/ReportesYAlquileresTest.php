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
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use App\Support\Reportes\ReporteVentas;
use Tests\TestCase;

/**
 * Etapa 04 - Bloque C: reportes exactos y consistentes, y alquileres separados.
 */
class ReportesYAlquileresTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $plato;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->plato = Producto::create(['nombre' => 'Plato', 'precio' => 70000, 'categoria' => 'comida']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function turno(): AperturaCaja
    {
        $this->actingAs($this->admin())->post('/admin/caja/apertura', ['trabajador' => 'Turno', 'monto_inicial' => 50000])
            ->assertSessionHas('success');

        return AperturaCaja::where('estado', 'abierta')->firstOrFail();
    }

    /** Pedido en una mesa nueva tomado por $mesero y cobrado por $cajero. */
    private function venta(array $montos, int $cantidad = 1, $mesero = null, $cajero = null): Factura
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($mesero ?? $this->admin())
            ->post("/admin/mesas/{$mesa->id}/pedido/add", ['producto_id' => $this->plato->id, 'cantidad' => $cantidad])
            ->assertSessionHasNoErrors();
        $factura = Factura::where('mesa_id', $mesa->id)->latest('id')->firstOrFail();
        $this->actingAs($cajero ?? $this->admin());
        $this->cobrarMesa($mesa, $montos, $factura)->assertSessionHasNoErrors();

        return $factura->fresh();
    }

    private function reporte(array $filtro = [])
    {
        return $this->actingAs($this->admin())->get('/admin/reportes?'.http_build_query($filtro))->assertOk();
    }

    // ---- Totales por método y consistencia -----------------------------------

    public function test_reporte_dashboard_cierre_y_csv_coinciden_con_cambio_y_pago_mixto(): void
    {
        $turno = $this->turno();
        // 70.000 pagado con 100.000 en efectivo (cambio 30.000)
        $this->venta(['monto_efectivo' => 100000]);
        // 140.000: 50.000 tarjeta + 20.000 QR + 100.000 efectivo (cambio 30.000)
        $this->venta(['monto_tarjeta' => 50000, 'monto_qr' => 20000, 'monto_efectivo' => 100000], 2);
        // Pedido pendiente y alquiler pagado: no son ventas POS cobradas
        $pendiente = $this->mesaNormal();
        $this->post("/admin/mesas/{$pendiente->id}/pedido/add", ['producto_id' => $this->plato->id, 'cantidad' => 5]);
        $this->facturaAlquiler()->forceFill(['estatus' => 'pagada'])->save();

        $r = $this->reporte(['periodo' => 'diario']);
        $r->assertViewHas('ventasTotales', 210000);
        $r->assertViewHas('pedidosCompletados', 2);
        $r->assertViewHas('ticketPromedio', 105000);
        $r->assertViewHas('productosVendidos', 3);
        $r->assertViewHas('metodosPago', fn ($m) => $m['efectivo_recibido'] == 200000 && $m['cambio'] == 60000
            && $m['efectivo'] == 140000 && $m['tarjeta'] == 50000 && $m['qr'] == 20000);
        $r->assertViewHas('totalMetodosSum', 210000); // los métodos netos suman el total vendido
        // Alquiler marcado pagado sin pagos registrados (histórico): registrado, no recibido
        $r->assertViewHas('alquileres', fn ($a) => $a['registrados']['cantidad'] === 1 && $a['registrados']['total'] === 35000000
            && $a['recibido']['total'] === 0 && $a['historicos']['cantidad'] === 1);
        $r->assertViewMissing('cancellationRate');

        // Dashboard: misma cifra
        $this->get('/admin/dashboard')->assertViewHas('ventasDia', 210000)->assertViewHas('topProducto', 'Plato');

        // Cierre: el efectivo esperado suma el neto (140.000), no lo recibido (200.000)
        $this->post('/admin/caja/cierre', ['monto_final' => 190000, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')])->assertSessionHas('success');
        $arqueo = Arqueo::congelado($turno->fresh());
        $this->assertSame(14000000, $arqueo['ventas_netas_efectivo']);
        $this->assertSame(19000000, $arqueo['efectivo_esperado']);
        $this->assertSame(0, $arqueo['diferencia']);
        $this->assertSame(21000000, $arqueo['total_ventas']);

        // CSV: mismas facturas y mismos importes
        $csv = $this->get('/admin/reportes/exportar?periodo=diario')->assertOk()->streamedContent();
        $filas = array_map(fn ($l) => str_getcsv($l, ';'), array_values(array_filter(explode("\n", trim(substr($csv, 3))))));
        $c = array_flip($filas[0]); // columnas por nombre (etapa 04.1 agregó columnas)
        $this->assertArrayHasKey('Efectivo neto', $c);
        $this->assertCount(3, $filas); // encabezado + 2 ventas POS (sin pendiente ni alquiler)
        $this->assertSame(210000.0, array_sum(array_map(fn ($f) => (float) $f[$c['Monto Total']], array_slice($filas, 1))));
        $this->assertSame(140000.0, array_sum(array_map(fn ($f) => (float) $f[$c['Efectivo neto']], array_slice($filas, 1))));
        $this->assertSame(['70000.00', '100000.00', '30000.00', '70000.00'], [$filas[1][$c['Monto Total']], $filas[1][$c['Efectivo recibido']], $filas[1][$c['Cambio']], $filas[1][$c['Efectivo neto']]]);
        $this->assertSame('#'.$turno->id, $filas[1][$c['Turno de caja']]);
        $this->assertSame(ReporteVentas::ORIGEN_COBRO, $filas[1][$c['Origen de la fecha']]);
        $this->assertSame('', $filas[1][$c['Observaciones']]);

        // El reporte por turno coincide con el cierre
        $this->reporte(['turno_id' => $turno->id])
            ->assertViewHas('ventasTotales', 210000)
            ->assertViewHas('metodosPago', fn ($m) => $m['efectivo'] == 140000);
    }

    // ---- Fechas: cobro vs creación, rangos y turnos nocturnos ----------------

    public function test_se_reporta_por_fecha_de_cobro_y_el_rango_incluye_el_dia_final(): void
    {
        Carbon::setTestNow('2026-12-18 20:00:00');
        $this->turno();
        $mesa = $this->mesaNormal();
        $this->post("/admin/mesas/{$mesa->id}/pedido/add", ['producto_id' => $this->plato->id, 'cantidad' => 1]);
        $factura = Factura::where('mesa_id', $mesa->id)->firstOrFail();

        // Creado el 18, cobrado el 20 a las 23:30
        Carbon::setTestNow('2026-12-20 23:30:00');
        $this->cobrarMesa($mesa, ['monto_efectivo' => 70000], $factura)->assertSessionHasNoErrors();

        $this->reporte(['fecha' => '2026-12-18'])->assertViewHas('ventasTotales', 0);
        $this->reporte(['fecha' => '2026-12-20'])->assertViewHas('ventasTotales', 70000);
        // Reproducción R12: un rango por fechas incluye completo el día final
        $this->reporte(['fecha_inicio' => '2026-12-19', 'fecha_fin' => '2026-12-20'])->assertViewHas('ventasTotales', 70000);
        // Rango con hora (datetime-local): hasta 23:30 incluye ese minuto
        $this->reporte(['fecha_inicio' => '2026-12-20T00:00', 'fecha_fin' => '2026-12-20T23:30'])->assertViewHas('ventasTotales', 70000);
        $this->reporte(['fecha_inicio' => '2026-12-20T00:00', 'fecha_fin' => '2026-12-20T23:29'])->assertViewHas('ventasTotales', 0);
        // Semanal: últimos 7 días incluyendo hoy
        Carbon::setTestNow('2026-12-26 10:00:00');
        $this->reporte(['periodo' => 'semanal'])->assertViewHas('ventasTotales', 70000);
        Carbon::setTestNow('2026-12-27 10:00:00');
        $this->reporte(['periodo' => 'semanal'])->assertViewHas('ventasTotales', 0);

        // Fechas inválidas: error de validación, no error 500
        $this->actingAs($this->admin())->get('/admin/reportes?fecha_inicio=no-es-fecha&fecha_fin=2026-12-20')->assertSessionHasErrors('fecha_inicio');
        $this->get('/admin/reportes?fecha_inicio=2026-12-21&fecha_fin=2026-12-20')->assertSessionHasErrors('fecha_fin');
    }

    public function test_turno_nocturno_que_cruza_la_medianoche(): void
    {
        Carbon::setTestNow('2026-12-19 21:00:00');
        $turno = $this->turno();
        Carbon::setTestNow('2026-12-19 23:30:00');
        $this->venta(['monto_efectivo' => 70000]);
        Carbon::setTestNow('2026-12-20 01:30:00');
        $this->venta(['monto_tarjeta' => 70000]);
        Carbon::setTestNow('2026-12-20 03:00:00');
        $this->post('/admin/caja/cierre', ['monto_final' => 120000, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')])->assertSessionHas('success');

        // Por turno: ambas ventas; por día calendario: cada una en su día
        $this->reporte(['turno_id' => $turno->id])
            ->assertViewHas('ventasTotales', 140000)
            ->assertViewHas('cajasCerradas', fn ($c) => $c->count() === 1)
            ->assertViewHas('afluencia', fn ($a) => $a[23] === 1 && $a[1] === 1 && array_key_first($a) === 6);
        $this->reporte(['fecha' => '2026-12-19'])->assertViewHas('ventasTotales', 70000);
        $this->reporte(['fecha' => '2026-12-20'])->assertViewHas('ventasTotales', 70000)
            ->assertViewHas('cajasCerradas', fn ($c) => $c->count() === 1);

        $arqueo = Arqueo::congelado($turno->fresh());
        $this->assertSame(12000000, $arqueo['efectivo_esperado']);
        $this->assertSame(7000000, $arqueo['ventas_tarjeta']);
    }

    // ---- Personal sin asignaciones ficticias --------------------------------

    public function test_personal_se_atribuye_con_datos_reales_o_no_disponible(): void
    {
        $this->turno();
        $mesero = $this->mesero();
        $cocina = $this->cocina();
        $this->venta(['monto_efectivo' => 70000], 1, $mesero, $cocina);
        // Venta histórica sin datos de personal (anterior a la etapa 04)
        $historica = $this->facturaPos($this->mesaNormal(), 'pagado');
        $historica->forceFill(['pagada_at' => now(), 'creado_por' => null, 'cobrado_por' => null])->save();

        $r = $this->reporte();
        $r->assertViewHas('personal', function ($p) use ($mesero, $cocina) {
            $tomados = collect($p['tomados'])->keyBy('nombre');
            $cobrados = collect($p['cobrados'])->keyBy('nombre');

            return $tomados[$mesero->name]['pedidos'] === 1 && $tomados[$mesero->name]['total'] === 7000000
                && $tomados['No disponible']['pedidos'] === 1
                && $cobrados[$cocina->name]['pedidos'] === 1
                && $cobrados['No disponible']['total'] === 1000000
                && ! $tomados->has($this->admin()->name);
        });
        $r->assertSee('No disponible');

        $csv = $this->get('/admin/reportes/exportar')->streamedContent();
        $personalCsv = array_map(fn ($l) => array_slice(str_getcsv($l, ';'), 16, 2), array_slice(array_values(array_filter(explode("\n", trim($csv)))), 1));
        $this->assertContains([$mesero->name, $cocina->name], $personalCsv);
        $this->assertContains(['No disponible', 'No disponible'], $personalCsv);
    }

    public function test_csv_neutraliza_formulas(): void
    {
        $this->turno();
        $mesa = Mesa::create(['nombre' => '=HYPERLINK("http://x")', 'capacidad' => 2, 'es_admin' => false]);
        $this->post("/admin/mesas/{$mesa->id}/pedido/add", ['producto_id' => $this->plato->id, 'cantidad' => 1]);
        $this->cobrarMesa($mesa, ['monto_efectivo' => 70000]);

        $csv = $this->get('/admin/reportes/exportar')->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
    }

    public function test_auditoria_de_integridad_informa_sin_modificar(): void
    {
        $historica = $this->facturaPos($this->mesaNormal(), 'pagado'); // sin pagos, sin turno, sin fecha de cobro
        MetodoPago::create(['factura_id' => $this->facturaAlquiler()->id, 'metodo' => 'transferencia', 'valor' => null]);
        $antes = [DB::table('facturas')->get()->toArray(), DB::table('metodos_pago')->get()->toArray()];

        $this->artisan('auditoria:integridad', ['--detalle' => true])
            ->expectsOutputToContain('Facturas POS pagadas sin métodos de pago')
            ->expectsOutputToContain('No se modificó ningún dato.')
            ->assertSuccessful();

        $this->assertEquals($antes, [DB::table('facturas')->get()->toArray(), DB::table('metodos_pago')->get()->toArray()]);
        $this->assertNotNull($historica->fresh());
    }

    // ---- Alquileres ----------------------------------------------------------

    private function alquiler(array $invoice)
    {
        return $this->actingAs($this->admin())
            ->postJson('/admin/alquiler/store', ['invoice' => $invoice + [
                'fecha' => '2026-12-24',
                'cliente' => ['nombre' => 'Cliente', 'nit' => '123'],
                'medio_pago' => 'transferencia',
            ]]);
    }

    public function test_alquiler_calcula_total_en_servidor_y_conserva_conceptos_personalizados(): void
    {
        $r = $this->alquiler([
            'items' => [
                ['desc' => 'Alquiler salón 4 horas', 'cant' => 1, 'precio' => 350000, 'producto_id' => null],
                ['desc' => 'Sonido', 'cant' => 2.5, 'precio' => 30000.5],
            ],
            'total' => 425001.25,
        ])->assertCreated();

        $factura = Factura::findOrFail($r->json('factura_id'));
        $this->assertSame('evento', $factura->tipo);
        $this->assertSame('0001', $factura->numero_orden);
        $this->assertSame(425001.25, (float) $factura->monto_total);
        // Etapa 05.1: elegir un medio de pago no marca la factura como pagada ni inventa un pago
        $this->assertSame('pendiente', $factura->estatus);
        $this->assertNull($factura->pagada_at);
        $this->assertDatabaseHas('productosxfactura', ['factura_id' => $factura->id, 'descripcion' => 'Alquiler salón 4 horas', 'producto_id' => null, 'precio_unitario' => 350000]);
        $this->assertDatabaseCount('metodos_pago', 0);
        $this->assertDatabaseCount('pagos_alquiler', 0);

        // El siguiente usa el consecutivo propio de alquiler
        $this->alquiler(['items' => [['desc' => 'Decoración', 'cant' => 1, 'precio' => 1000]]])->assertCreated()->assertJson(['numero_orden' => '0002']);
    }

    public function test_alquiler_rechaza_total_manipulado_tipo_pos_y_cantidades_invalidas(): void
    {
        $item = [['desc' => 'Salón', 'cant' => 1, 'precio' => 350000]];
        $this->alquiler(['items' => $item, 'total' => 1])->assertStatus(422)->assertJsonValidationErrors('total');
        $this->alquiler(['items' => $item, 'tipo' => 'pos'])->assertStatus(422)->assertJsonValidationErrors('tipo');
        $this->alquiler(['items' => [['desc' => 'Salón', 'cant' => -1, 'precio' => 350000]]])->assertStatus(422);
        $this->alquiler(['items' => [['desc' => 'Salón', 'cant' => 1, 'precio' => -5]]])->assertStatus(422);
        $this->alquiler(['items' => [['desc' => 'Salón', 'cant' => 1, 'precio' => 1.234]]])->assertStatus(422);
        $this->alquiler(['items' => [['desc' => 'Salón', 'cant' => 1, 'precio' => 10, 'producto_id' => 99999]]])->assertStatus(422);
        $this->alquiler(['items' => []])->assertStatus(422);
        $this->alquiler(['items' => $item, 'estatus' => 'regalada'])->assertStatus(422);
        $this->alquiler(['items' => $item, 'estatus' => 'pagada'])->assertStatus(422)->assertJsonValidationErrors('estatus');

        $this->assertDatabaseCount('facturas', 0);
        $this->assertSame(0, (int) DB::table('secuencias_factura')->where('tipo', 'evento')->value('ultimo'));
    }

    public function test_alquiler_pendiente_no_se_asume_pagado_ni_entra_en_ventas_pos(): void
    {
        $turno = $this->turno();
        $r = $this->alquiler(['items' => [['desc' => 'Salón', 'cant' => 1, 'precio' => 350000]], 'estatus' => 'pendiente'])->assertCreated();
        $factura = Factura::findOrFail($r->json('factura_id'));

        $this->assertSame('pendiente', $factura->estatus);
        $this->assertNull($factura->pagada_at);
        $this->assertDatabaseCount('metodos_pago', 0);

        // Alquiler pagado con un anticipo que cubre el total: tampoco entra en las ventas POS ni en el arqueo
        $this->alquiler(['items' => [['desc' => 'Salón', 'cant' => 1, 'precio' => 200000]], 'idempotency_key' => $this->claveUnica(),
            'anticipo' => ['metodo' => 'qr', 'valor' => 200000]])->assertCreated()->assertJsonPath('cuenta.estado', 'pagado');
        $this->reporte()->assertViewHas('ventasTotales', 0)
            ->assertViewHas('alquileres', fn ($a) => $a['registrados']['cantidad'] === 2 && $a['registrados']['total'] === 55000000
                && $a['recibido']['total'] === 20000000 && $a['saldo_pendiente']['total'] === 35000000);
        $this->assertSame(0, Arqueo::calcular($turno->fresh())['total_ventas']);
    }
    public function test_alquiler_con_inventario_insuficiente_responde_409_sin_registrar(): void
    {
        $vino = Producto::create(['nombre' => 'Vino', 'precio' => 40000, 'categoria' => 'bebidas']);
        $botellas = Inventario::create(['producto_id' => $vino->id, 'nombre' => 'Botella vino', 'stock_inicial' => 3,
            'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);

        $this->alquiler(['items' => [['desc' => 'Vino', 'cant' => 5, 'precio' => 40000, 'producto_id' => $vino->id]]])->assertStatus(409);
        $this->assertSame(3, (int) $botellas->fresh()->stock_inicial);
        $this->assertDatabaseCount('facturas', 0);

        $r = $this->alquiler(['items' => [['desc' => 'Vino', 'cant' => 2, 'precio' => 40000, 'producto_id' => $vino->id]]])->assertCreated();
        $this->assertSame(1, (int) $botellas->fresh()->stock_inicial);

        // Edición sin identificador de línea (cliente antiguo): reemplaza la línea,
        // devuelve lo anterior y descuenta lo nuevo
        $this->postJson('/admin/alquiler/update', ['invoice' => [
            'factura_id' => $r->json('factura_id'),
            'revision' => $r->json('revision'),
            'items' => [['desc' => 'Vino', 'cant' => 3, 'precio' => 40000, 'producto_id' => $vino->id]],
        ]])->assertOk();
        $this->assertSame(0, (int) $botellas->fresh()->stock_inicial);
        $this->assertSame(120000.0, (float) Factura::find($r->json('factura_id'))->monto_total);
    }

    public function test_editar_alquiler_sin_items_conserva_items_y_total(): void
    {
        $r = $this->alquiler(['items' => [['desc' => 'Salón', 'cant' => 1, 'precio' => 350000]], 'estatus' => 'pendiente'])->assertCreated();
        $id = $r->json('factura_id');

        Sanctum::actingAs($this->admin());
        $this->putJson("/api/alquiler/{$id}", ['invoice' => ['observaciones' => 'Confirmado', 'total' => 1, 'revision' => 0]])->assertOk();
        // Etapa 05.1: el estado no se elige; marcarlo pagado se rechaza
        $this->putJson("/api/alquiler/{$id}", ['invoice' => ['estatus' => 'pagada', 'revision' => 1]])->assertStatus(422);

        $factura = Factura::findOrFail($id);
        $this->assertSame(350000.0, (float) $factura->monto_total, 'Sin ítems no se acepta un total arbitrario');
        $this->assertSame('pendiente', $factura->estatus);
        $this->assertNull($factura->pagada_at);
        $this->assertSame(1, ProductoXFactura::where('factura_id', $id)->count());
        $this->assertSame('Confirmado', $factura->observaciones);
    }
}
