<?php

namespace Tests\Concurrencia;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Caja\Arqueo;
use App\Support\Dinero;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04 - Bloque A con concurrencia REAL: cada petición es un proceso PHP
 * independiente con su propia conexión MySQL a la base de pruebas, liberado en
 * el mismo instante por una barrera de tiempo.
 */
class ConcurrenciaVentasCajaTest extends TestCase
{
    use ConUsuariosPorRol, ConcurrenciaReal;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->producto = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
    }

    private function token(): string
    {
        return $this->cocina()->createToken('concurrencia')->plainTextToken;
    }

    private function ventaApi(string $token, string $clave, array $extra = []): array
    {
        return [
            'metodo' => 'POST', 'uri' => '/api/caja', 'token' => $token, 'json' => true,
            'datos' => ['invoice' => $extra + [
                'items' => [['producto_id' => $this->producto->id, 'cant' => 1]],
                'medio_pago' => 'efectivo', 'idempotency_key' => $clave,
            ]],
        ];
    }

    public function test_aperturas_simultaneas_dejan_una_sola_caja_abierta(): void
    {
        $admin = $this->admin();
        $resultados = $this->enParalelo(array_fill(0, 8, [
            'metodo' => 'POST', 'uri' => '/admin/caja/apertura', 'usuario_id' => $admin->id,
            'datos' => ['trabajador' => 'Simultáneo', 'monto_inicial' => 1000],
        ]));

        $this->assertSame(1, AperturaCaja::where('estado', 'abierta')->count());
        $this->assertSame(1, AperturaCaja::count());
        $exitos = array_filter($resultados, fn ($r) => ($r['sesion']['success'] ?? null) === 'Caja abierta correctamente.');
        $this->assertCount(1, $exitos);
        foreach ($resultados as $r) {
            $this->assertNotSame(500, $r['status'], $r['cuerpo']);
        }
    }

    public function test_consecutivos_unicos_con_ventas_simultaneas(): void
    {
        $this->abrirCaja();
        Factura::create(['tipo' => 'pos', 'numero_orden' => '0010', 'estatus' => 'pagado', 'monto_total' => 0, 'cambio' => 0]);
        $token = $this->token();

        $peticiones = [];
        for ($i = 1; $i <= 10; $i++) {
            $peticiones[] = $this->ventaApi($token, "venta-simultanea-{$i}");
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame(array_fill(0, 10, 200), $this->estados($resultados), json_encode($resultados));
        $numeros = Factura::where('tipo', 'pos')->where('numero_orden', '!=', '0010')->pluck('numero_orden')->sort()->values()->all();
        $this->assertSame(['0011', '0012', '0013', '0014', '0015', '0016', '0017', '0018', '0019', '0020'], $numeros);
    }

    public function test_reintentos_simultaneos_con_la_misma_clave_crean_una_sola_venta(): void
    {
        $this->abrirCaja();
        $token = $this->token();

        $resultados = $this->enParalelo(array_fill(0, 6, $this->ventaApi($token, 'misma-clave-simultanea')));

        $this->assertSame(array_fill(0, 6, 200), $this->estados($resultados), json_encode($resultados));
        $ids = array_unique(array_map(fn ($r) => json_decode($r['cuerpo'], true)['factura_id'], $resultados));
        $this->assertCount(1, $ids);
        $this->assertSame(1, Factura::count());
        $this->assertSame(1, MetodoPago::count());
        $this->assertSame(1, (int) ProductoXFactura::sum('cantidad'));
        $repetidas = array_filter($resultados, fn ($r) => json_decode($r['cuerpo'], true)['repetida'] === true);
        $this->assertCount(5, $repetidas);
    }

    public function test_cobros_simultaneos_de_la_misma_mesa_con_claves_distintas_cobran_una_vez(): void
    {
        $this->abrirCaja();
        $mesa = Mesa::create(['nombre' => 'Mesa 1', 'capacidad' => 4]);
        $factura = $this->facturaPos($mesa); // 10.000
        $cajero = $this->cocina();

        $peticiones = [];
        for ($i = 1; $i <= 6; $i++) {
            $peticiones[] = [
                'metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/checkout/pay", 'usuario_id' => $cajero->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'],
                'datos' => ['factura_id' => $factura->id, 'idempotency_key' => "cobro-distinto-{$i}", 'monto_efectivo' => 10000],
            ];
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame([200, 409, 409, 409, 409, 409], $this->estados($resultados), json_encode($resultados));
        $this->assertSame(1, MetodoPago::where('factura_id', $factura->id)->count());
        $this->assertSame('pagado', $factura->fresh()->estatus);
    }

    public function test_cierre_simultaneo_a_ventas_no_deja_ventas_fuera_del_arqueo(): void
    {
        $turno = $this->abrirCaja();
        $admin = $this->admin();
        $token = $this->token();

        $peticiones = [];
        for ($i = 1; $i <= 8; $i++) {
            $peticiones[] = $this->ventaApi($token, "venta-vs-cierre-{$i}");
        }
        $peticiones[] = ['metodo' => 'POST', 'uri' => '/admin/caja/cierre', 'usuario_id' => $admin->id, 'datos' => ['monto_final' => 0, 'turno_id' => \App\Models\AperturaCaja::where('estado', 'abierta')->value('id')]];
        $resultados = $this->enParalelo($peticiones);

        $cerrada = $turno->fresh();
        $this->assertSame('cerrada', $cerrada->estado);

        $ventas = array_slice($resultados, 0, 8);
        $exitosas = array_filter($ventas, fn ($r) => $r['status'] === 200);
        $rechazadas = array_filter($ventas, fn ($r) => $r['status'] === 409);
        $this->assertSame(8, count($exitosas) + count($rechazadas), json_encode($ventas));

        // Toda venta confirmada quedó imputada al turno y dentro del arqueo congelado;
        // ninguna venta se registró después del cierre ni fuera de un turno.
        $this->assertSame(count($exitosas), Factura::count());
        $this->assertSame(count($exitosas), Factura::where('apertura_caja_id', $turno->id)->count());
        $this->assertSame(Dinero::desdeBaseDeDatos($cerrada->getRawOriginal('ventas_efectivo')), count($exitosas) * 800000);
        $this->assertSame(Arqueo::calcular($cerrada)['total_ventas'], count($exitosas) * 800000);
        $this->assertSame(0, (int) DB::table('facturas')->where('pagada_at', '>', $cerrada->fecha_cierre)->count());
    }

    public function test_dos_trabajadores_abren_pedido_en_la_misma_mesa(): void
    {
        $this->abrirCaja();
        $mesa = Mesa::create(['nombre' => 'Mesa 7', 'capacidad' => 4]);
        $a = $this->admin();
        $b = $this->mesero();

        $peticiones = [];
        foreach ([$a, $b, $a, $b, $a, $b] as $usuario) {
            $peticiones[] = [
                'metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/add", 'usuario_id' => $usuario->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'],
                'datos' => ['producto_id' => $this->producto->id, 'cantidad' => 1],
            ];
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame(array_fill(0, 6, 200), $this->estados($resultados), json_encode($resultados));
        $this->assertSame(1, Factura::where('mesa_id', $mesa->id)->count());
        $this->assertSame(6, (int) ProductoXFactura::sum('cantidad'));
        $this->assertSame(1, ProductoXFactura::count());
        $this->assertEquals(48000, Factura::where('mesa_id', $mesa->id)->value('monto_total'));
    }
}
