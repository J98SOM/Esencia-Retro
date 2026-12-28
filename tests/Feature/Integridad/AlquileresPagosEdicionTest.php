<?php

namespace Tests\Feature\Integridad;

use App\Models\Factura;
use App\Models\Inventario;
use App\Models\MetodoPago;
use App\Models\PagoAlquiler;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Alquiler\CuentaAlquiler;
use App\Support\Inventario\Existencias;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.1: estados y pagos de alquileres, edición segura por línea,
 * protección de facturas con pagos, documentos y compatibilidad histórica.
 */
class AlquileresPagosEdicionTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $vino;

    private Inventario $botellas;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->admin = $this->admin();
        $this->vino = Producto::create(['nombre' => 'Vino', 'precio' => 40000, 'categoria' => 'bebidas']);
        $this->botellas = Inventario::create(['producto_id' => $this->vino->id, 'nombre' => 'Botella vino', 'stock_inicial' => 50,
            'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        Existencias::registrarAlta($this->botellas);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- Utilidades ------------------------------------------------------------

    /** Alquiler de 500.000: salón 420.000 + 2 vinos. */
    private function crear(array $extra = [])
    {
        return $this->actingAs($this->admin)->postJson('/admin/alquiler/store', ['invoice' => $extra + [
            'fecha' => '2026-12-24', 'cliente' => ['nombre' => 'Cliente Evento', 'nit' => '900123'],
            'items' => [['desc' => 'Alquiler salón', 'cant' => 1, 'precio' => 420000], ['desc' => 'Vino', 'cant' => 2, 'precio' => 40000, 'producto_id' => $this->vino->id]],
            'total' => 500000,
        ]]);
    }

    private function pagar(int $id, array $pagos, ?string $clave = null)
    {
        return $this->actingAs($this->admin)->postJson("/admin/alquiler/{$id}/pagos", ['pagos' => $pagos],
            ['Idempotency-Key' => $clave ?? $this->claveUnica()]);
    }

    private function cuenta(int $id): CuentaAlquiler
    {
        return CuentaAlquiler::para(Factura::findOrFail($id));
    }

    private function lineas(int $id): array
    {
        return ProductoXFactura::where('factura_id', $id)->orderBy('id')->get()->map(fn ($l) => [
            'id' => $l->id, 'desc' => $l->descripcion, 'cant' => (string) $l->cantidad, 'precio' => (string) $l->precio_unitario, 'producto_id' => $l->producto_id,
        ])->all();
    }

    private function editar(int $id, array $invoice)
    {
        $revision = (int) Factura::findOrFail($id)->revision;

        return $this->actingAs($this->admin)->postJson('/admin/alquiler/update', ['invoice' => $invoice + ['factura_id' => $id, 'revision' => $revision]]);
    }

    private function stock(): int
    {
        return (int) $this->botellas->fresh()->stock_inicial;
    }

    /** El stock coincide con la suma del libro de movimientos. */
    private function libroConsistente(): void
    {
        $this->assertSame($this->stock(), (int) DB::table('movimientos_inventario')->where('inventario_id', $this->botellas->id)->sum('cantidad'));
    }

    /** Alquiler histórico (anterior a la etapa) con ítem sin movimientos. */
    private function historico(string $estatus, ?string $valorMetodo, ?int $cantidadVino = 3): Factura
    {
        $f = Factura::create(['tipo' => 'evento', 'numero_orden' => '0099', 'fecha' => '2026-01-10', 'persona' => 'Histórico',
            'estatus' => $estatus, 'monto_total' => 120000 + 40000 * (int) $cantidadVino, 'cambio' => 0]);
        DB::table('productosxfactura')->insert(['factura_id' => $f->id, 'producto_id' => null, 'cantidad' => 1, 'precio_unitario' => 120000,
            'descripcion' => 'Salón', 'cantidad_sin_trazabilidad' => 0, 'estado_trazabilidad' => 'indeterminada']);
        if ($cantidadVino) {
            DB::table('productosxfactura')->insert(['factura_id' => $f->id, 'producto_id' => $this->vino->id, 'cantidad' => $cantidadVino,
                'precio_unitario' => 40000, 'descripcion' => 'Vino', 'cantidad_sin_trazabilidad' => $cantidadVino, 'estado_trazabilidad' => 'historica']);
        }
        DB::table('metodos_pago')->insert(['factura_id' => $f->id, 'metodo' => 'transferencia', 'valor' => $valorMetodo, 'created_at' => now(), 'updated_at' => now()]);

        return $f->fresh();
    }

    // ---- Devoluciones parciales por lotes ----------------------------------------

    public function test_devolucion_parcial_con_factores_distintos_sigue_los_lotes(): void
    {
        $id = $this->crear()->json('factura_id');                      // lote 1: 2 uds x factor 1 = 2
        $lineas = $this->lineas($id);
        $this->botellas->update(['descuento_inventario' => 3]);
        $lineas[1]['cant'] = 4;
        $this->editar($id, ['items' => $lineas])->assertOk();            // lote 2: 2 uds x factor 3 = 6
        $this->assertSame(42, $this->stock());

        $lineas[1]['cant'] = 2;                                         // salen las 2 más recientes (lote 2): 6
        $this->editar($id, ['items' => $lineas])->assertOk();
        $this->assertSame(48, $this->stock());
        $lineas[1]['cant'] = 1;                                         // 1 del lote 1: 1
        $this->editar($id, ['items' => $lineas])->assertOk();
        $this->assertSame(49, $this->stock());
        $this->editar($id, ['items' => [$lineas[0]]])->assertOk();      // retiro completo: lo que queda (1)
        $this->assertSame(50, $this->stock());

        $devoluciones = DB::table('movimientos_inventario')->where('tipo', 'devolucion')->orderBy('id')->get();
        $this->assertSame([6, 1, 1], $devoluciones->pluck('cantidad')->map(fn ($c) => (int) $c)->all());
        $this->assertSame(['2.00', '1.00', '1.00'], $devoluciones->pluck('cantidad_producto')->map(fn ($c) => (string) $c)->all());
        $this->assertSame(0, DB::table('conciliaciones_inventario')->count());
        $this->libroConsistente();
    }

    public function test_varios_lotes_sin_factor_concilian_lo_que_no_se_puede_determinar(): void
    {
        // Ítem con dos descuentos de la etapa 04 (sin factor ni unidades de producto)
        $f = Factura::create(['tipo' => 'evento', 'numero_orden' => '0050', 'fecha' => '2026-12-01', 'estatus' => 'pendiente', 'monto_total' => 160000, 'cambio' => 0]);
        $itemId = DB::table('productosxfactura')->insertGetId(['factura_id' => $f->id, 'producto_id' => $this->vino->id, 'cantidad' => 4,
            'precio_unitario' => 40000, 'descripcion' => 'Vino', 'cantidad_sin_trazabilidad' => 0, 'estado_trazabilidad' => 'completa']);
        foreach ([[-2, '2026-12-01 10:00:00', 'Ítem agregado'], [-6, '2026-12-02 10:00:00', 'Cantidad aumentada']] as [$cantidad, $fecha, $motivo]) {
            $actual = (int) $this->botellas->fresh()->stock_inicial;
            DB::table('inventarios')->where('id', $this->botellas->id)->update(['stock_inicial' => $actual + $cantidad]);
            DB::table('movimientos_inventario')->insert(['inventario_id' => $this->botellas->id, 'producto_id' => $this->vino->id, 'factura_id' => $f->id,
                'productosxfactura_id' => $itemId, 'cantidad' => $cantidad, 'tipo' => 'venta', 'stock_anterior' => $actual, 'stock_resultante' => $actual + $cantidad,
                'motivo' => $motivo, 'created_at' => $fecha]);
        }
        $this->assertSame(42, $this->stock());

        $lineas = $this->lineas($f->id);
        $lineas[0]['cant'] = 3;
        $this->editar($f->id, ['items' => $lineas])->assertOk();
        // No se sabe cuánto descontó cada unidad: no se devuelve nada y se concilia 1
        $this->assertSame(42, $this->stock());
        $this->assertSame(['1.00'], DB::table('conciliaciones_inventario')->pluck('cantidad')->map(fn ($c) => (string) $c)->all());
        // Retiro completo: exactamente lo que el libro registra (8)
        $this->editar($f->id, ['items' => [['desc' => 'Salón', 'cant' => 1, 'precio' => 1000]]])->assertOk();
        $this->assertSame(50, $this->stock());
        $this->libroConsistente();
    }
    // ---- Estados y pagos -------------------------------------------------------

    public function test_creacion_sin_anticipo_queda_pendiente(): void
    {
        $r = $this->crear(['medio_pago' => 'efectivo'])->assertCreated()
            ->assertJsonPath('cuenta.estado', 'pendiente')->assertJsonPath('cuenta.total', '500000.00')
            ->assertJsonPath('cuenta.pagado', '0.00')->assertJsonPath('cuenta.saldo', '500000.00');

        $f = Factura::findOrFail($r->json('factura_id'));
        $this->assertSame('pendiente', $f->estatus);
        $this->assertNull($f->pagada_at);
        $this->assertSame(0, PagoAlquiler::count());
        $this->assertSame(0, MetodoPago::count(), 'Elegir un medio de pago no registra pagos');
    }

    public function test_anticipo_y_abono_posterior_siguen_el_ejemplo_del_negocio(): void
    {
        Carbon::setTestNow('2026-12-20 10:00:00');
        $r = $this->crear(['idempotency_key' => $this->claveUnica(), 'anticipo' => ['metodo' => 'efectivo', 'valor' => 150000, 'referencia' => 'Recibo 1']])
            ->assertCreated()->assertJsonPath('cuenta.estado', 'parcial')->assertJsonPath('cuenta.saldo', '350000.00');
        $id = $r->json('factura_id');
        $this->assertSame('Parcialmente pagado', $this->cuenta($id)->etiqueta());
        $this->assertSame('pendiente', Factura::find($id)->estatus);

        Carbon::setTestNow('2026-12-23 16:30:00');
        $this->pagar($id, [['metodo' => 'transferencia', 'valor' => 350000, 'referencia' => 'Comprobante 77']])->assertCreated()
            ->assertJsonPath('cuenta.estado', 'pagado')->assertJsonPath('cuenta.pagado', '500000.00')->assertJsonPath('cuenta.saldo', '0.00');

        $f = Factura::findOrFail($id);
        $this->assertSame('pagada', $f->estatus);
        $this->assertSame('2026-12-23 16:30:00', $f->pagada_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->admin->id, (int) $f->cobrado_por);
        $pagos = PagoAlquiler::where('factura_id', $id)->orderBy('id')->get();
        $this->assertSame(['efectivo', 'qr'], $pagos->pluck('metodo')->all());
        $this->assertSame(['2026-12-20 10:00:00', '2026-12-23 16:30:00'], $pagos->map(fn ($p) => $p->recibido_at->format('Y-m-d H:i:s'))->all());
        $this->assertSame(['Recibo 1', 'Comprobante 77'], $pagos->pluck('referencia')->all());
        $this->assertSame([$this->admin->id, $this->admin->id], $pagos->pluck('user_id')->map(fn ($u) => (int) $u)->all());

        // La auditoría no confunde un alquiler pagado con pagos individuales con un pago inconsistente
        Artisan::call('auditoria:integridad');
        $salida = Artisan::output();
        $this->assertMatchesRegularExpression('/Pagadas: pagos - cambio distinto del total\s*\|\s*0/', $salida);
        $this->assertMatchesRegularExpression('/Alquileres cuyo estatus no coincide con sus pagos registrados\s*\|\s*0/', $salida);
    }

    public function test_varios_abonos_en_fechas_distintas_y_pago_mixto(): void
    {
        $id = $this->crear()->json('factura_id');
        foreach (['2026-12-01 09:00:00' => 100000, '2026-12-05 12:00:00' => 50000.5, '2026-12-09 18:00:00' => 99999.5] as $fecha => $valor) {
            Carbon::setTestNow($fecha);
            $this->pagar($id, [['metodo' => 'tarjeta', 'valor' => $valor]])->assertCreated();
        }
        $this->assertSame(25000000, $this->cuenta($id)->pagado);
        $this->assertSame(25000000, $this->cuenta($id)->saldo());

        // Pago mixto: efectivo + QR en la misma operación, un registro por método
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 200000], ['metodo' => 'qr', 'valor' => 50000]])->assertCreated()
            ->assertJsonPath('cuenta.estado', 'pagado');
        $this->assertSame(5, PagoAlquiler::where('factura_id', $id)->count());
        $this->assertSame(50000000, (int) round(PagoAlquiler::where('factura_id', $id)->sum('valor') * 100));
    }

    public function test_pago_completo_y_rechazo_de_pagos_posteriores(): void
    {
        $id = $this->crear()->json('factura_id');
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 500000]])->assertCreated()->assertJsonPath('cuenta.estado', 'pagado');
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 1]])->assertStatus(409);
        $this->assertSame(1, PagoAlquiler::count());
    }

    public function test_abono_superior_al_saldo_y_valores_invalidos_se_rechazan_sin_registrar(): void
    {
        $id = $this->crear()->json('factura_id');
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 400000]])->assertCreated();

        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 100000.01]])->assertStatus(422)->assertJsonValidationErrors('pagos');
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 60000], ['metodo' => 'qr', 'valor' => 40001]])->assertStatus(422);
        foreach ([-5, '-5', 0, '0', 'abc', 1.234, '1e5', '99999999999999', null, ''] as $valor) {
            $this->pagar($id, [['metodo' => 'efectivo', 'valor' => $valor]])->assertStatus(422);
        }
        $this->pagar($id, [['metodo' => 'cheque', 'valor' => 1000]])->assertStatus(422);
        $this->pagar($id, [])->assertStatus(422);
        $this->pagar($id, array_fill(0, 4, ['metodo' => 'efectivo', 'valor' => 1]))->assertStatus(422);
        // Anticipo mayor que el total al crear
        $this->crear(['idempotency_key' => $this->claveUnica(), 'anticipo' => ['metodo' => 'efectivo', 'valor' => 500001]])->assertStatus(422);
        // Anticipo sin clave de idempotencia
        $this->crear(['anticipo' => ['metodo' => 'efectivo', 'valor' => 1000]])->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        $this->assertSame(1, PagoAlquiler::count());
        $this->assertSame(1, Factura::where('tipo', 'evento')->count());
        $this->assertSame(10000000, $this->cuenta($id)->saldo());
    }

    public function test_pagos_de_alquiler_no_entran_en_la_caja_pos_ni_en_su_arqueo(): void
    {
        $turno = $this->abrirCaja();
        $antes = \App\Support\Caja\Arqueo::calcular($turno);

        $id = $this->crear(['idempotency_key' => $this->claveUnica(), 'anticipo' => ['metodo' => 'efectivo', 'valor' => 150000]])
            ->assertCreated()->json('factura_id');
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 350000]])->assertCreated()->assertJsonPath('cuenta.estado', 'pagado');

        $f = Factura::findOrFail($id);
        $this->assertNull($f->apertura_caja_id, 'El alquiler no se imputa al turno de caja abierto');
        $this->assertSame(0, MetodoPago::where('factura_id', $id)->count(), 'Los pagos de alquiler no se registran como métodos de pago POS');
        $this->assertSame($antes, \App\Support\Caja\Arqueo::calcular($turno->fresh()), 'El arqueo POS no cambia con pagos de alquiler');
    }

    public function test_reintento_del_mismo_abono_no_lo_duplica(): void
    {
        $id = $this->crear()->json('factura_id');
        $clave = $this->claveUnica();
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 100000]], $clave)->assertCreated()->assertJsonPath('repetida', false);
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 100000]], $clave)->assertOk()->assertJsonPath('repetida', true)
            ->assertJsonPath('cuenta.pagado', '100000.00');
        // Misma clave con datos distintos: se rechaza
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 200000]], $clave)->assertStatus(422);
        $this->assertSame(1, PagoAlquiler::count());

        // Creación con anticipo repetida (doble clic): una sola factura y un solo pago
        $claveCrear = $this->claveUnica();
        $a = $this->crear(['idempotency_key' => $claveCrear, 'anticipo' => ['metodo' => 'qr', 'valor' => 50000]])->assertCreated();
        $b = $this->crear(['idempotency_key' => $claveCrear, 'anticipo' => ['metodo' => 'qr', 'valor' => 50000]])->assertOk();
        $this->assertSame($a->json('factura_id'), $b->json('factura_id'));
        $this->assertSame(2, Factura::where('tipo', 'evento')->count());
        $this->assertSame(2, PagoAlquiler::count());
    }

    // ---- Edición segura --------------------------------------------------------

    public function test_editar_datos_del_cliente_conserva_items_movimientos_e_inventario(): void
    {
        $id = $this->crear()->json('factura_id');
        $lineas = $this->lineas($id);
        $movimientos = DB::table('movimientos_inventario')->orderBy('id')->get()->toArray();
        $this->assertSame(48, $this->stock());

        $this->editar($id, ['cliente' => ['nombre' => 'Nuevo nombre', 'nit' => '111'], 'observaciones' => 'Montaje 8 a.m.',
            'items' => $lineas])->assertOk()->assertJsonPath('lineas.sin_cambios', 2);
        // Descripción y precio de una línea: sin tocar inventario
        $lineas[0]['desc'] = 'Alquiler salón principal';
        $lineas[0]['precio'] = '430000.00';
        $this->editar($id, ['items' => $lineas])->assertOk()->assertJsonPath('lineas.actualizadas', 1);

        $f = Factura::findOrFail($id);
        $this->assertSame('Nuevo nombre', $f->persona);
        $this->assertSame(510000.0, (float) $f->monto_total);
        $this->assertSame(array_column($lineas, 'id'), ProductoXFactura::where('factura_id', $id)->orderBy('id')->pluck('id')->all());
        $this->assertEquals($movimientos, DB::table('movimientos_inventario')->orderBy('id')->get()->toArray(), 'Ningún movimiento nuevo');
        $this->assertSame(48, $this->stock());
        $this->assertSame(2, (int) $f->revision);
    }

    public function test_editar_cantidades_ajusta_exactamente_la_diferencia(): void
    {
        $id = $this->crear()->json('factura_id');
        $lineas = $this->lineas($id);
        $vinoId = $lineas[1]['id'];

        $lineas[1]['cant'] = 5;
        $this->editar($id, ['items' => $lineas])->assertOk();
        $this->assertSame(45, $this->stock());
        $lineas[1]['cant'] = 1;
        $this->editar($id, ['items' => $lineas])->assertOk();
        $this->assertSame(49, $this->stock());

        $this->assertSame($vinoId, ProductoXFactura::where('factura_id', $id)->where('producto_id', $this->vino->id)->value('id'));
        $this->assertSame([-2, -3, 4], DB::table('movimientos_inventario')->where('productosxfactura_id', $vinoId)->orderBy('id')->pluck('cantidad')->map(fn ($c) => (int) $c)->all());
        $this->assertSame(460000.0, (float) Factura::find($id)->monto_total);

        // Retirar la línea y agregar una nueva: devuelve 1 y descuenta 3
        $this->editar($id, ['items' => [$lineas[0], ['desc' => 'Vino reserva', 'cant' => 3, 'precio' => 45000, 'producto_id' => $this->vino->id]]])->assertOk()
            ->assertJsonPath('lineas.retiradas', 1)->assertJsonPath('lineas.creadas', 1);
        $this->assertSame(47, $this->stock());
        $this->assertSame(0, DB::table('conciliaciones_inventario')->count());
        $this->libroConsistente();
    }

    public function test_editar_alquiler_historico_no_vuelve_a_descontar_ni_concilia_sin_cambios(): void
    {
        $f = $this->historico('pendiente', null);
        $lineas = $this->lineas($f->id);
        $this->assertSame(50, $this->stock());

        $this->editar($f->id, ['cliente' => ['nombre' => 'Histórico corregido'], 'items' => $lineas])->assertOk()->assertJsonPath('lineas.sin_cambios', 2);
        $this->assertSame(50, $this->stock(), 'No se descuenta otra vez');
        $this->assertSame(0, DB::table('conciliaciones_inventario')->count());
        $this->assertSame(array_column($lineas, 'id'), ProductoXFactura::where('factura_id', $f->id)->orderBy('id')->pluck('id')->all());
        $this->assertSame('historica', ProductoXFactura::find($lineas[1]['id'])->estado_trazabilidad);

        // Reducir 3 -> 1: las 2 unidades históricas no se devuelven; se concilian una sola vez
        $lineas[1]['cant'] = 1;
        $this->editar($f->id, ['items' => $lineas])->assertOk();
        $this->assertSame(50, $this->stock());
        $this->assertSame(['2.00'], DB::table('conciliaciones_inventario')->pluck('cantidad')->map(fn ($c) => (string) $c)->all());
        $this->editar($f->id, ['items' => $lineas])->assertOk();
        $this->assertSame(1, DB::table('conciliaciones_inventario')->count());
        $this->libroConsistente();
    }

    public function test_lineas_de_otra_factura_ids_repetidos_e_id_de_url_distinto_se_rechazan(): void
    {
        $a = $this->crear()->json('factura_id');
        $b = $this->crear()->json('factura_id');
        $lineasA = $this->lineas($a);
        $lineasB = $this->lineas($b);
        $antes = [DB::table('productosxfactura')->get()->toArray(), DB::table('movimientos_inventario')->count(), $this->stock()];

        $this->editar($a, ['items' => [$lineasA[0], $lineasB[1]]])->assertStatus(422)->assertJsonValidationErrors('items');
        $this->editar($a, ['items' => [$lineasA[0], $lineasA[0]]])->assertStatus(422);
        $this->editar($a, ['items' => [['id' => 'x', 'desc' => 'X', 'cant' => 1, 'precio' => 1]]])->assertStatus(422);
        Sanctum::actingAs($this->admin);
        $this->putJson("/api/alquiler/{$a}", ['invoice' => ['factura_id' => $b, 'observaciones' => 'x', 'revision' => 0]])->assertStatus(422);

        $this->assertEquals($antes, [DB::table('productosxfactura')->get()->toArray(), DB::table('movimientos_inventario')->count(), $this->stock()]);
        $this->assertNull(Factura::find($b)->observaciones);
    }

    public function test_formulario_desactualizado_se_rechaza(): void
    {
        $id = $this->crear()->json('factura_id');
        $this->actingAs($this->admin)->postJson('/admin/alquiler/update', ['invoice' => ['factura_id' => $id, 'revision' => 0, 'observaciones' => 'A']])->assertOk();
        $this->actingAs($this->admin)->postJson('/admin/alquiler/update', ['invoice' => ['factura_id' => $id, 'revision' => 0, 'observaciones' => 'B viejo']])->assertStatus(409);
        // Un pago también invalida el formulario abierto
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 1000]])->assertCreated();
        $this->actingAs($this->admin)->postJson('/admin/alquiler/update', ['invoice' => ['factura_id' => $id, 'revision' => 1, 'observaciones' => 'C']])->assertStatus(409);
        $this->actingAs($this->admin)->postJson('/admin/alquiler/update', ['invoice' => ['factura_id' => $id, 'observaciones' => 'D']])->assertStatus(422);
        $this->assertSame('A', Factura::find($id)->observaciones);
    }

    public function test_factura_con_pagos_no_admite_cambios_financieros_pero_si_datos_del_cliente(): void
    {
        $id = $this->crear()->json('factura_id');
        $this->pagar($id, [['metodo' => 'efectivo', 'valor' => 150000]])->assertCreated();
        $lineas = $this->lineas($id);
        $estado = [DB::table('productosxfactura')->get()->toArray(), $this->stock(), (string) Factura::find($id)->monto_total];

        $casos = [
            'cantidad' => array_replace_recursive($lineas, [1 => ['cant' => 3]]),
            'precio' => array_replace_recursive($lineas, [0 => ['precio' => 1]]),
            'producto' => array_replace_recursive($lineas, [1 => ['producto_id' => null]]),
            'retirar' => [$lineas[0]],
            'agregar' => [...$lineas, ['desc' => 'Extra', 'cant' => 1, 'precio' => 10000]],
        ];
        foreach ($casos as $caso => $items) {
            $this->editar($id, ['items' => $items])->assertStatus(409, "Caso {$caso}");
        }
        $this->assertEquals($estado, [DB::table('productosxfactura')->get()->toArray(), $this->stock(), (string) Factura::find($id)->monto_total]);

        $lineas[0]['desc'] = 'Salón (montaje especial)';
        $this->editar($id, ['cliente' => ['telefono' => '3001234567'], 'items' => $lineas])->assertOk();
        $this->assertSame('3001234567', Factura::find($id)->telefono);
        $this->assertSame(15000000, $this->cuenta($id)->pagado, 'Los pagos se conservan');

        // Totalmente pagada: igual
        $this->pagar($id, [['metodo' => 'tarjeta', 'valor' => 350000]])->assertCreated();
        $this->editar($id, ['items' => array_replace_recursive($this->lineas($id), [1 => ['cant' => 1]])])->assertStatus(409);
        $this->assertSame(2, PagoAlquiler::where('factura_id', $id)->count());
    }

    public function test_eliminar_alquiler_con_abonos_o_historico_se_impide(): void
    {
        $conAbono = $this->crear()->json('factura_id');
        $this->pagar($conAbono, [['metodo' => 'efectivo', 'valor' => 1000]])->assertCreated();
        $historicoPagado = $this->historico('pagada', null);
        $historicoConValor = $this->historico('pendiente', '50000.00');
        $sinPagos = $this->crear()->json('factura_id');

        foreach ([$conAbono, $historicoPagado->id, $historicoConValor->id] as $id) {
            $this->actingAs($this->admin)->delete("/admin/alquiler/{$id}")->assertRedirect()->assertSessionHas('error');
            Sanctum::actingAs($this->admin);
            $this->deleteJson("/api/alquiler/{$id}")->assertStatus(409);
            $this->assertDatabaseHas('facturas', ['id' => $id]);
        }
        $this->assertSame(1, PagoAlquiler::count());

        // Sin pagos: se puede eliminar y el inventario vuelve
        $this->assertSame(46, $this->stock());
        $this->actingAs($this->admin)->delete("/admin/alquiler/{$sinPagos}")->assertRedirect();
        $this->assertDatabaseMissing('facturas', ['id' => $sinPagos]);
        $this->assertSame(48, $this->stock());

        // La lista no ofrece eliminar alquileres con pagos
        $this->get('/admin/alquiler/list?tipo=evento')->assertOk()
            ->assertDontSee('action="'.route('admin.alquiler.delete', $conAbono).'"', false)
            ->assertSee('Parcialmente pagado')->assertSee('Pagado (histórico)')->assertSee('Revisión histórica');
    }

    // ---- Compatibilidad histórica ------------------------------------------------

    public function test_facturas_historicas_se_conservan_avisan_y_no_se_cobran_otra_vez(): void
    {
        $pagada = $this->historico('pagada', null);
        $conValor = $this->historico('pendiente', '50000.00');
        $pendiente = $this->historico('pendiente', null, null);
        $antes = [DB::table('facturas')->get()->toArray(), DB::table('metodos_pago')->get()->toArray()];

        $c = $this->cuenta($pagada->id);
        $this->assertSame(CuentaAlquiler::HISTORICO_PAGADO, $c->estado);
        $this->assertNull($c->saldo());
        $this->assertStringContainsString('Información histórica incompleta', $c->aviso);
        $this->assertStringContainsString('valor del pago', $c->aviso);
        $this->pagar($pagada->id, [['metodo' => 'efectivo', 'valor' => 1000]])->assertStatus(409);

        $this->assertSame(CuentaAlquiler::HISTORICO_INDETERMINADO, $this->cuenta($conValor->id)->estado);
        $this->pagar($conValor->id, [['metodo' => 'efectivo', 'valor' => 1000]])->assertStatus(409);

        // Pendiente histórica sin valores: se cobra normalmente
        $this->assertSame(CuentaAlquiler::PENDIENTE, $this->cuenta($pendiente->id)->estado);

        $this->assertEquals($antes, [DB::table('facturas')->get()->toArray(), DB::table('metodos_pago')->get()->toArray()], 'Nada se modificó');

        $this->pagar($pendiente->id, [['metodo' => 'efectivo', 'valor' => 120000]])->assertCreated()->assertJsonPath('cuenta.estado', 'pagado');
        $this->assertDatabaseHas('metodos_pago', ['factura_id' => $pendiente->id, 'metodo' => 'transferencia', 'valor' => null]);

        // Consulta y revisión: pantalla, impresión y PDF disponibles
        $this->actingAs($this->admin)->get("/admin/alquiler/{$pagada->id}/edit")->assertOk()->assertSee('Información histórica incompleta');
        $this->get("/admin/alquiler/{$pagada->id}/imprimir")->assertOk()->assertSee('PAGADO (REGISTRO HISTÓRICO)')->assertSee('Sin valor registrado');
        $this->get("/admin/alquiler/{$pagada->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        // Datos del cliente sí se pueden revisar
        $this->editar($pagada->id, ['observaciones' => 'Revisado'])->assertOk();
        $this->assertSame('pagada', Factura::find($pagada->id)->estatus);
    }

    public function test_auditoria_informa_alquileres_historicos_sin_modificar(): void
    {
        $this->historico('pagada', null);
        $this->historico('pendiente', '50000.00');
        $antes = DB::table('facturas')->get()->toArray();
        Artisan::call('auditoria:integridad');
        $salida = Artisan::output();
        $this->assertMatchesRegularExpression('/Alquileres pagados sin pagos individuales registrados \(histórico\)\s*\|\s*1/', $salida);
        $this->assertMatchesRegularExpression('/Alquileres con valores de pago históricos sin confirmar\s*\|\s*1/', $salida);
        $this->assertMatchesRegularExpression('/Alquileres con pagos que superan el total\s*\|\s*0/', $salida);
        $this->assertEquals($antes, DB::table('facturas')->get()->toArray());
    }

    // ---- Seguridad ---------------------------------------------------------------

    public function test_cocina_y_mesero_sin_acceso_al_modulo_financiero(): void
    {
        $id = $this->crear()->json('factura_id');
        foreach ([$this->cocina(), $this->mesero()] as $usuario) {
            $this->actingAs($usuario);
            foreach (["/admin/alquiler/{$id}/edit", "/admin/alquiler/{$id}/imprimir", "/admin/alquiler/{$id}/pdf", "/admin/alquiler?factura_id={$id}"] as $ruta) {
                $this->assertDenegadoWeb($this->get($ruta));
            }
            $this->postJson("/admin/alquiler/{$id}/pagos", ['pagos' => [['metodo' => 'efectivo', 'valor' => 1]]], ['Idempotency-Key' => $this->claveUnica()])->assertForbidden();
            Sanctum::actingAs($usuario);
            $this->getJson("/api/alquiler/{$id}")->assertForbidden();
            $this->postJson("/api/alquiler/{$id}/pagos", ['pagos' => [['metodo' => 'efectivo', 'valor' => 1]]], ['Idempotency-Key' => $this->claveUnica()])->assertForbidden();
            $this->getJson("/api/alquiler/{$id}/pdf")->assertForbidden();
        }
        $this->assertSame(0, PagoAlquiler::count());
        // Cocina ve su lista de facturas POS, sin columnas financieras de alquileres
        $this->actingAs($this->cocina())->get('/admin/alquiler/list')->assertOk()->assertDontSee('Cliente Evento');
    }

    public function test_rutas_de_alquiler_no_aceptan_facturas_pos(): void
    {
        $pos = $this->facturaPos(null, 'pagado');
        $this->actingAs($this->admin);
        $this->get("/admin/alquiler/{$pos->id}/edit")->assertNotFound();
        $this->get("/admin/alquiler?factura_id={$pos->id}")->assertNotFound();
        $this->get("/admin/alquiler/{$pos->id}/imprimir")->assertNotFound();
        $this->get("/admin/alquiler/{$pos->id}/pdf")->assertNotFound();
        $this->postJson("/admin/alquiler/{$pos->id}/pagos", ['pagos' => [['metodo' => 'efectivo', 'valor' => 1]]], ['Idempotency-Key' => $this->claveUnica()])->assertNotFound();
        $this->postJson('/admin/alquiler/update', ['invoice' => ['factura_id' => $pos->id, 'revision' => 0, 'observaciones' => 'x']])->assertNotFound();
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/alquiler/{$pos->id}")->assertNotFound();
        $this->getJson("/api/alquiler/{$pos->id}/pdf")->assertNotFound();
        $this->putJson("/api/alquiler/{$pos->id}", ['invoice' => ['observaciones' => 'x', 'revision' => 0]])->assertNotFound();
        $this->postJson("/api/alquiler/{$pos->id}/pagos", ['pagos' => [['metodo' => 'efectivo', 'valor' => 1]]], ['Idempotency-Key' => $this->claveUnica()])->assertNotFound();
        $this->assertSame(0, PagoAlquiler::count());
        $this->assertNull($pos->fresh()->observaciones);
    }

    // ---- Documentos ----------------------------------------------------------------

    public function test_pdf_valido_sin_vite_y_con_los_datos_guardados(): void
    {
        $id = $this->crear(['idempotency_key' => $this->claveUnica(), 'anticipo' => ['metodo' => 'efectivo', 'valor' => 150000, 'referencia' => 'Recibo 1'],
            'observaciones' => 'Evento de grado'])->json('factura_id');
        $factura = Factura::findOrFail($id);
        $this->withVite(); // sin manifiesto de Vite: el PDF no debe depender de él

        $capturados = [];
        View::composer('alquiler.print', function ($vista) use (&$capturados) {
            $capturados[] = $vista->getData();
        });

        $pdf = $this->actingAs($this->admin)->get("/admin/alquiler/{$id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString('alquiler-'.$factura->numero_orden.'.pdf', $pdf->headers->get('content-disposition'));
        $html = $this->get("/admin/alquiler/{$id}/imprimir")->assertOk();

        $this->assertCount(2, $capturados);
        [$docPdf, $docHtml] = [$capturados[0]['doc'], $capturados[1]['doc']];
        $this->assertSame('pdf', $capturados[0]['modo']);
        $this->assertEquals(collect($docPdf)->except('cuenta')->all(), collect($docHtml)->except('cuenta')->all(), 'Pantalla de impresión y PDF con los mismos datos');

        // Coincidencia con la base de datos
        $this->assertSame($factura->numero_orden, $docPdf['numero']);
        $this->assertSame('24/12/2026', $docPdf['fecha']);
        $this->assertSame('Cliente Evento', $docPdf['cliente']['nombre']);
        $this->assertSame([['n' => 1, 'descripcion' => 'Alquiler salón', 'cantidad' => '1', 'precio' => '$420.000', 'subtotal' => '$420.000'],
            ['n' => 2, 'descripcion' => 'Vino', 'cantidad' => '2', 'precio' => '$40.000', 'subtotal' => '$80.000']], $docPdf['lineas']);
        $this->assertSame(['$500.000', '$150.000', '$350.000'], [$docPdf['total'], $docPdf['pagado'], $docPdf['saldo']]);
        $this->assertSame('Parcialmente pagado', $docPdf['estado_etiqueta']);
        $this->assertStringContainsString('no acredita el pago total', $docPdf['leyenda']);
        $this->assertSame('Recibo 1', $docPdf['pagos'][0]['referencia']);
        $this->assertSame('Evento de grado', $docPdf['observaciones']);
        $this->assertStringStartsWith('data:image/png;base64,', \App\Support\Alquiler\DocumentoAlquiler::logoDataUri());

        $html->assertSee('PARCIALMENTE PAGADO')->assertSee('$350.000')->assertSee('Recibo 1')->assertDontSee('/build/', false)->assertDontSee('@vite', false);

        // Pendiente: nunca se rotula como comprobante de pago
        $pendiente = $this->crear()->json('factura_id');
        $this->get("/admin/alquiler/{$pendiente}/imprimir")->assertSee('PENDIENTE DE PAGO')->assertSee('no es comprobante de pago');
    }

    public function test_formulario_y_lista_muestran_estado_total_pagado_y_saldo(): void
    {
        $id = $this->crear(['idempotency_key' => $this->claveUnica(), 'anticipo' => ['metodo' => 'efectivo', 'valor' => 150000]])->json('factura_id');
        $this->actingAs($this->admin)->get("/admin/alquiler/{$id}/edit")->assertOk()
            ->assertSee('Parcialmente pagado')->assertSee('$500.000')->assertSee('$150.000')->assertSee('$350.000')
            ->assertSee('Historial de pagos')->assertSee('Registrar abono')->assertSee(route('admin.alquiler.pdf', $id), false)
            ->assertSee('name="item_id_1"', false);
        $this->get('/admin/alquiler')->assertOk()->assertSee('Anticipo (opcional)');
        $this->get('/admin/alquiler/list')->assertOk()->assertSee('Pagado')->assertSee('Saldo')->assertSee('$350.000');
    }

    // ---- Reportes --------------------------------------------------------------------

    public function test_reporte_distingue_registrado_recibido_saldo_e_historicos_por_fecha_real(): void
    {
        Carbon::setTestNow('2026-12-10 10:00:00');
        $a = $this->crear(['idempotency_key' => $this->claveUnica(), 'anticipo' => ['metodo' => 'efectivo', 'valor' => 150000]])->json('factura_id');
        $this->historico('pagada', null)->forceFill(['created_at' => now()])->save();
        Carbon::setTestNow('2026-12-15 11:00:00');
        $this->pagar($a, [['metodo' => 'qr', 'valor' => 100000]])->assertCreated();

        $dia10 = $this->get('/admin/reportes?fecha=2026-12-10')->assertOk();
        $dia10->assertViewHas('alquileres', fn ($r) => $r['registrados']['cantidad'] === 2 && $r['registrados']['total'] === 50000000 + 24000000
            && $r['recibido']['total'] === 15000000 && $r['saldo_pendiente']['total'] === 25000000 && $r['historicos']['cantidad'] === 1);
        $this->get('/admin/reportes?fecha=2026-12-15')->assertViewHas('alquileres', fn ($r) => $r['registrados']['cantidad'] === 0
            && $r['recibido']['total'] === 10000000 && $r['recibido']['cantidad'] === 1);
        // Rango completo: anticipo y abono sumados una sola vez; nunca el total del alquiler pendiente
        $this->get('/admin/reportes?fecha_inicio=2026-12-01&fecha_fin=2026-12-31')
            ->assertViewHas('alquileres', fn ($r) => $r['recibido']['total'] === 25000000)
            ->assertViewHas('ventasTotales', 0)
            ->assertSee('Dinero recibido');
    }
}
