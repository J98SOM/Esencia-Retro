<?php

namespace Tests\Feature\Integridad;

use App\Events\PedidoActualizado;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Cocina\PedidosCocina;
use App\Support\Ventas\EdicionPetaco;
use App\Support\Ventas\PedidoPos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Cierre de la etapa 05.3: un petaco en preparación o entregado tiene la
 * composición fija. No se cambian sus bebidas (tampoco retirándolas y creándolas
 * de nuevo), no se disminuye ni se elimina y su estado no vuelve a pendiente; los
 * petacos adicionales forman una línea nueva pendiente. Un petaco pendiente se
 * sigue editando con trazabilidad.
 */
class PetacosPreparadosTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $cerveza;

    private Producto $gaseosa;

    private Producto $petaco;

    private Inventario $botellas;

    private Inventario $latas;

    private Mesa $mesa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 5000, 'categoria' => 'bebidas']);
        $this->petaco = Producto::create(['nombre' => 'Petaco Fiesta', 'precio' => 90000, 'categoria' => 'petaco']);
        $insumo = fn (Producto $p, string $nombre) => Inventario::create(['producto_id' => $p->id, 'nombre' => $nombre,
            'stock_inicial' => 100, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->botellas = $insumo($this->cerveza, 'Botella cerveza');
        $this->latas = $insumo($this->gaseosa, 'Lata gaseosa');
        foreach ([$this->botellas, $this->latas] as $i) {
            \App\Support\Inventario\Existencias::registrarAlta($i);
        }
        $this->abrirCaja();
        $this->mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
    }

    // ---- utilidades -----------------------------------------------------------

    /** 2 petacos con 6 cervezas y 2 gaseosas cada uno (stock: 88 botellas, 96 latas). */
    private function pedirPetaco(): ProductoXFactura
    {
        $this->postJson("/admin/mesas/{$this->mesa->id}/pedido/add", [
            'products' => [$this->petaco->id => 2],
            'petaco_components' => [$this->petaco->id => [['producto_id' => $this->cerveza->id, 'cantidad' => 6], ['producto_id' => $this->gaseosa->id, 'cantidad' => 2]]],
        ], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();

        return ProductoXFactura::where('producto_id', $this->petaco->id)->latest('id')->firstOrFail();
    }

    private function marcar(ProductoXFactura $item, string $estatus): void
    {
        $this->actingAs($this->cocina())->postJson("/admin/cocina/item/{$item->id}/status", ['estatus' => $estatus], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->actingAs($this->admin());
    }

    private function filas(ProductoXFactura $item): array
    {
        return PetacoProducto::where('productosxfactura_id', $item->id)->orderBy('id')->get()
            ->map(fn ($c) => ['id' => $c->id, 'producto_id' => $c->producto_id, 'cantidad' => $c->cantidad])->all();
    }

    private function editar(ProductoXFactura $item, array $filas, array $extra = [], ?string $version = null)
    {
        return $this->postJson("/admin/mesas/{$this->mesa->id}/pedido/item/{$item->id}/petaco-items",
            ['components' => $filas] + $extra + ['version' => $version ?? EdicionPetaco::version($item->fresh())],
            ['X-Requested-With' => 'XMLHttpRequest']);
    }

    /** Estado completo que no debe cambiar ante un rechazo. */
    private function foto(ProductoXFactura $item): array
    {
        return [
            'bebidas' => $this->filas($item),
            'cantidad' => (string) $item->fresh()->getRawOriginal('cantidad'),
            'estado' => PedidoPos::estadoPreparacion($item->fresh()),
            'items' => ProductoXFactura::where('factura_id', $item->factura_id)->count(),
            'stock' => [(int) $this->botellas->fresh()->stock_inicial, (int) $this->latas->fresh()->stock_inicial],
            'movimientos' => DB::table('movimientos_inventario')->count(),
            'total' => PedidoPos::totalCentavos(Factura::findOrFail($item->factura_id), $this->mesa),
        ];
    }

    private function assertRechazoPreparado($respuesta): void
    {
        $respuesta->assertStatus(409)->assertJsonPath('codigo', EdicionPetaco::CODIGO_PREPARADO);
    }

    private function assertLibrosCuadran(): void
    {
        foreach ([$this->botellas, $this->latas] as $insumo) {
            $this->assertSame((int) $insumo->fresh()->stock_inicial, (int) DB::table('movimientos_inventario')->where('inventario_id', $insumo->id)->sum('cantidad'), "libro de {$insumo->nombre}");
        }
    }

    // ---- pruebas ----------------------------------------------------------------

    public function test_petaco_entregado_no_cambia_sus_bebidas(): void
    {
        $item = $this->pedirPetaco();
        $this->marcar($item, 'entregado');
        $antes = $this->foto($item);
        Event::fake([PedidoActualizado::class]);

        $filas = $this->filas($item);
        $cambiar = $filas;
        $cambiar[0]['cantidad'] = 4;                       // disminuir una bebida
        $this->assertRechazoPreparado($this->editar($item, $cambiar));
        $cambiar = $filas;
        $cambiar[1]['producto_id'] = $this->cerveza->id;   // cambiar una bebida por otra
        $this->assertRechazoPreparado($this->editar($item, $cambiar));
        $this->assertRechazoPreparado($this->editar($item, [$filas[0]]));  // retirar una
        $this->assertRechazoPreparado($this->editar($item, array_merge($filas, [['producto_id' => $this->gaseosa->id, 'cantidad' => 1]]))); // agregar una

        $this->assertSame($antes, $this->foto($item), 'nada cambió: bebidas, ids, estado, stock, libro y total');
        $this->assertSame(PedidosCocina::ENTREGADO, PedidoPos::estadoPreparacion($item->fresh()), 'no vuelve a pendiente');
        Event::assertNotDispatched(PedidoActualizado::class);
    }

    public function test_no_se_elude_retirando_y_recreando_las_bebidas(): void
    {
        $item = $this->pedirPetaco();
        $this->marcar($item, 'entregado');
        $antes = $this->foto($item);

        // Misma composición, pero sin ids: equivale a retirar todas y crearlas de nuevo
        $sinIds = array_map(fn ($f) => ['producto_id' => $f['producto_id'], 'cantidad' => $f['cantidad']], $this->filas($item));
        $this->assertRechazoPreparado($this->editar($item, $sinIds));

        // En dos pasos: retirar todas (primero) y luego crear: el primer paso ya se rechaza
        $this->assertRechazoPreparado($this->editar($item, []));

        $this->assertSame($antes, $this->foto($item));
        $this->assertLibrosCuadran();
    }

    public function test_petaco_entregado_no_se_disminuye_ni_se_elimina(): void
    {
        $item = $this->pedirPetaco();
        $this->marcar($item, 'entregado');
        $antes = $this->foto($item);
        $url = "/admin/mesas/{$this->mesa->id}/pedido/item/{$item->id}";
        $ajax = ['X-Requested-With' => 'XMLHttpRequest'];

        $this->assertRechazoPreparado($this->editar($item, $this->filas($item), ['cantidad' => 1]));
        $this->assertRechazoPreparado($this->postJson("{$url}/update", ['cantidad' => 1], $ajax));
        $this->assertRechazoPreparado($this->postJson("{$url}/update", ['cantidad' => 0], $ajax));
        $this->assertRechazoPreparado($this->deleteJson($url, [], $ajax));

        // Formulario normal (sin AJAX): redirección con error, sin cambios
        $this->flushHeaders();
        $this->from("/admin/mesas/{$this->mesa->id}/pedido")->delete($url)->assertRedirect()->assertSessionHas('error');

        $this->assertSame($antes, $this->foto($item));
    }

    public function test_petacos_adicionales_forman_una_linea_nueva_pendiente(): void
    {
        $item = $this->pedirPetaco();
        $this->marcar($item, 'entregado');
        $bebidas = $this->filas($item);

        // Desde el formulario del petaco (misma composición, más petacos)
        $this->editar($item, $bebidas, ['cantidad' => 3])->assertOk();
        // Desde la cantidad de la línea (2 → 3: un petaco más)
        $this->postJson("/admin/mesas/{$this->mesa->id}/pedido/item/{$item->id}/update", ['cantidad' => 3], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();

        $this->assertSame($bebidas, $this->filas($item), 'la línea entregada conserva ids y bebidas');
        $this->assertSame(2, (int) $item->fresh()->cantidad);
        $this->assertSame(PedidosCocina::ENTREGADO, PedidoPos::estadoPreparacion($item->fresh()));

        $nuevas = ProductoXFactura::where('factura_id', $item->factura_id)->where('id', '>', $item->id)->orderBy('id')->get();
        $this->assertCount(2, $nuevas);
        foreach ($nuevas as $nueva) {
            $this->assertSame(1, (int) $nueva->cantidad);
            $this->assertSame(PedidosCocina::PENDIENTE, PedidoPos::estadoPreparacion($nueva));
            $this->assertSame([[$this->cerveza->id, 6], [$this->gaseosa->id, 2]],
                PetacoProducto::where('productosxfactura_id', $nueva->id)->orderBy('id')->get()->map(fn ($c) => [$c->producto_id, (int) $c->cantidad])->all());
            $this->assertSame('90000.00', (string) $nueva->getRawOriginal('precio_unitario'));
        }
        // 4 petacos en total: 24 cervezas y 8 gaseosas descontadas, una sola vez
        $this->assertSame([76, 92], [(int) $this->botellas->fresh()->stock_inicial, (int) $this->latas->fresh()->stock_inicial]);
        $this->assertSame(36000000, PedidoPos::totalCentavos(Factura::findOrFail($item->factura_id), $this->mesa), 'total: 4 petacos al precio registrado');
        $this->assertLibrosCuadran();

        // La línea nueva, pendiente, sí se edita
        $nueva = $nuevas->first();
        $filas = $this->filas($nueva);
        $filas[1]['cantidad'] = 3;
        $this->editar($nueva, $filas)->assertOk();
        $this->assertSame(91, (int) $this->latas->fresh()->stock_inicial);
    }

    public function test_petaco_en_preparacion_se_trata_como_entregado(): void
    {
        $item = $this->pedirPetaco();
        $this->marcar($item, 'en preparacion');
        $antes = $this->foto($item);
        $url = "/admin/mesas/{$this->mesa->id}/pedido/item/{$item->id}";

        $filas = $this->filas($item);
        $filas[0]['cantidad'] = 5;
        $respuesta = $this->editar($item, $filas);
        $this->assertRechazoPreparado($respuesta);
        $this->assertStringContainsString('en preparación', $respuesta->json('message'));
        $this->assertRechazoPreparado($this->deleteJson($url, [], ['X-Requested-With' => 'XMLHttpRequest']));
        $this->assertRechazoPreparado($this->postJson("{$url}/update", ['cantidad' => 1], ['X-Requested-With' => 'XMLHttpRequest']));
        $this->assertSame($antes, $this->foto($item));
        $this->assertSame(PedidosCocina::EN_PREPARACION, PedidoPos::estadoPreparacion($item->fresh()));

        $this->editar($item, $this->filas($item), ['cantidad' => 3])->assertOk();
        $this->assertSame(2, (int) $item->fresh()->cantidad);
        $this->assertSame(1, ProductoXFactura::where('factura_id', $item->factura_id)->where('id', '>', $item->id)->count());
    }

    public function test_petaco_pendiente_sigue_siendo_editable_y_eliminable(): void
    {
        $item = $this->pedirPetaco();
        $filas = $this->filas($item);
        $filas[0]['cantidad'] = 5;
        $this->editar($item, $filas)->assertOk();
        $this->assertSame(90, (int) $this->botellas->fresh()->stock_inicial);
        $this->assertSame($filas, $this->filas($item), 'mismos ids');

        $this->editar($item, $this->filas($item), ['cantidad' => 1])->assertOk();
        $this->assertSame(1, (int) $item->fresh()->cantidad);
        $this->deleteJson("/admin/mesas/{$this->mesa->id}/pedido/item/{$item->id}", [], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertSame([100, 100], [(int) $this->botellas->fresh()->stock_inicial, (int) $this->latas->fresh()->stock_inicial]);
        $this->assertLibrosCuadran();
    }

    public function test_formulario_abierto_antes_de_la_entrega_se_rechaza(): void
    {
        $item = $this->pedirPetaco();
        $version = EdicionPetaco::version($item->fresh()); // el mesero abre el modal
        $filas = $this->filas($item);
        $this->marcar($item, 'entregado');                  // la cocina entrega mientras tanto
        $antes = $this->foto($item);

        $filas[1]['cantidad'] = 4;
        $this->assertRechazoPreparado($this->editar($item, $filas, [], $version));
        $this->assertSame($antes, $this->foto($item));
    }

    public function test_productos_normales_no_cambian_de_regla(): void
    {
        // Solo los petacos tienen composición fija; un producto normal entregado
        // conserva el comportamiento anterior (anulaciones formales: etapa 05.4).
        $this->postJson("/admin/mesas/{$this->mesa->id}/pedido/add", ['products' => [$this->cerveza->id => 3]], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $item = ProductoXFactura::where('producto_id', $this->cerveza->id)->firstOrFail();
        $this->marcar($item, 'entregado');
        $this->postJson("/admin/mesas/{$this->mesa->id}/pedido/item/{$item->id}/update", ['cantidad' => 2], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertSame(2, (int) $item->fresh()->cantidad);
    }

    public function test_la_pantalla_del_pedido_bloquea_el_petaco_preparado(): void
    {
        $entregado = $this->pedirPetaco();
        $this->marcar($entregado, 'entregado');
        $this->postJson("/admin/mesas/{$this->mesa->id}/pedido/add", [
            'products' => [$this->petaco->id => 1],
            'petaco_components' => [$this->petaco->id => [['producto_id' => $this->gaseosa->id, 'cantidad' => 3]]],
        ], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $pendiente = ProductoXFactura::where('producto_id', $this->petaco->id)->latest('id')->firstOrFail();
        $this->flushHeaders();

        $html = $this->get("/admin/mesas/{$this->mesa->id}/pedido")->assertOk()->getContent();
        $this->assertStringContainsString('data-petaco-bloqueado="'.$entregado->id.'"', $html);
        $this->assertStringNotContainsString('data-petaco-bloqueado="'.$pendiente->id.'"', $html);
        $this->assertStringNotContainsString('pedido/item/'.$entregado->id.'" method="POST"', $html, 'sin formulario de eliminar para el entregado');
        $this->assertStringContainsString('pedido/item/'.$pendiente->id.'" method="POST"', $html);
        $this->assertStringContainsString('&quot;fija&quot;:true', $html);
        $this->assertStringContainsString('&quot;fija&quot;:false', $html);
    }
}
