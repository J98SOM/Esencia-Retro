<?php

namespace Tests\Feature\Integridad;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Support\Reportes\ReporteVentas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04.1 - punto 8: las facturas anteriores a la etapa 04 siguen en los
 * reportes y el CSV, con su fecha estimada identificada como tal, sin turnos ni
 * responsables inventados, y con las inconsistencias previas informadas.
 */
class CompatibilidadHistoricaTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    /** @return array<int, array<string, string>> filas del CSV por nombre de columna */
    private function csv(string $consulta = 'periodo=diario'): array
    {
        $csv = $this->get('/admin/reportes/exportar?'.$consulta)->assertOk()->streamedContent();
        $lineas = array_values(array_filter(explode("\n", trim(substr($csv, 3)))));
        $cabecera = str_getcsv(array_shift($lineas), ';');

        return array_map(fn ($l) => array_combine($cabecera, str_getcsv($l, ';')), $lineas);
    }

    private function historicas(): array
    {
        $mesa = $this->mesaNormal();
        $hoy = now()->toDateString();
        // a) Pagada sin pagada_at, con un pago NULL (inconsistencia previa)
        $a = Factura::create(['tipo' => 'pos', 'numero_orden' => '0007', 'fecha' => $hoy, 'mesa_id' => $mesa->id, 'estatus' => 'pagado', 'monto_total' => 30000, 'cambio' => 0]);
        MetodoPago::create(['factura_id' => $a->id, 'metodo' => 'efectivo', 'valor' => null]);
        // b) Sin created_at ni pagada_at: solo la fecha del pedido
        $b = DB::table('facturas')->insertGetId(['tipo' => 'pos', 'numero_orden' => '0008', 'fecha' => $hoy, 'estatus' => 'pagado', 'monto_total' => 12000, 'cambio' => 0]);
        DB::table('metodos_pago')->insert(['factura_id' => $b, 'metodo' => 'efectivo', 'valor' => 12000]);
        // c) Histórica consistente, con pagos que no cuadran con el total
        $c = Factura::create(['tipo' => 'pos', 'numero_orden' => '0009', 'fecha' => $hoy, 'estatus' => 'pagada', 'monto_total' => 20000, 'cambio' => 5000]);
        MetodoPago::create(['factura_id' => $c->id, 'metodo' => 'efectivo', 'valor' => 20000]);

        return [$a->id, $b, $c->id];
    }

    public function test_csv_incluye_historicas_con_fecha_estimada_e_inconsistencias(): void
    {
        // R8: antes la factura sin created_at desaparecía y no había origen de fecha ni observaciones
        $this->actingAs($this->admin());
        [$a, $b, $c] = $this->historicas();

        $filas = collect($this->csv())->keyBy('ID Pedido');
        $this->assertCount(3, $filas, 'Ninguna venta histórica queda fuera del reporte');

        $this->assertSame('No disponible', $filas[$a]['Cobrado']);
        $this->assertSame(ReporteVentas::ORIGEN_CREACION, $filas[$a]['Origen de la fecha']);
        $this->assertSame('Método de pago sin valor registrado; Pagos - cambio ($0) distinto del total ($30.000)', $filas[$a]['Observaciones']);
        $this->assertSame('No disponible', $filas[$a]['Turno de caja']);
        $this->assertSame('No disponible', $filas[$a]['Cobrado por']);
        $this->assertSame('No disponible', $filas[$a]['Tomado por']);

        $this->assertSame('No disponible', $filas[$b]['Creado']);
        $this->assertSame(ReporteVentas::ORIGEN_FECHA, $filas[$b]['Origen de la fecha']);
        $this->assertSame(now()->toDateString().' (sin hora)', $filas[$b]['Fecha de referencia']);
        $this->assertSame('', $filas[$b]['Observaciones']);

        $this->assertSame('Pagos - cambio ($15.000) distinto del total ($20.000)', $filas[$c]['Observaciones']);
    }

    public function test_pantalla_informa_datos_sin_comprobar_y_suma_todas_las_ventas(): void
    {
        $this->actingAs($this->admin());
        $this->historicas();

        $r = $this->get('/admin/reportes?periodo=diario')->assertOk();
        $r->assertSee('3 venta(s) sin fecha de cobro registrada', false);
        $r->assertSee('1 solo con la fecha, sin hora', false);
        $r->assertSee('3 venta(s) sin turno de caja registrado', false);
        $r->assertSee('2 venta(s) con diferencias entre el total y los métodos de pago', false);
        $this->assertSame(62000.0, (float) $r->viewData('ventasTotales'));
        // La factura sin hora no se ubica en ninguna hora de la afluencia
        $this->assertSame(2, array_sum($r->viewData('afluencia')));
    }

    public function test_aviso_de_datos_historicos_no_muestra_directivas_blade_como_texto(): void
    {
        // Antes: "pedido@if(...)" y "hora@endif" no se compilaban y aparecían literalmente en la pantalla
        $this->actingAs($this->admin());
        $this->historicas();

        $html = $this->get('/admin/reportes?periodo=diario')->assertOk()->getContent();
        $this->assertStringContainsString('(creación del pedido; 1 solo con la fecha, sin hora, y no aparecen en la afluencia por hora).', $html);
        $this->assertDoesNotMatchRegularExpression('/@(if|elseif|else|endif)\b/', $html);
        $this->assertStringNotContainsString("\$cd['sin_hora']", $html);
    }

    public function test_aviso_sin_ventas_sin_hora_omite_el_detalle(): void
    {
        $this->actingAs($this->admin());
        $mesa = $this->mesaNormal();
        $f = Factura::create(['tipo' => 'pos', 'numero_orden' => '0010', 'fecha' => now()->toDateString(), 'mesa_id' => $mesa->id, 'estatus' => 'pagado', 'monto_total' => 10000, 'cambio' => 0]);
        MetodoPago::create(['factura_id' => $f->id, 'metodo' => 'efectivo', 'valor' => 10000]);

        $html = $this->get('/admin/reportes?periodo=diario')->assertOk()->getContent();
        $this->assertStringContainsString('1 venta(s) sin fecha de cobro registrada: su fecha es estimada (creación del pedido).', $html);
        $this->assertStringNotContainsString('solo con la fecha, sin hora', $html);
        $this->assertDoesNotMatchRegularExpression('/@(if|elseif|else|endif)\b/', $html);
    }

    public function test_cierres_historicos_se_conservan(): void
    {
        $this->actingAs($this->admin());
        $historico = AperturaCaja::create(['trabajador' => 'Antiguo', 'last_factura_id' => 0, 'monto_inicial' => 10000, 'monto_final' => 50000,
            'ventas_efectivo' => 40000, 'fecha_apertura' => now()->subHours(3), 'fecha_cierre' => now()->subHour(), 'estado' => 'cerrada']);

        $this->get('/admin/reportes?periodo=diario')->assertOk()->assertSee('cierre anterior a la etapa 04');
        $this->assertSame('cerrada', $historico->fresh()->estado);
        $this->assertNull($historico->fresh()->efectivo_esperado, 'No se inventa un arqueo para cierres históricos');
    }

    public function test_auditoria_detecta_los_nuevos_escenarios_sin_modificar_datos(): void
    {
        $this->historicas();
        $mesa = Mesa::create(['nombre' => 'Mesa archivada', 'capacidad' => 2, 'archivado_at' => now()]);
        DB::table('mesas')->where('id', $mesa->id)->update(['archivado_at' => now()]);
        $pendiente = Factura::create(['tipo' => 'pos', 'numero_orden' => '0010', 'fecha' => now(), 'mesa_id' => $mesa->id, 'estatus' => 'pendiente', 'monto_total' => 0, 'cambio' => 0]);
        DB::table('productosxfactura')->insert(['factura_id' => $pendiente->id, 'cantidad' => 2, 'cantidad_sin_trazabilidad' => 2, 'precio_unitario' => -100, 'descripcion' => 'Viejo', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('conciliaciones_inventario')->insert(['cantidad' => 1, 'motivo' => 'x', 'estado' => 'pendiente', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('inventarios')->insert(['nombre' => 'Sin libro', 'stock_inicial' => 5, 'stock_minimo' => 0, 'descuento_inventario' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $antes = DB::table('facturas')->count().'-'.DB::table('inventarios')->sum('stock_inicial');

        Artisan::call('auditoria:integridad');
        $salida = Artisan::output();

        foreach ([
            'Pagadas sin fecha de cobro ni de creación (solo fecha del pedido, sin hora)' => 1,
            'Pagadas sin responsable del cobro registrado (históricas)' => 3,
            'Pedidos pendientes con unidades sin trazabilidad (histórica, parcial o indeterminada)' => 1,
            'Conciliaciones de inventario pendientes (inventario:conciliaciones)' => 1,
            'Insumos cuyo stock no coincide con su libro de movimientos' => 1,
            'Pedidos pendientes con precios o cantidades no válidos' => 1,
            'Pedidos pendientes en mesas archivadas' => 1,
        ] as $hallazgo => $casos) {
            $this->assertMatchesRegularExpression('/'.preg_quote($hallazgo, '/').'\s*\|\s*'.$casos.'\s/', $salida, $hallazgo);
        }
        $this->assertStringContainsString('No se modificó ningún dato.', $salida);
        $this->assertSame($antes, DB::table('facturas')->count().'-'.DB::table('inventarios')->sum('stock_inicial'));
    }
}
