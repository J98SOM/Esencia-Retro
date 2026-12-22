<?php

namespace Tests\Concurrencia;

use App\Models\EstatusXFactura;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Inventario\Existencias;
use App\Support\Ventas\EdicionPetaco;
use App\Support\Ventas\PedidoPos;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3 con concurrencia REAL (procesos PHP y conexiones MySQL
 * independientes): ediciones simultáneas de un petaco, estados de cocina
 * simultáneos y unidades nuevas frente a una entrega.
 */
class ConcurrenciaCocinaPetacosTest extends TestCase
{
    use ConUsuariosPorRol, ConcurrenciaReal;

    private Producto $cerveza;

    private Producto $gaseosa;

    private Producto $petaco;

    private Inventario $botellas;

    private Inventario $latas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 5000, 'categoria' => 'bebidas']);
        $this->petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 90000, 'categoria' => 'petaco']);
        $this->botellas = Inventario::create(['producto_id' => $this->cerveza->id, 'nombre' => 'Botella', 'stock_inicial' => 200, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->latas = Inventario::create(['producto_id' => $this->gaseosa->id, 'nombre' => 'Lata', 'stock_inicial' => 200, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        Existencias::registrarAlta($this->botellas);
        Existencias::registrarAlta($this->latas);
        $this->abrirCaja();
    }

    private function pedido(Mesa $mesa, array $lineas, array $componentes = []): Factura
    {
        $usuario = $this->admin();
        $this->actingAs($usuario);
        DB::transaction(function () use ($mesa, $lineas, $componentes, $usuario) {
            $m = Mesa::whereKey($mesa->id)->lockForUpdate()->first();
            $f = PedidoPos::pendienteDeMesa($m) ?? PedidoPos::abrir($m, $usuario);
            PedidoPos::agregar($f, $m, PedidoPos::validarLineas($lineas, $componentes));
        });

        return Factura::where('mesa_id', $mesa->id)->latest('id')->firstOrFail();
    }

    private function assertLibroCuadra(Inventario $insumo): void
    {
        $this->assertSame((int) $insumo->fresh()->stock_inicial, (int) DB::table('movimientos_inventario')->where('inventario_id', $insumo->id)->sum('cantidad'), "libro de {$insumo->nombre}");
    }

    public function test_ediciones_simultaneas_del_mismo_petaco_solo_aplica_una(): void
    {
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, [$this->petaco->id => 2], [$this->petaco->id => [['producto_id' => $this->cerveza->id, 'cantidad' => 6]]]);
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();
        $bebida = PetacoProducto::where('productosxfactura_id', $item->id)->firstOrFail();
        $version = EdicionPetaco::version($item);
        $usuario = $this->admin();

        // Cuatro formularios abiertos sobre la MISMA versión, con composiciones distintas
        $peticiones = [];
        foreach ([2, 4, 8, 10] as $cerveza) {
            $peticiones[] = ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/petaco-items", 'usuario_id' => $usuario->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'], 'datos' => ['version' => $version, 'components' => [
                    ['id' => $bebida->id, 'producto_id' => $this->cerveza->id, 'cantidad' => $cerveza],
                    ['producto_id' => $this->gaseosa->id, 'cantidad' => 1],
                ]]];
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame([200, 409, 409, 409], $this->estados($resultados), json_encode(array_column($resultados, 'cuerpo')));
        $ganadora = [2, 4, 8, 10][array_search(200, array_column($resultados, 'status'), true)];
        $this->assertSame($ganadora, (int) $bebida->fresh()->cantidad, 'la bebida conserva su id con la cantidad de la edición aplicada');
        $this->assertSame(1, PetacoProducto::where('productosxfactura_id', $item->id)->where('producto_id', $this->gaseosa->id)->count(), 'una sola gaseosa agregada');
        $this->assertSame(200 - 2 * $ganadora, (int) $this->botellas->fresh()->stock_inicial);
        $this->assertSame(198, (int) $this->latas->fresh()->stock_inicial);
        $this->assertLibroCuadra($this->botellas);
        $this->assertLibroCuadra($this->latas);
    }

    public function test_estados_simultaneos_nunca_retroceden(): void
    {
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, [$this->cerveza->id => 2]);
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();
        $cocina = $this->cocina();

        $peticiones = [];
        foreach (['en preparacion', 'entregado', 'en preparacion', 'entregado', 'entregado'] as $estado) {
            $peticiones[] = ['metodo' => 'POST', 'uri' => "/admin/cocina/item/{$item->id}/status", 'usuario_id' => $cocina->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'], 'datos' => ['estatus' => $estado, 'cantidad_esperada' => 2]];
        }
        $resultados = $this->enParalelo($peticiones);

        foreach ($resultados as $r) {
            $this->assertContains($r['status'], [200, 409], $r['cuerpo']);
        }
        $this->assertSame('entregado', EstatusXFactura::where('productosxfactura_id', $item->id)->value('estatus'), 'el estado final es el más avanzado');
        $this->assertSame(1, EstatusXFactura::where('productosxfactura_id', $item->id)->count());
        // Exactamente una petición cambió a "entregado"; las repetidas no cambiaron nada
        $cambiosAEntregado = count(array_filter($resultados, fn ($r) => $r['status'] === 200 && str_contains($r['cuerpo'], '"cambio":true') && str_contains($r['cuerpo'], '"estatus":"entregado"')));
        $this->assertSame(1, $cambiosAEntregado, json_encode(array_column($resultados, 'cuerpo')));
    }

    public function test_unidades_nuevas_y_entrega_simultaneas_no_marcan_unidades_no_vistas(): void
    {
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, [$this->cerveza->id => 2]);
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();
        $cocina = $this->cocina();
        $mesero = $this->mesero();

        $resultados = $this->enParalelo([
            ['metodo' => 'POST', 'uri' => "/admin/cocina/item/{$item->id}/status", 'usuario_id' => $cocina->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'], 'datos' => ['estatus' => 'entregado', 'cantidad_esperada' => 2]],
            ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/add", 'usuario_id' => $mesero->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'], 'datos' => ['products' => [$this->cerveza->id => 3]]],
        ]);
        $this->assertSame(200, $resultados[1]['status'], $resultados[1]['cuerpo']);

        $items = ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get();
        $this->assertSame(5, (int) $items->sum(fn ($i) => (int) $i->cantidad), 'cinco cervezas en total');
        foreach ($items as $i) {
            $estado = EstatusXFactura::where('productosxfactura_id', $i->id)->value('estatus');
            if ($estado === 'entregado') {
                $this->assertSame(2, (int) $i->cantidad, 'solo se entregan las 2 unidades que la cocina vio');
            }
        }
        if ($resultados[0]['status'] === 200) {
            $this->assertCount(2, $items, 'entrega primero: las 3 nuevas forman un ítem pendiente');
        } else {
            $this->assertSame(409, $resultados[0]['status'], $resultados[0]['cuerpo']);
            $this->assertCount(1, $items, 'agregado primero: se acumulan en el ítem pendiente y la entrega se rechaza');
        }
        $this->assertSame(195, (int) $this->botellas->fresh()->stock_inicial);
        $this->assertLibroCuadra($this->botellas);
    }

    public function test_edicion_de_bebidas_y_entrega_simultaneas_no_cambian_un_petaco_entregado(): void
    {
        $mesa = $this->mesaNormal();
        $factura = $this->pedido($mesa, [$this->petaco->id => 2], [$this->petaco->id => [['producto_id' => $this->cerveza->id, 'cantidad' => 6]]]);
        $item = ProductoXFactura::where('factura_id', $factura->id)->firstOrFail();
        $bebida = PetacoProducto::where('productosxfactura_id', $item->id)->firstOrFail();
        $version = EdicionPetaco::version($item);

        $resultados = $this->enParalelo([
            ['metodo' => 'POST', 'uri' => "/admin/cocina/item/{$item->id}/status", 'usuario_id' => $this->cocina()->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'], 'datos' => ['estatus' => 'entregado', 'cantidad_esperada' => 2]],
            ['metodo' => 'POST', 'uri' => "/admin/mesas/{$mesa->id}/pedido/item/{$item->id}/petaco-items", 'usuario_id' => $this->mesero()->id,
                'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'], 'datos' => ['version' => $version, 'components' => [
                    ['id' => $bebida->id, 'producto_id' => $this->cerveza->id, 'cantidad' => 3],
                ]]],
        ]);

        $this->assertSame(200, $resultados[0]['status'], $resultados[0]['cuerpo']);
        $this->assertSame('entregado', EstatusXFactura::where('productosxfactura_id', $item->id)->orderByDesc('id')->value('estatus'));
        if ($resultados[1]['status'] === 200) {
            // La edición se aplicó ANTES de la entrega: la cocina entregó la composición nueva
            $this->assertSame(3, (int) $bebida->fresh()->cantidad);
            $this->assertSame(194, (int) $this->botellas->fresh()->stock_inicial);
        } else {
            // Entrega primero: la edición se rechaza sin tocar nada
            $this->assertSame(409, $resultados[1]['status'], $resultados[1]['cuerpo']);
            $this->assertStringContainsString(EdicionPetaco::CODIGO_PREPARADO, $resultados[1]['cuerpo']);
            $this->assertSame(6, (int) $bebida->fresh()->cantidad);
            $this->assertSame(188, (int) $this->botellas->fresh()->stock_inicial);
        }
        $this->assertSame(1, PetacoProducto::where('productosxfactura_id', $item->id)->count(), 'mismo registro de bebida');
        $this->assertLibroCuadra($this->botellas);
    }
}
