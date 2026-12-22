<?php

namespace Tests\Concurrencia;

use App\Models\AperturaCaja;
use App\Models\EstatusXFactura;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04.1 con concurrencia REAL (procesos PHP y conexiones MySQL
 * independientes): ventas frente a ajustes manuales, archivado frente a ventas,
 * cierres con identidad de turno y cocina frente a cobro.
 */
class ConcurrenciaEtapa041Test extends TestCase
{
    use ConUsuariosPorRol, ConcurrenciaReal;

    private Producto $cerveza;

    private Inventario $botellas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->botellas = Inventario::create(['producto_id' => $this->cerveza->id, 'nombre' => 'Botella cerveza',
            'stock_inicial' => 100, 'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        // Saldo inicial en el libro (como lo deja el alta o la migración)
        DB::table('movimientos_inventario')->insert(['inventario_id' => $this->botellas->id, 'producto_id' => $this->cerveza->id, 'cantidad' => 100,
            'tipo' => 'stock_inicial', 'stock_anterior' => 0, 'stock_resultante' => 100, 'motivo' => 'Stock inicial del insumo', 'created_at' => now()]);
    }

    private function venta(int $usuarioId, int $productoId = 0): array
    {
        $mesa = Mesa::create(['nombre' => 'Mesa '.uniqid(), 'capacidad' => 2]);

        return ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/add", 'usuario_id' => $usuarioId,
            'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'], 'datos' => ['producto_id' => $productoId ?: $this->cerveza->id, 'cantidad' => 1]];
    }

    private function ajuste(int $usuarioId, array $datos): array
    {
        return ['metodo' => 'POST', 'uri' => "/admin/inventario/{$this->botellas->id}/ajuste", 'usuario_id' => $usuarioId, 'datos' => $datos];
    }

    /** El libro de movimientos es una cadena consistente y su suma es el stock. */
    private function assertLibroConsistente(Inventario $insumo): void
    {
        $movs = DB::table('movimientos_inventario')->where('inventario_id', $insumo->id)->orderBy('id')->get();
        $this->assertSame((int) $insumo->fresh()->stock_inicial, (int) $movs->sum('cantidad'), 'stock = suma del libro');
        $anterior = null;
        foreach ($movs as $m) {
            if ($anterior !== null) {
                $this->assertSame($anterior, (int) $m->stock_anterior, "Movimiento #{$m->id}: el stock anterior debe ser el resultante del previo");
            }
            $this->assertSame((int) $m->stock_anterior + (int) $m->cantidad, (int) $m->stock_resultante, "Movimiento #{$m->id}");
            $anterior = (int) $m->stock_resultante;
        }
    }

    public function test_ventas_y_ajustes_manuales_simultaneos_no_pierden_movimientos(): void
    {
        $this->abrirCaja();
        $admin = $this->admin();
        $peticiones = [];
        for ($i = 0; $i < 6; $i++) {
            $peticiones[] = $this->venta($admin->id);
        }
        for ($i = 0; $i < 4; $i++) {
            $peticiones[] = $this->ajuste($admin->id, ['tipo' => 'entrada', 'cantidad' => 5, 'motivo' => "Compra {$i}"]);
        }
        for ($i = 0; $i < 2; $i++) {
            $peticiones[] = $this->ajuste($admin->id, ['tipo' => 'salida', 'cantidad' => 3, 'motivo' => "Merma {$i}"]);
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame(array_fill(0, 6, 200), array_map(fn ($r) => $r['status'], array_slice($resultados, 0, 6)), json_encode($resultados));
        $this->assertSame(array_fill(0, 6, 302), array_map(fn ($r) => $r['status'], array_slice($resultados, 6)), json_encode($resultados));
        $this->assertSame(100 - 6 + 20 - 6, (int) $this->botellas->fresh()->stock_inicial);
        $this->assertLibroConsistente($this->botellas);
    }

    public function test_correccion_por_conteo_simultanea_a_ventas_no_sobrescribe(): void
    {
        $this->abrirCaja();
        $admin = $this->admin();
        $peticiones = [];
        for ($i = 0; $i < 5; $i++) {
            $peticiones[] = $this->venta($admin->id);
        }
        // El administrador contó 100 en la pantalla y corrige a 90
        $peticiones[] = $this->ajuste($admin->id, ['tipo' => 'correccion', 'cantidad' => 90, 'stock_esperado' => 100, 'motivo' => 'Conteo físico']);
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame(array_fill(0, 5, 200), array_map(fn ($r) => $r['status'], array_slice($resultados, 0, 5)), json_encode($resultados));
        $correccion = DB::table('movimientos_inventario')->where('tipo', 'correccion')->first();
        if ($resultados[5]['status'] === 302) {
            // Se aplicó antes de cualquier venta: partió de 100 y las 5 ventas se descontaron después
            $this->assertSame(100, (int) $correccion->stock_anterior);
            $this->assertSame(85, (int) $this->botellas->fresh()->stock_inicial);
        } else {
            // Llegó después de alguna venta: rechazada sin sobrescribir
            $this->assertSame(409, $resultados[5]['status'], json_encode($resultados[5]));
            $this->assertNull($correccion);
            $this->assertSame(95, (int) $this->botellas->fresh()->stock_inicial);
        }
        $this->assertLibroConsistente($this->botellas);
    }

    public function test_archivar_producto_simultaneo_a_ventas(): void
    {
        $this->abrirCaja();
        $admin = $this->admin();
        // Historial previo para que se archive (no se elimine)
        $this->actingAs($admin);
        $peticiones = [];
        for ($i = 0; $i < 6; $i++) {
            $peticiones[] = $this->venta($admin->id);
        }
        $peticiones[] = ['metodo' => 'POST', 'uri' => "/admin/productos/{$this->cerveza->id}/delete", 'usuario_id' => $admin->id, 'datos' => []];
        $resultados = $this->enParalelo($peticiones);

        $estados = array_map(fn ($r) => $r['status'], array_slice($resultados, 0, 6));
        foreach ($estados as $estado) {
            $this->assertContains($estado, [200, 409, 422], json_encode($resultados));
        }
        $this->assertSame(302, $resultados[6]['status'], json_encode($resultados[6]));
        $vendidas = count(array_filter($estados, fn ($e) => $e === 200));
        $this->assertSame($vendidas, (int) ProductoXFactura::where('producto_id', $this->cerveza->id)->sum('cantidad'));
        $this->assertSame(100 - $vendidas, (int) $this->botellas->fresh()->stock_inicial);
        $producto = Producto::find($this->cerveza->id);
        $this->assertNotNull($producto, 'Con ventas registradas el producto se archiva, no se elimina');
        if ($vendidas > 0) {
            $this->assertNotNull($producto->archivado_at);
        }
        $this->assertLibroConsistente($this->botellas);
    }

    public function test_cierres_simultaneos_con_identidad_de_turno(): void
    {
        $admin = $this->admin();
        $turnoA = $this->abrirCaja();
        // Turno A ya cerrado y turno B abierto: formularios antiguos de A llegan a la vez que ventas
        DB::table('aperturas_caja')->where('id', $turnoA->id)->update(['estado' => 'cerrada', 'fecha_cierre' => now(), 'monto_final' => 0]);
        $turnoB = AperturaCaja::create(['trabajador' => 'B', 'last_factura_id' => 0, 'monto_inicial' => 50000, 'fecha_apertura' => now(), 'estado' => 'abierta']);

        $peticiones = [];
        for ($i = 0; $i < 4; $i++) {
            $peticiones[] = ['metodo' => 'POST', 'uri' => '/admin/caja/cierre', 'usuario_id' => $admin->id, 'datos' => ['monto_final' => 0, 'turno_id' => $turnoA->id]];
        }
        for ($i = 0; $i < 3; $i++) {
            $peticiones[] = $this->venta($admin->id);
        }
        $resultados = $this->enParalelo($peticiones);

        // El cierre web responde con redirección y mensaje (éxito o error)
        foreach (array_slice($resultados, 0, 4) as $r) {
            $this->assertNull($r['sesion']['success'] ?? null);
            $this->assertStringContainsString("turno #{$turnoA->id} ya fue cerrado", (string) ($r['sesion']['error'] ?? ''));
        }
        $this->assertSame(array_fill(0, 3, 200), array_map(fn ($r) => $r['status'], array_slice($resultados, 4)), json_encode($resultados));
        $this->assertSame('abierta', $turnoB->fresh()->estado);
        $this->assertNull($turnoB->fresh()->monto_final);

        // Cierres simultáneos del turno correcto: exactamente uno lo cierra
        $resultados = $this->enParalelo(array_fill(0, 4, ['metodo' => 'POST', 'uri' => '/admin/caja/cierre', 'usuario_id' => $admin->id,
            'datos' => ['monto_final' => 50000, 'turno_id' => $turnoB->id]]));
        $exitos = array_filter($resultados, fn ($r) => ! empty($r['sesion']['success']));
        $errores = array_filter($resultados, fn ($r) => ! empty($r['sesion']['error']));
        $this->assertCount(1, $exitos, json_encode(array_column($resultados, 'sesion')));
        $this->assertCount(3, $errores);
        $this->assertSame('cerrada', $turnoB->fresh()->estado);
        $this->assertSame(0, AperturaCaja::where('estado', 'abierta')->count());
    }

    public function test_actualizacion_tardia_de_cocina_no_modifica_factura_cobrada(): void
    {
        // R7: antes la cocina escribía "entregado" sobre la factura ya cobrada (HTTP 302)
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $f = Factura::create(['tipo' => 'pos', 'numero_orden' => '0001', 'fecha' => now(), 'mesa_id' => $mesa->id, 'estatus' => 'pendiente', 'monto_total' => 8000, 'cambio' => 0]);
        $item = ProductoXFactura::create(['factura_id' => $f->id, 'producto_id' => $this->cerveza->id, 'cantidad' => 1, 'precio_unitario' => 8000, 'descripcion' => 'Cerveza']);
        $tracking = EstatusXFactura::create(['productosxfactura_id' => $item->id, 'estatus' => 'en preparacion']);

        $base = (string) config('database.connections.mysql.database');
        $archivo = tempnam(sys_get_temp_dir(), 'conc');
        file_put_contents($archivo, json_encode(['metodo' => 'POST', 'uri' => "/admin/cocina/item/{$item->id}/status", 'usuario_id' => $this->cocina()->id,
            'datos' => ['estatus' => 'pendiente'], 'base' => $base, 'inicio' => microtime(true) + 2.5]));
        $proceso = proc_open([PHP_BINARY, __DIR__.'/worker.php', $archivo], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias, base_path());
        if (! is_resource($proceso)) {
            throw new RuntimeException('No se pudo iniciar el worker.');
        }

        // Cobro en curso: bloquea la factura (y el estado del ítem) hasta confirmar
        DB::beginTransaction();
        DB::table('facturas')->where('id', $f->id)->lockForUpdate()->first();
        DB::table('estatusxfactura')->where('id', $tracking->id)->lockForUpdate()->first();
        $limite = microtime(true) + 40;
        $esperando = 0;
        while (microtime(true) < $limite && ($esperando = (int) DB::selectOne("SELECT COUNT(*) AS n FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->n) === 0) {
            usleep(100000);
        }
        DB::table('facturas')->where('id', $f->id)->update(['estatus' => 'pagado', 'pagada_at' => now()]);
        DB::table('estatusxfactura')->where('id', $tracking->id)->update(['estatus' => 'entregado']);
        DB::commit();

        $salida = json_decode((string) stream_get_contents($tuberias[1]), true);
        $errores = stream_get_contents($tuberias[2]);
        fclose($tuberias[1]);
        fclose($tuberias[2]);
        proc_close($proceso);
        @unlink($archivo);

        $this->assertSame(1, $esperando, 'La cocina debe esperar el bloqueo de la factura en cobro');
        $this->assertSame(409, $salida['status'] ?? null, json_encode($salida).' '.$errores);
        $this->assertSame('entregado', $tracking->fresh()->estatus);
    }
}
