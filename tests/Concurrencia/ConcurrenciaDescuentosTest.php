<?php

namespace Tests\Concurrencia;

use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Models\Promocion;
use App\Support\Descuentos\GestionPromociones;
use App\Support\Dinero;
use App\Support\Inventario\Existencias;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3.1 con concurrencia REAL (procesos PHP y conexiones MySQL
 * independientes): una promoción se edita, desactiva o archiva mientras se
 * registran ventas directas y pedidos de mesa. Cada unidad queda con la
 * promoción anterior completa o con la nueva completa (nunca una mezcla), sin
 * ventas, pagos, consecutivos ni movimientos duplicados.
 *
 * Los workers usan el reloj real: la promoción aplica los 7 días de la semana.
 */
class ConcurrenciaDescuentosTest extends TestCase
{
    use ConUsuariosPorRol, ConcurrenciaReal;

    private Producto $mojito;

    private Inventario $ron;

    private int $turnoId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->mojito = Producto::create(['nombre' => 'Mojito', 'precio' => 30000, 'categoria' => 'Cocteles']);
        $this->ron = Inventario::create(['producto_id' => $this->mojito->id, 'nombre' => 'Ron', 'stock_inicial' => 500, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        Existencias::registrarAlta($this->ron);
        $this->turnoId = $this->abrirCaja()->id;
    }

    private function promocion(string $nombre, string $porcentaje): Promocion
    {
        return GestionPromociones::crear(['nombre' => $nombre, 'modalidad' => 'semanal', 'porcentaje' => $porcentaje, 'alcance' => 'todos',
            'dias_semana' => [1, 2, 3, 4, 5, 6, 7]], $this->admin());
    }

    private function venta(int $usuarioId, int $cantidad): array
    {
        return ['metodo' => 'POST', 'uri' => '/admin/caja/ventas', 'usuario_id' => $usuarioId,
            'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json', 'Idempotency-Key' => $this->claveUnica()],
            'datos' => ['invoice' => ['items' => [['producto_id' => $this->mojito->id, 'cantidad' => $cantidad]], 'medio_pago' => 'efectivo', 'turno_id' => $this->turnoId]]];
    }

