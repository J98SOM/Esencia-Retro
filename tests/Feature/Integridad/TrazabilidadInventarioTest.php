<?php

namespace Tests\Feature\Integridad;

use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04.1 - puntos 1 y 2: devoluciones solo desde el libro de movimientos
 * (operaciones nuevas sin descuento frente a unidades históricas sin
 * trazabilidad) y ajustes manuales de inventario registrados.
 */
class TrazabilidadInventarioTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    private function turno(): void
    {
        $this->actingAs($this->admin())->post('/admin/caja/apertura', ['trabajador' => 'T', 'monto_inicial' => 0]);
    }

    private function agregar(Mesa $mesa, array $productos, array $componentes = [])
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => $productos, 'petaco_components' => $componentes]);
    }

    private function borrar(Mesa $mesa, int $itemId)
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$itemId}");
    }

    private function cambiar(Mesa $mesa, int $itemId, int $cantidad)
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$itemId}/update", ['cantidad' => $cantidad]);
    }

    private function insumo(?Producto $p, int $stock, int $factor, string $nombre = 'Insumo'): Inventario
    {
        return Inventario::create(['producto_id' => $p?->id, 'nombre' => $nombre, 'stock_inicial' => $stock, 'stock_minimo' => 0,
            'unidad_medida' => 'und', 'descuento_inventario' => $factor]);
    }

    private function stock(Inventario $i): int
    {
        return (int) $i->fresh()->stock_inicial;
    }

    /** Pedido anterior al libro de movimientos (filas insertadas sin observers). */
    private function itemHistorico(Mesa $mesa, Producto $p, int $cantidad): int
    {
        $f = Factura::create(['tipo' => 'pos', 'numero_orden' => '0090', 'fecha' => now(), 'mesa_id' => $mesa->id, 'estatus' => 'pendiente',
            'monto_total' => $cantidad * (float) $p->precio, 'cambio' => 0]);

        return DB::table('productosxfactura')->insertGetId(['factura_id' => $f->id, 'producto_id' => $p->id, 'cantidad' => $cantidad,
            'cantidad_sin_trazabilidad' => $cantidad, 'precio_unitario' => $p->precio, 'descripcion' => $p->nombre, 'created_at' => now(), 'updated_at' => now()]);
    }

    // ---- 1. Devoluciones ----------------------------------------------------

    public function test_venta_sin_insumo_y_vinculo_posterior_no_crea_stock(): void
    {
        // R1a: antes quedaban 13 (se "devolvían" 3 que nunca se descontaron)
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Hamburguesa', 'precio' => 10000, 'categoria' => 'comida']);
        $this->agregar($mesa, [$p->id => 3])->assertOk();
        $pan = $this->insumo($p, 10, 1, 'Pan');

        $this->borrar($mesa, ProductoXFactura::where('producto_id', $p->id)->value('id'))->assertOk();

        $this->assertSame(10, $this->stock($pan));
        $this->assertSame(0, DB::table('movimientos_inventario')->where('tipo', 'devolucion')->count());
        $this->assertSame(0, DB::table('conciliaciones_inventario')->count(), 'Una operación nueva sin descuento no requiere conciliación');
    }

    public function test_factor_cero_que_cambia_no_devuelve(): void
    {
        // R1b: antes quedaban 62
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Coctel', 'precio' => 15000, 'categoria' => 'bebidas']);
        $ron = $this->insumo($p, 50, 0, 'Ron');
        $this->agregar($mesa, [$p->id => 4])->assertOk();
        $ron->update(['descuento_inventario' => 3]);

        $this->borrar($mesa, ProductoXFactura::where('producto_id', $p->id)->value('id'))->assertOk();

        $this->assertSame(50, $this->stock($ron));
    }

    public function test_cambios_sucesivos_de_factor_e_insumo_devuelven_exactamente_lo_descontado(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Ron doble', 'precio' => 20000, 'categoria' => 'bebidas']);
        $a = $this->insumo($p, 100, 2, 'Ron A');
        $this->agregar($mesa, [$p->id => 2])->assertOk();                 // A: -4
        $a->update(['descuento_inventario' => 5]);
        $this->agregar($mesa, [$p->id => 1])->assertOk();                 // A: -5 (acumulado en el ítem)
        $a->update(['producto_id' => null]);
        $b = $this->insumo($p, 40, 1, 'Ron B');
        $this->agregar($mesa, [$p->id => 1])->assertOk();                 // B: -1
        $this->assertSame(91, $this->stock($a));
        $this->assertSame(39, $this->stock($b));
        $itemId = ProductoXFactura::where('producto_id', $p->id)->value('id');

        // Retirar 2 de 4 por lotes (etapa 05.1, último en entrar, primero en salir):
        // el lote más reciente (1 ud. que solo descontó B: 1) y el anterior (1 ud. con
        // factor 5 en A: 5). Antes se devolvía una proporción (A 4.5 -> 4, B 0.5 -> 0).
        $this->cambiar($mesa, $itemId, 2)->assertOk();
        $this->assertSame(96, $this->stock($a));
        $this->assertSame(40, $this->stock($b));

        // Retirar el resto: todo lo que queda descontado, nada más
        $this->borrar($mesa, $itemId)->assertOk();
        $this->assertSame(100, $this->stock($a));
        $this->assertSame(40, $this->stock($b));
        $this->assertSame(0, (int) DB::table('movimientos_inventario')->where('productosxfactura_id', $itemId)->sum('cantidad'));
    }

    public function test_pedido_historico_no_devuelve_y_registra_conciliacion(): void
    {
        // R1c: antes se devolvían 2 x factor vigente (5) = 10 sin justificación
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Aguardiente', 'precio' => 9000, 'categoria' => 'bebidas']);
        $licor = $this->insumo($p, 100, 5, 'Aguardiente ml');
        $itemId = $this->itemHistorico($mesa, $p, 2);

        $this->borrar($mesa, $itemId)->assertOk();

        $this->assertSame(100, $this->stock($licor));
        $conciliacion = DB::table('conciliaciones_inventario')->first();
        $this->assertNotNull($conciliacion);
        $this->assertSame('2.00', (string) $conciliacion->cantidad);
        $this->assertSame('pendiente', $conciliacion->estado);
        $this->assertSame($p->id, (int) $conciliacion->producto_id);
    }

    public function test_pedido_historico_ampliado_devuelve_solo_lo_trazado(): void
    {
        // R1d: 2 históricas + 3 nuevas. Retirar consume primero las históricas.
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $inv = $this->insumo($p, 100, 1, 'Botella');
        $itemId = $this->itemHistorico($mesa, $p, 2);
        $this->agregar($mesa, [$p->id => 3])->assertOk();
        $this->assertSame(97, $this->stock($inv));
        $this->assertSame('5.00', (string) ProductoXFactura::find($itemId)->cantidad);

        // 5 -> 4: retira 1 histórica: sin devolución, conciliación de 1
        $this->cambiar($mesa, $itemId, 4)->assertOk();
        $this->assertSame(97, $this->stock($inv));
        $this->assertSame('1.00', (string) DB::table('productosxfactura')->where('id', $itemId)->value('cantidad_sin_trazabilidad'));

        // Eliminar: 1 histórica (conciliación) + 3 trazadas (devueltas)
        $this->borrar($mesa, $itemId)->assertOk();
        $this->assertSame(100, $this->stock($inv));
        $this->assertSame(['1.00', '1.00'], DB::table('conciliaciones_inventario')->orderBy('id')->pluck('cantidad')->map(fn ($c) => (string) $c)->all());
    }

    public function test_bebidas_de_petaco_sin_insumo_y_vinculo_posterior_no_crean_stock(): void
    {
        // R1e: antes quedaban 16
        $this->turno();
        $mesa = $this->mesaNormal();
        $petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'petaco']);
        $gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 3000, 'categoria' => 'bebidas']);
        $this->agregar($mesa, [$petaco->id => 2], [$petaco->id => [['producto_id' => $gaseosa->id, 'cantidad' => 3]]])->assertOk();
        $lata = $this->insumo($gaseosa, 10, 1, 'Lata');

        $this->borrar($mesa, ProductoXFactura::where('producto_id', $petaco->id)->value('id'))->assertOk();

        $this->assertSame(10, $this->stock($lata));
    }

    public function test_petaco_historico_con_petacos_agregados_y_retirados(): void
    {
        $this->turno();
        $mesa = $this->mesaNormal();
        $petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 50000, 'categoria' => 'petaco']);
        $gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 3000, 'categoria' => 'bebidas']);
        $lata = $this->insumo($gaseosa, 50, 1, 'Lata');
        // Petaco histórico: 1 petaco con 2 gaseosas, anterior al libro
        $itemId = $this->itemHistorico($mesa, $petaco, 1);
        DB::table('petaco_productos')->insert(['productosxfactura_id' => $itemId, 'producto_id' => $gaseosa->id, 'cantidad' => 2,
            'cantidad_sin_trazabilidad' => 2, 'created_at' => now(), 'updated_at' => now()]);

        // 1 -> 3 petacos: descuenta 4 gaseosas (trazadas)
        $this->cambiar($mesa, $itemId, 3)->assertOk();
        $this->assertSame(46, $this->stock($lata));
        // 3 -> 2: retira 2 gaseosas, primero las históricas: sin devolución, conciliación
        $this->cambiar($mesa, $itemId, 2)->assertOk();
        $this->assertSame(46, $this->stock($lata));
        // Eliminar: devuelve las 4 trazadas
        $this->borrar($mesa, $itemId)->assertOk();
        $this->assertSame(50, $this->stock($lata));
        $this->assertSame(0, PetacoProducto::count());
        $this->assertSame(1, DB::table('conciliaciones_inventario')->count());
    }

    public function test_migracion_marca_historicos_y_registra_saldo_inicial(): void
    {
        // La migración (ya aplicada) dejó un saldo inicial por insumo y stock = suma del libro
        $p = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->actingAs($this->admin())->post('/admin/inventario', ['nombre' => 'Botella', 'producto_id' => $p->id, 'stock_inicial' => 24,
            'stock_minimo' => 2, 'unidad_medida' => 'und', 'descuento_inventario' => 1])->assertRedirect();
        $inv = Inventario::where('nombre', 'Botella')->firstOrFail();
        $mov = DB::table('movimientos_inventario')->where('inventario_id', $inv->id)->first();
        $this->assertSame('stock_inicial', $mov->tipo);
        $this->assertSame(24, (int) $mov->cantidad);
        $this->assertSame(0, (int) $mov->stock_anterior);
        $this->assertSame(24, (int) $mov->stock_resultante);

        Artisan::call('auditoria:integridad');
        $this->assertMatchesRegularExpression('/Insumos cuyo stock no coincide con su libro de movimientos\s*\|\s*0/', Artisan::output());
    }

    // ---- 2. Ajustes manuales -------------------------------------------------

    public function test_formulario_antiguo_no_sobrescribe_una_venta(): void
    {
        // R2a: antes el stock volvía a 10 y la venta se perdía
        $this->turno();
        $mesa = $this->mesaNormal();
        $p = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $inv = $this->insumo($p, 10, 1, 'Botella');
        $this->agregar($mesa, [$p->id => 3])->assertOk();

        // Formulario antiguo con stock_inicial=10 (sin stock_esperado): 409 sin cambios
        $this->withHeaders(['X-Requested-With' => ''])->post("/admin/inventario/{$inv->id}", ['nombre' => 'Botella', 'producto_id' => $p->id, 'stock_inicial' => 10,
            'stock_minimo' => 2, 'unidad_medida' => 'und', 'descuento_inventario' => 1])->assertSessionHas('error');
        $this->assertSame(7, $this->stock($inv));
        $this->assertSame(0, (int) $inv->fresh()->stock_minimo);

        // Formulario actual (sin campo de stock): cambia lo demás y conserva la venta
        $this->post("/admin/inventario/{$inv->id}", ['nombre' => 'Botella', 'producto_id' => $p->id, 'stock_minimo' => 2,
            'unidad_medida' => 'und', 'descuento_inventario' => 1])->assertSessionHas('success');
        $this->assertSame(7, $this->stock($inv));
        $this->assertSame(2, (int) $inv->fresh()->stock_minimo);
    }

    public function test_ajustes_web_registran_motivo_usuario_y_saldos(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);
        $inv = $this->insumo(null, 10, 1, 'Limones');

        $this->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'entrada', 'cantidad' => 15, 'motivo' => 'Compra proveedor 123'])->assertSessionHas('success');
        $this->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'salida', 'cantidad' => 4, 'motivo' => 'Merma'])->assertSessionHas('success');
        $this->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'correccion', 'cantidad' => 20, 'stock_esperado' => 21, 'motivo' => 'Conteo físico'])->assertSessionHas('success');
        $this->assertSame(20, $this->stock($inv));

        $movs = DB::table('movimientos_inventario')->where('inventario_id', $inv->id)->orderBy('id')->get();
        $this->assertSame(['entrada', 'salida', 'correccion'], $movs->pluck('tipo')->all());
        $this->assertSame([15, -4, -1], $movs->pluck('cantidad')->map(fn ($c) => (int) $c)->all());
        $this->assertSame([10, 25, 21], $movs->pluck('stock_anterior')->map(fn ($c) => (int) $c)->all());
        $this->assertSame([25, 21, 20], $movs->pluck('stock_resultante')->map(fn ($c) => (int) $c)->all());
        $this->assertSame(['Compra proveedor 123', 'Merma', 'Conteo físico'], $movs->pluck('detalle')->all());
        $this->assertSame([$admin->id], $movs->pluck('user_id')->unique()->values()->all());

        $this->get("/admin/inventario/{$inv->id}/movimientos")->assertOk()->assertSee('Compra proveedor 123')->assertSee('Corrección por conteo');
    }

    public function test_ajustes_rechazan_negativos_stock_cambiado_y_sin_motivo(): void
    {
        $this->actingAs($this->admin());
        $inv = $this->insumo(null, 5, 1, 'Limones');

        $this->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'salida', 'cantidad' => 6, 'motivo' => 'Merma'])->assertSessionHas('error');
        $this->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'entrada', 'cantidad' => -3, 'motivo' => 'Compra'])->assertSessionHasErrors('cantidad');
        $this->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'entrada', 'cantidad' => 3])->assertSessionHasErrors('motivo');
        // Corrección con un stock que ya no es el actual (venta intermedia): rechazada
        $this->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'correccion', 'cantidad' => 9, 'stock_esperado' => 8, 'motivo' => 'Conteo'])->assertSessionHas('error');
        $this->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'correccion', 'cantidad' => 9, 'motivo' => 'Conteo'])->assertSessionHasErrors('stock_esperado');
        $this->post('/admin/inventario', ['nombre' => 'Malo', 'stock_inicial' => -1, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 0])->assertSessionHasErrors('stock_inicial');

        $this->assertSame(5, $this->stock($inv));
        $this->assertSame(0, DB::table('movimientos_inventario')->where('inventario_id', $inv->id)->count());
    }

    public function test_api_alta_registra_stock_inicial_y_cambios_solo_con_ajuste(): void
    {
        // R2b: antes la API fijaba 5 sin motivo ni movimiento
        Sanctum::actingAs($this->admin());
        $p = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $id = $this->postJson('/api/inventarios', ['nombre' => 'Botella', 'producto_id' => $p->id, 'stock_inicial' => 40, 'stock_minimo' => 1, 'descuento_inventario' => 1])
            ->assertCreated()->json('id');
        $this->assertSame(1, DB::table('movimientos_inventario')->where('inventario_id', $id)->where('tipo', 'stock_inicial')->count());

        $this->putJson("/api/inventarios/{$id}", ['nombre' => 'Botella', 'stock_inicial' => 5, 'stock_minimo' => 1])->assertStatus(409);
        $this->assertSame(40, (int) Inventario::find($id)->stock_inicial);

        // Corrección explícita con el stock esperado y motivo
        $this->putJson("/api/inventarios/{$id}", ['nombre' => 'Botella', 'stock_inicial' => 38, 'stock_esperado' => 40, 'motivo' => 'Conteo', 'stock_minimo' => 1])->assertOk();
        $this->postJson("/api/inventarios/{$id}/ajustes", ['tipo' => 'entrada', 'cantidad' => 12, 'motivo' => 'Compra'])->assertCreated()
            ->assertJson(['anterior' => 38, 'cantidad' => 12, 'resultante' => 50]);
        $this->assertSame(50, (int) Inventario::find($id)->stock_inicial);
        $this->assertSame(['entrada', 'correccion', 'stock_inicial'], $this->getJson("/api/inventarios/{$id}/movimientos")->assertOk()->collect()->pluck('tipo')->all());
    }

    public function test_ajustes_requieren_permiso_de_inventario(): void
    {
        $inv = $this->insumo(null, 5, 1, 'Limones');
        $this->actingAs($this->cocina());
        $this->assertDenegadoWeb($this->post("/admin/inventario/{$inv->id}/ajuste", ['tipo' => 'entrada', 'cantidad' => 3, 'motivo' => 'Compra']));
        Sanctum::actingAs($this->mesero());
        $this->postJson("/api/inventarios/{$inv->id}/ajustes", ['tipo' => 'entrada', 'cantidad' => 3, 'motivo' => 'Compra'])->assertForbidden();
        $this->assertSame(5, $this->stock($inv));
    }

    public function test_comando_de_conciliaciones_lista_y_resuelve(): void
    {
        $admin = $this->admin();
        DB::table('conciliaciones_inventario')->insert(['producto_id' => null, 'cantidad' => 2, 'motivo' => 'Ítem retirado', 'estado' => 'pendiente', 'created_at' => now(), 'updated_at' => now()]);
        $id = (int) DB::table('conciliaciones_inventario')->value('id');

        $this->artisan('inventario:conciliaciones')->expectsOutputToContain('Ítem retirado')->assertSuccessful();
        $this->artisan('inventario:conciliaciones', ['--resolver' => $id, '--usuario' => $this->cocina()->email, '--nota' => 'x'])->assertFailed();
        $this->artisan('inventario:conciliaciones', ['--resolver' => $id, '--usuario' => $admin->email, '--nota' => 'Conteo coincide'])->assertSuccessful();
        $this->assertSame('resuelta', DB::table('conciliaciones_inventario')->where('id', $id)->value('estado'));
        $this->artisan('inventario:conciliaciones', ['--resolver' => $id, '--usuario' => $admin->email, '--nota' => 'otra vez'])->assertFailed();
    }
}
