<?php

namespace Tests\Concurrencia;

use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Inventario\Existencias;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Cierre de la etapa 05.3: interbloqueo 1213 al asignar consecutivos.
 *
 * ConcurrenciaEtapa041Test::test_archivar_producto_simultaneo_a_ventas terminó
 * de forma intermitente con 500 (SQLSTATE 40001, 1213) en
 * `insert ignore into secuencias_factura`. Esa rama solo se ejecuta cuando falta
 * la fila del tipo: la migración la crea, pero el truncado de las pruebas de
 * concurrencia la borraba. Con la fila ausente, varios INSERT IGNORE simultáneos
 * sobre la misma clave toman bloqueos compartidos y luego piden el exclusivo del
 * UPDATE: interbloqueo seguro entre ellos, y los reintentos inmediatos de la
 * transacción podían repetirlo hasta agotarse.
 *
 * Estas pruebas reproducen ese caso (fila ausente) y el normal (fila sembrada).
 */
class ConcurrenciaConsecutivosTest extends TestCase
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
            'stock_inicial' => 100, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        Existencias::registrarAlta($this->botellas);
        $this->abrirCaja();
    }

    /** $n primeros pedidos simultáneos, cada uno en una mesa nueva. */
    private function primerosPedidos(int $n): array
    {
        $admin = $this->admin();
        $peticiones = [];
        for ($i = 1; $i <= $n; $i++) {
            $mesa = Mesa::create(['nombre' => "Mesa {$i}", 'capacidad' => 2, 'es_admin' => false]);
            $peticiones[] = ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/add", 'usuario_id' => $admin->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'], 'datos' => ['producto_id' => $this->cerveza->id, 'cantidad' => 1]];
        }

        return $this->enParalelo($peticiones);
    }

    private function detalle(array $resultados): string
    {
        return json_encode(array_map(fn ($r) => $r['status'].' '.mb_substr($r['cuerpo'], 0, 300), $resultados), JSON_UNESCAPED_UNICODE);
    }

    /** Ventas, movimientos e inventario cuadran: sin duplicados ni pérdidas. */
    private function assertSinDuplicados(int $ventas, array $numerosEsperados): void
    {
        $numeros = Factura::where('tipo', 'pos')->where('estatus', 'pendiente')->orderBy('numero_orden')->pluck('numero_orden')->all();
        $this->assertSame($numerosEsperados, $numeros, 'consecutivos únicos y sin huecos');
        $this->assertSame($ventas, ProductoXFactura::count(), 'un ítem por venta');
        $this->assertSame($ventas, (int) DB::table('movimientos_inventario')->where('inventario_id', $this->botellas->id)->where('cantidad', '<', 0)->count(), 'un descuento por venta');
        $this->assertSame(100 - $ventas, (int) $this->botellas->fresh()->stock_inicial);
        $this->assertSame((int) $this->botellas->fresh()->stock_inicial, (int) DB::table('movimientos_inventario')->where('inventario_id', $this->botellas->id)->sum('cantidad'));
    }

    public function test_el_truncado_conserva_las_filas_de_secuencia_de_la_migracion(): void
    {
        // Mismo estado que deja la migración en la aplicación real
        $this->assertSame(['evento', 'pos'], DB::table('secuencias_factura')->orderBy('tipo')->pluck('tipo')->all());
    }

    public function test_sin_fila_de_secuencia_los_pedidos_simultaneos_no_interbloquean(): void
    {
        // Caso raro en la aplicación (fila borrada o tipo nuevo): ocho transacciones
        // crean a la vez la fila del tipo. Antes: interbloqueo 1213 y error 500.
        DB::table('secuencias_factura')->delete();
        $resultados = $this->primerosPedidos(8);

        $this->assertSame(array_fill(0, 8, 200), $this->estados($resultados), $this->detalle($resultados));
        $this->assertSinDuplicados(8, ['0001', '0002', '0003', '0004', '0005', '0006', '0007', '0008']);
        $this->assertSame(8, (int) DB::table('secuencias_factura')->where('tipo', 'pos')->value('ultimo'));
    }

    public function test_sin_fila_de_secuencia_continua_despues_de_las_facturas_historicas(): void
    {
        // Facturas históricas sin fila de secuencia: se continúa después del mayor
        // número existente y las históricas nunca se renumeran.
        DB::table('secuencias_factura')->delete();
        $historica = Factura::create(['tipo' => 'pos', 'numero_orden' => '0040', 'fecha' => '2026-01-15', 'estatus' => 'pagado', 'monto_total' => 1000, 'cambio' => 0]);
        $resultados = $this->primerosPedidos(6);

        $this->assertSame(array_fill(0, 6, 200), $this->estados($resultados), $this->detalle($resultados));
        $this->assertSinDuplicados(6, ['0041', '0042', '0043', '0044', '0045', '0046']);
        $this->assertSame('0040', $historica->fresh()->numero_orden);
        $this->assertSame(46, (int) DB::table('secuencias_factura')->where('tipo', 'pos')->value('ultimo'));
    }

    public function test_sin_fila_de_secuencia_con_ventas_que_se_revierten_no_interbloquea(): void
    {
        // Mecanismo del fallo original: la transacción que creó la fila de secuencia
        // se revierte (allí, producto archivado; aquí, sin existencias), la fila
        // desaparece y las que esperaban compiten por crearla de nuevo.
        DB::table('secuencias_factura')->delete();
        $agua = Producto::create(['nombre' => 'Agua', 'precio' => 3000, 'categoria' => 'bebidas']);
        Inventario::create(['producto_id' => $agua->id, 'nombre' => 'Botella agua', 'stock_inicial' => 0, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $admin = $this->admin();
        $peticiones = [];
        for ($i = 1; $i <= 12; $i++) {
            $mesa = Mesa::create(['nombre' => "Mesa {$i}", 'capacidad' => 2, 'es_admin' => false]);
            $peticiones[] = ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/add", 'usuario_id' => $admin->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'], 'datos' => ['producto_id' => $i % 2 ? $agua->id : $this->cerveza->id, 'cantidad' => 1]];
        }
        $resultados = $this->enParalelo($peticiones);

        foreach ($resultados as $i => $r) {
            if ($i % 2 === 0) {
                $this->assertContains($r['status'], [409, 422], $this->detalle($resultados)); // sin existencias: se revierte
            } else {
                $this->assertSame(200, $r['status'], $this->detalle($resultados));
            }
        }
        // Los números de las ventas revertidas no se consumen
        $this->assertSinDuplicados(6, ['0001', '0002', '0003', '0004', '0005', '0006']);
        $this->assertSame(6, (int) DB::table('secuencias_factura')->where('tipo', 'pos')->value('ultimo'));
    }

    public function test_con_la_fila_sembrada_los_pedidos_simultaneos_son_consecutivos(): void
    {
        $resultados = $this->primerosPedidos(10);

        $this->assertSame(array_fill(0, 10, 200), $this->estados($resultados), $this->detalle($resultados));
        $this->assertSinDuplicados(10, array_map(fn ($n) => str_pad((string) $n, 4, '0', STR_PAD_LEFT), range(1, 10)));
    }
}
