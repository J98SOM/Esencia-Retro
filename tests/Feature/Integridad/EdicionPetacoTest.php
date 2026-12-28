<?php

namespace Tests\Feature\Integridad;

use App\Events\PedidoActualizado;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Ventas\EdicionPetaco;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3: edición segura de las bebidas de un petaco por identificadores
 * persistentes. Solo se mueve inventario por las diferencias, con el libro de
 * movimientos de cada bebida (factor registrado), y las unidades sin
 * trazabilidad se concilian sin inventar stock.
 */
class EdicionPetacoTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $cerveza;

    private Producto $gaseosa;

    private Producto $ron;

    private Producto $agua;

    private Producto $petaco;

    private Inventario $botellas;

    private Inventario $latas;

    private Inventario $tragos;

    private Inventario $botellasAgua;

    private Mesa $mesa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 5000, 'categoria' => 'bebidas']);
        $this->ron = Producto::create(['nombre' => 'Ron', 'precio' => 12000, 'categoria' => 'bebidas']);
        $this->agua = Producto::create(['nombre' => 'Agua', 'precio' => 3000, 'categoria' => 'bebidas']);
        $this->petaco = Producto::create(['nombre' => 'Petaco Fiesta', 'precio' => 90000, 'categoria' => 'petaco']);
        $insumo = fn (Producto $p, string $nombre, int $stock, int $factor) => Inventario::create(['producto_id' => $p->id, 'nombre' => $nombre,
            'stock_inicial' => $stock, 'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => $factor]);
        $this->botellas = $insumo($this->cerveza, 'Botella cerveza', 100, 1);
        $this->latas = $insumo($this->gaseosa, 'Lata gaseosa', 100, 1);
        $this->tragos = $insumo($this->ron, 'Ron (tragos)', 100, 2);
        $this->botellasAgua = $insumo($this->agua, 'Botella agua', 5, 1);
        foreach ([$this->botellas, $this->latas, $this->tragos, $this->botellasAgua] as $i) {
            \App\Support\Inventario\Existencias::registrarAlta($i);
        }
        $this->abrirCaja();
        $this->mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
    }

    // ---- utilidades -----------------------------------------------------------

    /** Pide $cantidad petacos con las bebidas dadas y devuelve el ítem. */
    private function pedirPetaco(int $cantidad, array $bebidas, ?Mesa $mesa = null): ProductoXFactura
    {
        $mesa ??= $this->mesa;
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')->postJson("/admin/mesas/{$mesa->id}/pedido/add", [
            'products' => [$this->petaco->id => $cantidad],
            'petaco_components' => [$this->petaco->id => array_map(fn ($b) => ['producto_id' => $b[0]->id, 'cantidad' => $b[1]], $bebidas)],
        ])->assertOk();

        return ProductoXFactura::where('producto_id', $this->petaco->id)->latest('id')->firstOrFail();
    }

    /** Bebidas actuales como filas del formulario (id, producto, cantidad). */
    private function filas(ProductoXFactura $item): array
    {
        return PetacoProducto::where('productosxfactura_id', $item->id)->orderBy('id')->get()
            ->map(fn ($c) => ['id' => $c->id, 'producto_id' => $c->producto_id, 'cantidad' => $c->cantidad])->all();
    }

    private function editar(ProductoXFactura $item, mixed $filas, array $extra = [])
    {
        $mesaId = Factura::findOrFail($item->factura_id)->mesa_id;

        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')->postJson(
            "/admin/mesas/{$mesaId}/pedido/item/{$item->id}/petaco-items",
            ['components' => $filas] + $extra + ['version' => EdicionPetaco::version($item->fresh())]
        );
    }

    private function stock(Inventario $i): int
    {
        return (int) $i->fresh()->stock_inicial;
    }

    private function bebidas(ProductoXFactura $item): array
    {
        return PetacoProducto::where('productosxfactura_id', $item->id)->orderBy('id')->get()
            ->map(fn ($c) => [$c->id, $c->producto_id, $c->cantidad])->all();
    }

    /** El libro de cada insumo cuadra con su stock. */
    private function assertLibrosCuadran(): void
    {
        foreach ([$this->botellas, $this->latas, $this->tragos, $this->botellasAgua] as $insumo) {
            $this->assertSame($this->stock($insumo), (int) DB::table('movimientos_inventario')->where('inventario_id', $insumo->id)->sum('cantidad'), "libro de {$insumo->nombre}");
        }
    }

    // ---- pruebas ----------------------------------------------------------------

    public function test_guardar_sin_cambios_no_mueve_inventario_ni_notifica(): void
    {
        $item = $this->pedirPetaco(2, [[$this->cerveza, 6], [$this->gaseosa, 2]]);
        $antes = $this->bebidas($item);
        $movimientos = DB::table('movimientos_inventario')->count();
        $this->assertSame(88, $this->stock($this->botellas));

        Event::fake([PedidoActualizado::class]);
        $this->editar($item, $this->filas($item))->assertOk()->assertJsonPath('message', 'El petaco no tenía cambios; no se modificó nada.');

        $this->assertSame($antes, $this->bebidas($item), 'mismos ids y cantidades');
        $this->assertSame($movimientos, DB::table('movimientos_inventario')->count(), 'sin movimientos nuevos');
        $this->assertSame([88, 96], [$this->stock($this->botellas), $this->stock($this->latas)]);
        Event::assertNotDispatched(PedidoActualizado::class);
    }

    public function test_aumentos_y_disminuciones_solo_mueven_la_diferencia(): void
    {
        $item = $this->pedirPetaco(2, [[$this->cerveza, 6], [$this->gaseosa, 2]]);
        [$cerveza, $gaseosa] = $this->filas($item);
        $movimientos = DB::table('movimientos_inventario')->count();

        Event::fake([PedidoActualizado::class]);
        $cerveza['cantidad'] = 8; // +2 por petaco x 2 petacos = 4
        $gaseosa['cantidad'] = 1; // -1 por petaco x 2 petacos = 2
        $this->editar($item, [$cerveza, $gaseosa])->assertOk()->assertJsonPath('message', 'Petaco actualizado.');

        $this->assertSame([[$cerveza['id'], $this->cerveza->id, 8], [$gaseosa['id'], $this->gaseosa->id, 1]], $this->bebidas($item), 'mismos ids');
        $this->assertSame(84, $this->stock($this->botellas));
        $this->assertSame(98, $this->stock($this->latas));
        $this->assertSame($movimientos + 2, DB::table('movimientos_inventario')->count(), 'un movimiento por bebida cambiada');
        $this->assertSame(-4, (int) DB::table('movimientos_inventario')->where('petaco_producto_id', $cerveza['id'])->latest('id')->value('cantidad'));
        $this->assertSame(2, (int) DB::table('movimientos_inventario')->where('petaco_producto_id', $gaseosa['id'])->latest('id')->value('cantidad'));
        $this->assertSame('180000.00', Factura::find($item->factura_id)->monto_total, 'el precio del petaco no cambia');
        Event::assertDispatchedTimes(PedidoActualizado::class, 1);
        $this->assertLibrosCuadran();
    }

    public function test_devolucion_usa_el_factor_registrado_y_no_el_vigente(): void
    {
        $item = $this->pedirPetaco(2, [[$this->ron, 2]]); // 4 rones x factor 2 = 8 tragos
        $this->assertSame(92, $this->stock($this->tragos));
        $this->tragos->update(['descuento_inventario' => 3]); // cambio posterior del factor

        [$ron] = $this->filas($item);
        $ron['cantidad'] = 1; // retira 2 rones: con el factor registrado (2) son 4 tragos, no 6
        $this->editar($item, [$ron])->assertOk();
        $this->assertSame(96, $this->stock($this->tragos));

        // Aumentar descuenta con el factor vigente (venta nueva)
        $ron['cantidad'] = 2; // +2 rones x factor 3 = 6 tragos
        $this->editar($item, [$ron])->assertOk();
        $this->assertSame(90, $this->stock($this->tragos));

        // Retirar la bebida devuelve exactamente lo que registra su libro
        $this->editar($item, [])->assertOk();
        $this->assertSame(100, $this->stock($this->tragos));
        $this->assertSame([], $this->bebidas($item));
        $this->assertLibrosCuadran();
    }

    public function test_cambiar_retirar_y_agregar_bebidas(): void
    {
        $item = $this->pedirPetaco(2, [[$this->cerveza, 6], [$this->gaseosa, 2]]);
        [$cerveza, $gaseosa] = $this->filas($item);

        // Misma fila con otra bebida: se retira la anterior y se agrega la nueva
        $cambiada = ['id' => $gaseosa['id'], 'producto_id' => $this->ron->id, 'cantidad' => 1];
        $this->editar($item, [$cerveza, $cambiada])->assertOk();
        $bebidas = $this->bebidas($item);
        $this->assertSame([$cerveza['id'], $this->cerveza->id, 6], $bebidas[0], 'la cerveza conserva su id');
        $this->assertNotSame($gaseosa['id'], $bebidas[1][0]);
        $this->assertSame([$this->ron->id, 1], [$bebidas[1][1], $bebidas[1][2]]);
        $this->assertSame([88, 100, 96], [$this->stock($this->botellas), $this->stock($this->latas), $this->stock($this->tragos)]);

        // Sin enviar la cerveza (se retira) y con una gaseosa nueva sin id
        $ron = $this->filas($item)[1];
        $this->editar($item, [$ron, ['producto_id' => $this->gaseosa->id, 'cantidad' => 3]])->assertOk();
        $this->assertSame([100, 94, 96], [$this->stock($this->botellas), $this->stock($this->latas), $this->stock($this->tragos)]);
        $this->assertSame($ron['id'], $this->bebidas($item)[0][0]);
        $this->assertLibrosCuadran();
    }

    public function test_bebida_con_trazabilidad_parcial_concilia_sin_inventar_stock(): void
    {
        $item = $this->pedirPetaco(2, [[$this->cerveza, 6]]); // 12 botellas
        [$cerveza] = $this->filas($item);
        // Caso histórico: el libro solo registra 8 de las 12 unidades (4 sin trazabilidad)
        $mov = DB::table('movimientos_inventario')->where('petaco_producto_id', $cerveza['id'])->first();
        DB::table('movimientos_inventario')->where('id', $mov->id)->update(['cantidad' => -8, 'stock_resultante' => $mov->stock_anterior - 8, 'cantidad_producto' => '8.00']);
        DB::table('inventarios')->where('id', $this->botellas->id)->update(['stock_inicial' => 92]);
        DB::table('petaco_productos')->where('id', $cerveza['id'])->update(['cantidad_sin_trazabilidad' => 4, 'estado_trazabilidad' => 'parcial']);

        // 6 -> 4 por petaco: retira 4 unidades, todas sin trazabilidad => conciliación, sin devolver stock
        $cerveza['cantidad'] = 4;
        $this->editar($item, [$cerveza])->assertOk();
        $this->assertSame(92, $this->stock($this->botellas), 'no se inventa stock');
        $conciliacion = DB::table('conciliaciones_inventario')->where('petaco_producto_id', $cerveza['id'])->first();
        $this->assertNotNull($conciliacion);
        $this->assertSame('4.00', (string) $conciliacion->cantidad);
        $this->assertStringContainsString('trazabilidad parcial', $conciliacion->motivo);
        $fila = DB::table('petaco_productos')->where('id', $cerveza['id'])->first();
        $this->assertSame(['0.00', 'completa'], [(string) $fila->cantidad_sin_trazabilidad, $fila->estado_trazabilidad]);

        // 4 -> 2 por petaco: ahora sí son unidades trazadas y se devuelven
        $cerveza['cantidad'] = 2;
        $this->editar($item, [$cerveza])->assertOk();
        $this->assertSame(96, $this->stock($this->botellas));
        $this->assertSame(1, DB::table('conciliaciones_inventario')->count());
        $this->assertLibrosCuadran();
    }

    public function test_inventario_insuficiente_revierte_toda_la_edicion(): void
    {
        $item = $this->pedirPetaco(2, [[$this->cerveza, 6], [$this->gaseosa, 2]]);
        [$cerveza, $gaseosa] = $this->filas($item);
        $antes = $this->bebidas($item);
        $movimientos = DB::table('movimientos_inventario')->count();
        $stocks = [$this->stock($this->botellas), $this->stock($this->latas), $this->stock($this->botellasAgua)];

        // Disminuye la cerveza (válido) y agrega 3 aguas x 2 petacos = 6 > 5 disponibles
        $cerveza['cantidad'] = 2;
        $this->editar($item, [$cerveza, $gaseosa, ['producto_id' => $this->agua->id, 'cantidad' => 3]])
            ->assertStatus(409)->assertJsonPath('codigo', 'inventario_insuficiente');

        $this->assertSame($antes, $this->bebidas($item));
        $this->assertSame($stocks, [$this->stock($this->botellas), $this->stock($this->latas), $this->stock($this->botellasAgua)]);
        $this->assertSame($movimientos, DB::table('movimientos_inventario')->count());
    }

    public function test_identificadores_ajenos_o_repetidos_se_rechazan(): void
    {
        $item = $this->pedirPetaco(1, [[$this->cerveza, 6]]);
        $otraMesa = Mesa::create(['nombre' => 'Mesa 2', 'capacidad' => 4]);
        $ajeno = $this->pedirPetaco(1, [[$this->gaseosa, 2]], $otraMesa);
        $otroPetacoMismaFactura = $this->pedirPetaco(1, [[$this->ron, 1]]);
        [$propia] = $this->filas($item);
        [$deOtraFactura] = $this->filas($ajeno);
        [$deOtroPetaco] = $this->filas($otroPetacoMismaFactura);
        $antes = [$this->bebidas($item), $this->bebidas($ajeno), $this->bebidas($otroPetacoMismaFactura)];

        $this->editar($item, [$propia, $deOtraFactura])->assertStatus(422)->assertJsonValidationErrors('components');
        $this->editar($item, [$propia, $deOtroPetaco])->assertStatus(422);
        $this->editar($item, [$propia, $propia])->assertStatus(422);
        $this->editar($item, [['id' => 999999, 'producto_id' => $this->cerveza->id, 'cantidad' => 1]])->assertStatus(422);

        $this->assertSame($antes, [$this->bebidas($item), $this->bebidas($ajeno), $this->bebidas($otroPetacoMismaFactura)]);
    }

    public function test_validacion_de_productos_y_cantidades(): void
    {
        $item = $this->pedirPetaco(1, [[$this->cerveza, 6]]);
        [$cerveza] = $this->filas($item);
        $otroPetaco = Producto::create(['nombre' => 'Petaco Mini', 'precio' => 40000, 'categoria' => 'petaco']);
        $antes = $this->bebidas($item);

        $this->editar($item, [$cerveza, ['producto_id' => $otroPetaco->id, 'cantidad' => 1]])->assertStatus(422); // petaco dentro de petaco
        $this->editar($item, [$cerveza, ['producto_id' => 999999, 'cantidad' => 1]])->assertStatus(422);       // producto inexistente
        $this->editar($item, [['id' => $cerveza['id'], 'producto_id' => $this->cerveza->id, 'cantidad' => 0]])->assertStatus(422);
        $this->editar($item, [['id' => $cerveza['id'], 'producto_id' => $this->cerveza->id, 'cantidad' => -2]])->assertStatus(422);
        $this->editar($item, [['id' => $cerveza['id'], 'producto_id' => $this->cerveza->id, 'cantidad' => 'x']])->assertStatus(422);
        $this->editar($item, 'texto')->assertStatus(422);
        $this->assertSame($antes, $this->bebidas($item));
        $this->assertSame(94, $this->stock($this->botellas));
    }

    public function test_bebidas_archivadas_se_conservan_pero_no_se_agregan(): void
    {
        $item = $this->pedirPetaco(2, [[$this->cerveza, 6], [$this->gaseosa, 2]]);
        [$cerveza, $gaseosa] = $this->filas($item);
        $this->gaseosa->forceFill(['archivado_at' => now()])->save();

        // Conservarla sin cambios o disminuirla está permitido
        $cerveza['cantidad'] = 5;
        $this->editar($item, [$cerveza, $gaseosa])->assertOk();
        $gaseosa['cantidad'] = 1;
        $this->editar($item, [$cerveza, $gaseosa])->assertOk();
        $this->assertSame(98, $this->stock($this->latas));

        // Aumentarla o agregarla de nuevo no
        $gaseosa['cantidad'] = 3;
        $this->editar($item, [$cerveza, $gaseosa])->assertStatus(409)->assertJsonPath('codigo', 'producto_no_disponible');
        $gaseosa['cantidad'] = 1;
        $this->editar($item, [$cerveza, $gaseosa, ['producto_id' => $this->gaseosa->id, 'cantidad' => 1]])->assertStatus(409);
        $this->assertSame(98, $this->stock($this->latas));
        $this->assertSame(1, PetacoProducto::where('productosxfactura_id', $item->id)->where('producto_id', $this->gaseosa->id)->value('cantidad'));
    }

    public function test_formulario_desactualizado_o_sin_version_se_rechaza(): void
    {
        $item = $this->pedirPetaco(2, [[$this->cerveza, 6]]);
        $vista = EdicionPetaco::version($item);
        [$cerveza] = $this->filas($item);

        // Otro trabajador cambia la cantidad de petacos
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$this->mesa->id}/pedido/item/{$item->id}/update", ['cantidad' => 3])->assertOk();
        $stock = $this->stock($this->botellas);

        $cerveza['cantidad'] = 2;
        $this->editar($item, [$cerveza], ['version' => $vista])->assertStatus(409)->assertJsonPath('codigo', 'pedido_cambiado');
        $this->withHeader('X-Requested-With', 'XMLHttpRequest')->postJson("/admin/mesas/{$this->mesa->id}/pedido/item/{$item->id}/petaco-items",
            ['components' => [$cerveza]])->assertStatus(422)->assertJsonValidationErrors('version');
        $this->assertSame($stock, $this->stock($this->botellas));
        $this->assertSame(6, PetacoProducto::where('productosxfactura_id', $item->id)->value('cantidad'));
    }

    public function test_factura_cobrada_no_se_edita(): void
    {
        $item = $this->pedirPetaco(1, [[$this->cerveza, 6]]);
        $this->cobrarMesa($this->mesa, ['monto_efectivo' => 90000], Factura::find($item->factura_id), [], true)->assertOk();
        [$cerveza] = $this->filas($item);
        $cerveza['cantidad'] = 1;

        $this->editar($item, [$cerveza])->assertForbidden();
        $this->assertSame(6, PetacoProducto::where('productosxfactura_id', $item->id)->value('cantidad'));
        $this->assertSame(94, $this->stock($this->botellas));
    }

    public function test_cantidad_de_petacos_y_bebidas_en_la_misma_operacion(): void
    {
        $item = $this->pedirPetaco(2, [[$this->cerveza, 6]]); // 12
        [$cerveza] = $this->filas($item);

        // 6 -> 4 cervezas por petaco, + 1 gaseosa por petaco, y 2 -> 3 petacos
        $cerveza['cantidad'] = 4;
        $this->editar($item, [$cerveza, ['producto_id' => $this->gaseosa->id, 'cantidad' => 1]], ['cantidad' => 3])->assertOk();

        $this->assertSame(3, (int) $item->fresh()->cantidad);
        $this->assertSame(88, $this->stock($this->botellas), '3 petacos x 4 cervezas');
        $this->assertSame(97, $this->stock($this->latas), '3 petacos x 1 gaseosa');
        $this->assertSame($cerveza['id'], $this->bebidas($item)[0][0]);
        $this->assertSame('270000.00', Factura::find($item->factura_id)->monto_total);

        // Disminuir solo la cantidad de petacos: devuelve la parte de cada bebida
        $this->editar($item, $this->filas($item), ['cantidad' => 1])->assertOk();
        $this->assertSame([96, 99], [$this->stock($this->botellas), $this->stock($this->latas)]);
        $this->editar($item, $this->filas($item), ['cantidad' => 0])->assertStatus(422);
        $this->assertLibrosCuadran();
    }
}
