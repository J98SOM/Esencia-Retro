<?php

namespace Tests\Concurrencia;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\Producto;
use App\Support\Caja\Arqueo;
use App\Support\Dinero;
use App\Support\Ventas\PedidoPos;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.2 - Caja POS con concurrencia REAL: venta directa desde la pantalla
 * de caja (sesión web), cobro simultáneo de una mesa desde caja y desde la
 * pantalla de cobro, cierre simultáneo y competencia por inventario.
 */
class ConcurrenciaCajaPosTest extends TestCase
{
    use ConUsuariosPorRol, ConcurrenciaReal;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->producto = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
    }

    private function ventaWeb(int $usuarioId, string $clave, int $turnoId, array $extra = []): array
    {
        return [
            'metodo' => 'POST', 'uri' => '/admin/caja/ventas', 'usuario_id' => $usuarioId, 'json' => true,
            'cabeceras' => ['Idempotency-Key' => $clave, 'X-Requested-With' => 'XMLHttpRequest'],
            'datos' => ['invoice' => $extra + [
                'items' => [['producto_id' => $this->producto->id, 'cantidad' => 1]],
                'monto_efectivo' => '10000.00', 'total' => '8000.00', 'turno_id' => $turnoId,
            ]],
        ];
    }

    public function test_la_misma_venta_enviada_a_la_vez_desde_caja_se_registra_una_vez(): void
    {
        $turno = $this->abrirCaja();
        $cajero = $this->cocina();

        $resultados = $this->enParalelo(array_fill(0, 6, $this->ventaWeb($cajero->id, 'caja-doble-clic-1', $turno->id)));

        $this->assertSame([200, 200, 200, 200, 200, 200], $this->estados($resultados), json_encode($resultados));
        $facturas = array_unique(array_map(fn ($r) => json_decode($r['cuerpo'], true)['factura_id'], $resultados));
        $this->assertCount(1, $facturas);
        $this->assertSame(1, Factura::count());
        $this->assertSame(1, MetodoPago::count());
        $repetidas = array_filter($resultados, fn ($r) => json_decode($r['cuerpo'], true)['repetida'] === true);
        $this->assertCount(5, $repetidas);
    }

    public function test_cobro_simultaneo_de_una_mesa_desde_caja_y_desde_la_pantalla_de_cobro(): void
    {
        $turno = $this->abrirCaja();
        $mesa = Mesa::create(['nombre' => 'Mesa 3', 'capacidad' => 4]);
        $factura = $this->facturaPos($mesa); // 10.000
        $huella = PedidoPos::huella($factura);
        $cajeroA = $this->cocina();
        $cajeroB = $this->admin();

        $peticiones = [];
        for ($i = 1; $i <= 3; $i++) {
            $peticiones[] = [
                'metodo' => 'POST', 'uri' => '/admin/caja/ventas', 'usuario_id' => $cajeroA->id, 'json' => true,
                'cabeceras' => ['Idempotency-Key' => "cobro-caja-{$i}", 'X-Requested-With' => 'XMLHttpRequest'],
                'datos' => ['invoice' => ['factura_id' => $factura->id, 'monto_efectivo' => '10000.00', 'turno_id' => $turno->id, 'huella_pedido' => $huella]],
            ];
            $peticiones[] = [
                'metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/checkout/pay", 'usuario_id' => $cajeroB->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'],
                'datos' => ['factura_id' => $factura->id, 'idempotency_key' => "cobro-pantalla-{$i}", 'monto_tarjeta' => 10000,
                    'total_esperado' => '10000.00', 'turno_id' => $turno->id, 'huella_pedido' => $huella],
            ];
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame([200, 409, 409, 409, 409, 409], $this->estados($resultados), json_encode($resultados));
        $this->assertSame(1, MetodoPago::where('factura_id', $factura->id)->count());
        $this->assertNotNull($factura->fresh()->pagada_at);
        $this->assertSame($turno->id, $factura->fresh()->apertura_caja_id);
        $this->assertSame(1, (int) DB::table('operaciones_idempotentes')->count());
    }

    public function test_cierre_simultaneo_con_ventas_directas_de_caja(): void
    {
        $turno = $this->abrirCaja();
        $cajero = $this->cocina();
        $admin = $this->admin();

        $peticiones = [];
        for ($i = 1; $i <= 8; $i++) {
            $peticiones[] = $this->ventaWeb($cajero->id, "caja-vs-cierre-{$i}", $turno->id);
        }
        $peticiones[] = ['metodo' => 'POST', 'uri' => '/admin/caja/cierre', 'usuario_id' => $admin->id, 'datos' => ['monto_final' => 0, 'turno_id' => $turno->id]];
        $resultados = $this->enParalelo($peticiones);

        $cerrada = $turno->fresh();
        $this->assertSame('cerrada', $cerrada->estado);
        $ventas = array_slice($resultados, 0, 8);
        $exitosas = array_filter($ventas, fn ($r) => $r['status'] === 200);
        $rechazadas = array_filter($ventas, fn ($r) => $r['status'] === 409 && json_decode($r['cuerpo'], true)['codigo'] === 'caja_cerrada');
        $this->assertSame(8, count($exitosas) + count($rechazadas), json_encode($ventas));

        // Toda venta confirmada quedó en el turno y en su arqueo congelado; las demás no dejaron rastro
        $this->assertSame(count($exitosas), Factura::count());
        $this->assertSame(count($exitosas), Factura::where('apertura_caja_id', $turno->id)->count());
        $this->assertSame(count($exitosas) * 800000, Dinero::desdeBaseDeDatos($cerrada->getRawOriginal('ventas_efectivo')));
        $this->assertSame(count($exitosas) * 800000, Arqueo::calcular($cerrada)['total_ventas']);
        $this->assertSame(count($exitosas), (int) DB::table('operaciones_idempotentes')->count());
        $this->assertSame(0, AperturaCaja::where('estado', 'abierta')->count());
    }

    public function test_ventas_simultaneas_por_las_ultimas_unidades_no_dejan_inventario_negativo(): void
    {
        $turno = $this->abrirCaja();
        $cajero = $this->cocina();
        $insumo = Inventario::create(['producto_id' => $this->producto->id, 'nombre' => 'Botella', 'stock_inicial' => 3,
            'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);

        $peticiones = [];
        for ($i = 1; $i <= 6; $i++) {
            $peticiones[] = $this->ventaWeb($cajero->id, "ultimas-unidades-{$i}", $turno->id);
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame([200, 200, 200, 409, 409, 409], $this->estados($resultados), json_encode($resultados));
        foreach (array_filter($resultados, fn ($r) => $r['status'] === 409) as $rechazo) {
            $this->assertSame('inventario_insuficiente', json_decode($rechazo['cuerpo'], true)['codigo']);
        }
        $this->assertSame(0, (int) $insumo->fresh()->stock_inicial);
        $this->assertSame(3, Factura::count());
        $this->assertSame(3, MetodoPago::count());
        $this->assertSame(3, (int) DB::table('movimientos_inventario')->count());
    }
}
