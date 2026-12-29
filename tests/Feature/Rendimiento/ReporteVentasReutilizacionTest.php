<?php

namespace Tests\Feature\Rendimiento;

use App\Models\Producto;
use App\Models\Factura;
use App\Support\Reportes\ReporteVentas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.4 - C: un mismo reporte no repite las consultas de resumen(),
 * productos() ni inconsistencias(), y los resultados son los mismos que con
 * objetos independientes (sin caché persistente).
 */
class ReporteVentasReutilizacionTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->actingAs($this->admin())->post('/admin/caja/apertura', ['trabajador' => 'Turno', 'monto_inicial' => 50000]);
        $plato = Producto::create(['nombre' => 'Plato', 'precio' => 70000, 'categoria' => 'comida']);
        $bebida = Producto::create(['nombre' => 'Bebida', 'precio' => 8000, 'categoria' => 'bebidas']);
        foreach ([[$plato, 2, ['monto_efectivo' => 200000]], [$bebida, 3, ['monto_tarjeta' => 24000]]] as [$producto, $cantidad, $montos]) {
            $mesa = $this->mesaNormal();
            $this->post("/admin/mesas/{$mesa->id}/pedido/add", ['producto_id' => $producto->id, 'cantidad' => $cantidad])->assertSessionHasNoErrors();
            $this->cobrarMesa($mesa, $montos, Factura::where('mesa_id', $mesa->id)->latest('id')->firstOrFail())->assertSessionHasNoErrors();
        }
    }

    private function reporte(): ReporteVentas
    {
        return ReporteVentas::desdeRequest(new Request(['periodo' => 'diario']));
    }

    private function consultas(callable $accion): int
    {
        $n = 0;
        DB::listen(function () use (&$n) { $n++; });
        $accion();

        return $n; // cada llamada usa su propio contador; los listeners anteriores no influyen
    }

    public function test_los_resultados_reutilizados_son_iguales_a_los_independientes(): void
    {
        $compartido = $this->reporte();
        foreach (['resumen', 'descuentos', 'productos', 'categorias', 'calidadDatos'] as $metodo) {
            $this->assertEquals($this->reporte()->$metodo(), $compartido->$metodo(), $metodo);
        }
        $this->assertSame(16400000, $compartido->resumen()['ventas']);
        $this->assertSame($compartido->resumen()['ventas'], $this->reporte()->ventas());
        $this->assertSame($compartido->resumen()['ventas'], $compartido->ventas());
    }

    public function test_no_se_repiten_consultas_dentro_del_mismo_reporte(): void
    {
        $r = $this->reporte();
        $this->assertGreaterThan(0, $this->consultas(fn () => $r->resumen()));
        $this->assertSame(0, $this->consultas(fn () => $r->resumen()));
        $this->assertSame(0, $this->consultas(fn () => $r->ventas()), 'ventas() reutiliza el resumen ya calculado');

        $this->assertGreaterThan(0, $this->consultas(fn () => $r->productos()));
        $this->assertSame(0, $this->consultas(fn () => $r->categorias()), 'categorias() reutiliza productos()');

        $independiente = $this->consultas(fn () => $this->reporte()->descuentos());
        $this->assertSame(1, $this->consultas(fn () => $r->descuentos()), 'descuentos() solo consulta las promociones');
        $this->assertGreaterThan(1, $independiente);

        $this->assertSame(1, $this->consultas(fn () => $this->reporte()->ventas()), 'ventas() sin resumen: una consulta');
    }
}