    private function adicion(Mesa $mesa, int $usuarioId, int $cantidad): array
    {
        return ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/add", 'usuario_id' => $usuarioId,
            'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'],
            'datos' => ['products' => [$this->mojito->id => $cantidad], 'idempotency_key' => $this->claveUnica()]];
    }

    /**
     * Cada línea con promoción tiene exactamente uno de los estados permitidos
     * (nombre, porcentaje, descuento y precio coherentes entre sí).
     *
     * @param  array<int, array{0:?string,1:?string,2:?string,3:string}>  $estados  [nombre, porcentaje, descuento, precio]
     */
    private function assertLineasCoherentes(array $estados): array
    {
        $vistos = [];
        foreach (ProductoXFactura::where('producto_id', $this->mojito->id)->get() as $linea) {
            $estado = [$linea->promocion_nombre, $linea->getRawOriginal('descuento_porcentaje'), $linea->getRawOriginal('descuento_unitario'), (string) $linea->getRawOriginal('precio_unitario')];
            $this->assertContains($estado, $estados, 'línea #'.$linea->id.' mezcla promociones: '.json_encode($estado));
            $this->assertSame('30000.00', (string) $linea->getRawOriginal('precio_original'));
            $vistos[$estado[0] ?? 'sin promoción'] = true;
        }

        return array_keys($vistos);
    }

    private function assertSinDuplicadosNiDiferencias(int $unidadesEsperadas): void
    {
        $facturas = Factura::where('tipo', 'pos')->get();
        $this->assertSame($facturas->count(), $facturas->pluck('numero_orden')->unique()->count(), 'consecutivos únicos');
        foreach ($facturas as $factura) {
            $lineas = ProductoXFactura::where('factura_id', $factura->id)->get();
            $suma = $lineas->sum(fn ($l) => Dinero::subtotalLinea($l->getRawOriginal('precio_unitario'), $l->getRawOriginal('cantidad')));
            $this->assertSame($suma, Dinero::desdeBaseDeDatos($factura->getRawOriginal('monto_total')), "total de la factura {$factura->id} = suma de sus líneas");
            if ($factura->pagada_at) {
                $pagos = MetodoPago::where('factura_id', $factura->id)->get()->sum(fn ($p) => Dinero::desdeBaseDeDatos($p->getRawOriginal('valor')));
                $this->assertSame($suma, $pagos - Dinero::desdeBaseDeDatos($factura->getRawOriginal('cambio')), "pagos de la factura {$factura->id}");
                $this->assertSame(1, MetodoPago::where('factura_id', $factura->id)->count(), 'un solo pago por venta');
            }
        }
        $unidades = (int) ProductoXFactura::where('producto_id', $this->mojito->id)->sum('cantidad');
        $this->assertSame($unidadesEsperadas, $unidades);
        $this->assertSame(500 - $unidades, (int) $this->ron->fresh()->stock_inicial, 'inventario = unidades vendidas (el descuento no lo cambia)');
        $this->assertSame(-$unidades, (int) DB::table('movimientos_inventario')->where('inventario_id', $this->ron->id)->where('tipo', 'venta')->sum('cantidad'), 'un movimiento de venta por unidad vendida');
        $this->assertSame(500 - $unidades, (int) DB::table('movimientos_inventario')->where('inventario_id', $this->ron->id)->sum('cantidad'), 'el libro cuadra con el stock');
    }

    public function test_edicion_de_la_promocion_durante_ventas_y_pedidos_simultaneos(): void
    {
        $promo = $this->promocion('Promo 10', '10');
        $cajeros = [$this->cocina()->id, $this->cocina()->id, $this->admin()->id];
        $meseros = [$this->mesero()->id, $this->mesero()->id];
        $mesas = [$this->mesaNormal(), Mesa::create(['nombre' => 'Mesa 2', 'capacidad' => 4, 'es_admin' => false])];

        $peticiones = [
            ['metodo' => 'POST', 'uri' => "/admin/descuentos/{$promo->id}", 'usuario_id' => $this->admin()->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'],
                'datos' => ['nombre' => 'Promo 30', 'modalidad' => 'semanal', 'porcentaje' => '30', 'alcance' => 'todos', 'dias_semana' => [1, 2, 3, 4, 5, 6, 7], 'activa' => '1', 'version' => 1]],
        ];
        foreach ([1, 2, 3, 1, 2, 3] as $i => $cantidad) {
            $peticiones[] = $this->venta($cajeros[$i % 3], $cantidad);
        }
        foreach ([2, 1, 3, 2] as $i => $cantidad) {
            $peticiones[] = $this->adicion($mesas[$i % 2], $meseros[$i % 2], $cantidad);
        }
        $resultados = $this->enParalelo($peticiones);

        foreach ($resultados as $i => $r) {
            $this->assertSame(200, $r['status'], "petición {$i}: ".$r['cuerpo']);
        }
        $this->assertSame(['Promo 30', '30.00', 2], [$promo->fresh()->nombre, $promo->fresh()->porcentajeTexto(), $promo->fresh()->version]);
        $this->assertLineasCoherentes([
            ['Promo 10', '10.00', '3000.00', '27000.00'],
            ['Promo 30', '30.00', '9000.00', '21000.00'],
        ]);
        $this->assertSame(6, Factura::where('tipo', 'pos')->whereNull('mesa_id')->count());
        $this->assertSame(2, Factura::where('tipo', 'pos')->whereNotNull('mesa_id')->count());
        $this->assertSinDuplicadosNiDiferencias(12 + 8);
    }

    public function test_desactivar_y_archivar_durante_ventas_simultaneas(): void
    {
        $a = $this->promocion('Promo A', '20');
        $b = $this->promocion('Promo B', '15');
        $cajero = $this->cocina()->id;
        $admin = $this->admin()->id;

        $peticiones = [
            ['metodo' => 'POST', 'uri' => "/admin/descuentos/{$a->id}/estado", 'usuario_id' => $admin,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'], 'datos' => ['activa' => 0, 'version' => 1]],
            ['metodo' => 'POST', 'uri' => "/admin/descuentos/{$b->id}/archivar", 'usuario_id' => $admin,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'], 'datos' => ['version' => 1]],
        ];
        for ($i = 0; $i < 8; $i++) {
            $peticiones[] = $this->venta($cajero, 1 + $i % 2);
        }
        $resultados = $this->enParalelo($peticiones);

        foreach ($resultados as $i => $r) {
            $this->assertSame(200, $r['status'], "petición {$i}: ".$r['cuerpo']);
        }
        $this->assertFalse($a->fresh()->activa);
        $this->assertNotNull($b->fresh()->archivado_at);
        // Cada venta vio: A (20 %, gana sobre B), solo B (A ya desactivada), o ninguna
        $this->assertLineasCoherentes([
            ['Promo A', '20.00', '6000.00', '24000.00'],
            ['Promo B', '15.00', '4500.00', '25500.00'],
            [null, null, null, '30000.00'],
        ]);
        $this->assertSinDuplicadosNiDiferencias(12);

        // Ya sin promociones vigentes, una venta nueva va a precio de catálogo
        $this->enParalelo([$this->venta($cajero, 1)]);
        $this->assertSame('30000.00', (string) ProductoXFactura::latest('id')->first()->getRawOriginal('precio_unitario'));
    }

    public function test_reintentos_simultaneos_con_la_misma_clave_mientras_cambia_la_promocion(): void
    {
        $promo = $this->promocion('Promo 10', '10');
        $cajero = $this->cocina()->id;
        $venta = $this->venta($cajero, 2);
        $peticiones = [$venta, $venta, $venta,
            ['metodo' => 'POST', 'uri' => "/admin/descuentos/{$promo->id}/archivar", 'usuario_id' => $this->admin()->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'], 'datos' => ['version' => 1]]];
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame(200, $resultados[3]['status'], $resultados[3]['cuerpo']);
        $exitosas = array_filter(array_slice($resultados, 0, 3), fn ($r) => $r['status'] === 200);
        $this->assertNotEmpty($exitosas);
        $facturas = array_unique(array_map(fn ($r) => json_decode($r['cuerpo'], true)['factura_id'], $exitosas));
        $this->assertCount(1, $facturas, 'la misma clave nunca crea dos ventas');
        foreach (array_slice($resultados, 0, 3) as $r) {
            $this->assertContains($r['status'], [200, 409], $r['cuerpo']); // 409: reintento mientras la original estaba en curso
        }
        $this->assertSame(1, Factura::where('tipo', 'pos')->count());
        $this->assertSinDuplicadosNiDiferencias(2);
    }
}
