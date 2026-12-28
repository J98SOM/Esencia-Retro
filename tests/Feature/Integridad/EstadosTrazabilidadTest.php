<?php

namespace Tests\Feature\Integridad;

use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Inventario\Existencias;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 04.1 (corrección): estados de trazabilidad de inventario.
 *
 * - Operaciones nuevas: estado al crear, factor y unidades de producto en cada
 *   movimiento; sin descuento => sin conciliaciones.
 * - Migración correctiva 2026_12_22_100200 sobre una base que ya recibió la
 *   100000 (filas sin estado, como las dejó esa migración): clasificación con
 *   evidencia del libro, sin usar el factor vigente.
 * - Devoluciones parciales y completas sin duplicar devoluciones ni
 *   conciliaciones; stock = suma del libro.
 */
class EstadosTrazabilidadTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private const MIGRACION = 'migrations/2026_12_22_100200_clasifica_estado_trazabilidad_inventario.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->actingAs($this->admin())->post('/admin/caja/apertura', ['trabajador' => 'T', 'monto_inicial' => 0]);
    }

    // ---- Utilidades -----------------------------------------------------------

    private function agregar(Mesa $mesa, array $productos, array $componentes = [])
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => $productos, 'petaco_components' => $componentes]);
    }

    private function borrar(Mesa $mesa, int $itemId)
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')->deleteJson("/admin/mesas/{$mesa->id}/pedido/item/{$itemId}");
    }

    private function cambiar(Mesa $mesa, int $itemId, int $cantidad)
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$itemId}/update", ['cantidad' => $cantidad]);
    }

    private function producto(string $nombre, string $categoria = 'bebidas'): Producto
    {
        return Producto::create(['nombre' => $nombre, 'precio' => 5000, 'categoria' => $categoria]);
    }

    private function insumo(?Producto $p, int $stock, int $factor, string $nombre): Inventario
    {
        $inv = Inventario::create(['producto_id' => $p?->id, 'nombre' => $nombre, 'stock_inicial' => $stock, 'stock_minimo' => 0,
            'unidad_medida' => 'und', 'descuento_inventario' => $factor]);
        Existencias::registrarAlta($inv);  // como el alta web/API: stock = suma del libro

        return $inv;
    }

    private function stock(Inventario $i): int
    {
        return (int) $i->fresh()->stock_inicial;
    }

    private function fila(int $id, string $tabla = 'productosxfactura'): object
    {
        return DB::table($tabla)->where('id', $id)->first();
    }

    private function pedido(?Mesa $mesa, string $tipo = 'pos'): Factura
    {
        return Factura::create(['tipo' => $tipo, 'numero_orden' => (string) random_int(1000, 9999), 'fecha' => now(), 'mesa_id' => $mesa?->id,
            'estatus' => 'pendiente', 'monto_total' => 0, 'cambio' => 0]);
    }

    /** Ítem insertado sin observers ni estado, como quedó después de la migración 100000. */
    private function itemSinEstado(Factura $f, ?Producto $p, int $cantidad, int $sinTraza, string $creado, ?string $descripcion = null): int
    {
        return DB::table('productosxfactura')->insertGetId(['factura_id' => $f->id, 'producto_id' => $p?->id, 'cantidad' => $cantidad,
            'cantidad_sin_trazabilidad' => $sinTraza, 'precio_unitario' => 5000, 'descripcion' => $descripcion ?? $p?->nombre,
            'created_at' => $creado, 'updated_at' => $creado]);
    }

    private function bebidaSinEstado(int $itemId, Producto $p, int $cantidad, int $sinTraza, string $creado): int
    {
        return DB::table('petaco_productos')->insertGetId(['productosxfactura_id' => $itemId, 'producto_id' => $p->id, 'cantidad' => $cantidad,
            'cantidad_sin_trazabilidad' => $sinTraza, 'created_at' => $creado, 'updated_at' => $creado]);
    }

    /** Movimiento escrito por el libro de la etapa 04 (descuenta también el stock, como entonces). */
    private function movimiento04(Inventario $inv, int $cantidad, string $motivo, int $itemId, ?int $bebidaId, string $fecha): void
    {
        DB::table('inventarios')->where('id', $inv->id)->increment('stock_inicial', $cantidad);
        DB::table('movimientos_inventario')->insert(['inventario_id' => $inv->id, 'producto_id' => $inv->producto_id, 'productosxfactura_id' => $itemId,
            'petaco_producto_id' => $bebidaId, 'cantidad' => $cantidad, 'tipo' => $cantidad < 0 ? 'venta' : 'devolucion', 'motivo' => $motivo, 'created_at' => $fecha]);
    }

    /** Saldo inicial de la migración 100000 (marca el corte); cantidad 0 para no alterar el libro. */
    private function corte(Inventario $inv, string $fecha): void
    {
        DB::table('movimientos_inventario')->insert(['inventario_id' => $inv->id, 'producto_id' => $inv->producto_id, 'cantidad' => 0,
            'tipo' => 'saldo_inicial', 'stock_resultante' => $inv->fresh()->stock_inicial, 'motivo' => 'Saldo al iniciar el libro de movimientos', 'created_at' => $fecha]);
    }

    private function clasificar(): array
    {
        return (require database_path(self::MIGRACION))->clasificar();
    }

    private function libroConsistente(): void
    {
        Artisan::call('auditoria:integridad');
        $this->assertMatchesRegularExpression('/Insumos cuyo stock no coincide con su libro de movimientos\s*\|\s*0/', Artisan::output());
    }

    // ---- Operaciones nuevas ---------------------------------------------------

    public function test_operacion_nueva_registra_estado_factor_y_unidades_de_producto(): void
    {
        $mesa = $this->mesaNormal();
        $ron = $this->producto('Ron');
        $inv = $this->insumo($ron, 100, 2, 'Ron ml');

        $this->agregar($mesa, [$ron->id => 3])->assertOk();
        $item = ProductoXFactura::where('producto_id', $ron->id)->firstOrFail();

        $this->assertSame('completa', $this->fila($item->id)->estado_trazabilidad);
        $mov = DB::table('movimientos_inventario')->where('productosxfactura_id', $item->id)->first();
        $this->assertSame(-6, (int) $mov->cantidad);
        $this->assertSame(2, (int) $mov->factor);
        $this->assertSame('3.00', (string) $mov->cantidad_producto);

        // Cambiar el factor después no afecta lo devuelto: se devuelve lo registrado
        $inv->update(['descuento_inventario' => 7]);
        $this->borrar($mesa, $item->id)->assertOk();
        $this->assertSame(100, $this->stock($inv));
        $this->libroConsistente();
    }

    public function test_producto_nuevo_sin_insumo_queda_sin_descuento_y_no_concilia(): void
    {
        $mesa = $this->mesaNormal();
        $hamburguesa = $this->producto('Hamburguesa', 'comida');
        $this->agregar($mesa, [$hamburguesa->id => 4])->assertOk();
        $itemId = ProductoXFactura::where('producto_id', $hamburguesa->id)->value('id');
        $this->assertSame('sin_descuento', $this->fila($itemId)->estado_trazabilidad);

        // Se vincula un insumo después: retirar no devuelve ni concilia
        $pan = $this->insumo($hamburguesa, 20, 1, 'Pan');
        $this->cambiar($mesa, $itemId, 2)->assertOk();
        $this->borrar($mesa, $itemId)->assertOk();

        $this->assertSame(20, $this->stock($pan));
        $this->assertSame(0, DB::table('conciliaciones_inventario')->count());
        $this->libroConsistente();
    }

    public function test_producto_con_factor_cero_queda_sin_descuento_y_pasa_a_completa_al_descontar(): void
    {
        $mesa = $this->mesaNormal();
        $coctel = $this->producto('Coctel');
        $ginebra = $this->insumo($coctel, 30, 0, 'Ginebra');
        $this->agregar($mesa, [$coctel->id => 2])->assertOk();
        $itemId = ProductoXFactura::where('producto_id', $coctel->id)->value('id');
        $this->assertSame('sin_descuento', $this->fila($itemId)->estado_trazabilidad);

        // Con factor 3, dos unidades más sí descuentan: el libro sigue siendo completo
        $ginebra->update(['descuento_inventario' => 3]);
        $this->agregar($mesa, [$coctel->id => 2])->assertOk();
        $this->assertSame(24, $this->stock($ginebra));
        $this->assertSame('completa', $this->fila($itemId)->estado_trazabilidad);

        // Retirar 2 de 4 (etapa 05.1): primero salen las 2 unidades que nunca descontaron
        // (nada que devolver); retirar el resto devuelve el lote con factor 3 (6)
        $this->cambiar($mesa, $itemId, 2)->assertOk();
        $this->assertSame(24, $this->stock($ginebra));
        $this->borrar($mesa, $itemId)->assertOk();
        $this->assertSame(30, $this->stock($ginebra));
        $this->assertSame(0, DB::table('conciliaciones_inventario')->count());
        $this->libroConsistente();
    }

    public function test_petaco_principal_por_componentes_y_bebidas_con_estado_propio(): void
    {
        $mesa = $this->mesaNormal();
        $petaco = $this->producto('Petaco', 'petaco');
        $gaseosa = $this->producto('Gaseosa');
        $agua = $this->producto('Agua');
        $lata = $this->insumo($gaseosa, 40, 1, 'Lata');
        $this->agregar($mesa, [$petaco->id => 2], [$petaco->id => [
            ['producto_id' => $gaseosa->id, 'cantidad' => 3], ['producto_id' => $agua->id, 'cantidad' => 1],
        ]])->assertOk();

        $item = ProductoXFactura::where('producto_id', $petaco->id)->firstOrFail();
        $principal = $this->fila($item->id);
        $this->assertSame('por_componentes', $principal->estado_trazabilidad);
        $this->assertSame('0.00', (string) $principal->cantidad_sin_trazabilidad);
        $this->assertSame('completa', DB::table('petaco_productos')->where('producto_id', $gaseosa->id)->value('estado_trazabilidad'));
        $this->assertSame('sin_descuento', DB::table('petaco_productos')->where('producto_id', $agua->id)->value('estado_trazabilidad'));
        $this->assertSame(34, $this->stock($lata));

        Artisan::call('auditoria:integridad');
        $this->assertMatchesRegularExpression('/Pedidos pendientes con unidades sin trazabilidad \(histórica, parcial o indeterminada\)\s*\|\s*0/', Artisan::output());

        $this->borrar($mesa, $item->id)->assertOk();
        $this->assertSame(40, $this->stock($lata));
        $this->assertSame(0, DB::table('conciliaciones_inventario')->count());
    }

    public function test_concepto_personalizado_de_alquiler_no_concilia_al_editar(): void
    {
        $vino = $this->producto('Vino');
        $botella = $this->insumo($vino, 50, 1, 'Botella vino');
        $alquiler = fn (string $ruta, array $extra) => $this->postJson($ruta, ['invoice' => $extra + [
            'fecha' => '2026-12-24', 'cliente' => ['nombre' => 'Cliente', 'nit' => '123'], 'medio_pago' => 'transferencia',
            'items' => [['desc' => 'Alquiler salón 4 horas', 'cant' => 1, 'precio' => 350000, 'producto_id' => null],
                ['desc' => 'Vino', 'cant' => 2, 'precio' => 40000, 'producto_id' => $vino->id]],
            'total' => 430000,
        ]]);

        $id = $alquiler('/admin/alquiler/store', [])->assertCreated()->json('factura_id');
        $concepto = ProductoXFactura::where('factura_id', $id)->whereNull('producto_id')->firstOrFail();
        $this->assertSame('sin_descuento', $this->fila($concepto->id)->estado_trazabilidad);
        $this->assertSame(48, $this->stock($botella));

        // Ediciones sin identificador de línea (cliente antiguo): las líneas se
        // reemplazan y el concepto nunca genera conciliaciones
        $revision = fn () => (int) DB::table('facturas')->where('id', $id)->value('revision');
        $alquiler('/admin/alquiler/update', ['factura_id' => $id, 'revision' => $revision()])->assertOk();
        $alquiler('/admin/alquiler/update', ['factura_id' => $id, 'revision' => $revision()])->assertOk();

        $this->assertSame(0, DB::table('conciliaciones_inventario')->count());
        $this->assertSame(48, $this->stock($botella));
        $this->libroConsistente();
    }

    // ---- Migración correctiva sobre una base que ya recibió la 100000 ---------

    public function test_clasificacion_sobre_base_que_ya_recibio_la_etapa_041(): void
    {
        $antes = now()->subDays(3)->format('Y-m-d H:i:s');      // ventas anteriores al libro
        $libro04 = now()->subDays(2)->format('Y-m-d H:i:s');    // movimientos del libro de la etapa 04
        $corte = now()->subDay()->format('Y-m-d H:i:s');        // migración 100000 (saldo inicial)
        $despues = now()->subHour()->format('Y-m-d H:i:s');     // operaciones con el código 04.1

        $cerveza = $this->producto('Cerveza');
        $sinInsumo = $this->producto('Empanada', 'comida');
        $petaco = $this->producto('Petaco', 'petaco');
        $gaseosa = $this->producto('Gaseosa');
        $botella = $this->insumo($cerveza, 200, 1, 'Botella');
        $lata = $this->insumo($gaseosa, 200, 1, 'Lata');
        $this->corte($botella, $corte);
        $pos = $this->pedido($this->mesaNormal());
        $evento = $this->pedido(null, 'evento');

        // Ítems (valores de cantidad_sin_trazabilidad tal como los dejó la 100000)
        $historico = $this->itemSinEstado($pos, $cerveza, 3, 3, $antes);
        $parcial = $this->itemSinEstado($pos, $cerveza, 5, 0, $antes);
        $this->movimiento04($botella, -2, 'Cantidad aumentada', $parcial, null, $libro04);
        $completo04 = $this->itemSinEstado($pos, $cerveza, 2, 0, $libro04);
        $this->movimiento04($botella, -2, 'Ítem agregado', $completo04, null, $libro04);
        $posteriorSinDescuento = $this->itemSinEstado($pos, $sinInsumo, 2, 0, $despues);
        $anteriorSinInsumo = $this->itemSinEstado($pos, $sinInsumo, 2, 2, $antes);
        $conceptoOEliminado = $this->itemSinEstado($evento, null, 1, 1, $antes, 'Decoración');
        $eliminadoPos = $this->itemSinEstado($pos, null, 2, 2, $antes, null);
        // Histórico ampliado con el código 04.1: quedaba 1 sin traza exacta y 2 trazadas después del corte
        $ampliado = $this->itemSinEstado($pos, $cerveza, 3, 1, $antes);
        $this->movimiento04($botella, -2, 'Cantidad aumentada', $ampliado, null, $despues);

        // Petaco anterior al libro con una bebida histórica, una del libro 04 y una solo con aumentos
        $petacoItem = $this->itemSinEstado($pos, $petaco, 2, 2, $antes);
        $bebidaHistorica = $this->bebidaSinEstado($petacoItem, $gaseosa, 3, 6, $antes);
        $bebidaReciente = $this->bebidaSinEstado($petacoItem, $gaseosa, 1, 0, $libro04);
        $this->movimiento04($lata, -2, 'Bebida de petaco', $petacoItem, $bebidaReciente, $libro04);
        $bebidaAumentada = $this->bebidaSinEstado($petacoItem, $gaseosa, 2, 0, $antes);
        $this->movimiento04($lata, -2, 'Petacos aumentados', $petacoItem, $bebidaAumentada, $libro04);

        $movimientos = DB::table('movimientos_inventario')->orderBy('id')->get()->toArray();
        $stock = [$this->stock($botella), $this->stock($lata)];

        $conteo = $this->clasificar();

        $esperado = [
            $historico => ['historica', '3.00'],
            $parcial => ['parcial', '5.00'],
            $completo04 => ['completa', '0.00'],
            $posteriorSinDescuento => ['sin_descuento', '0.00'],
            $anteriorSinInsumo => ['indeterminada', '2.00'],
            $conceptoOEliminado => ['indeterminada', '1.00'],
            $eliminadoPos => ['indeterminada', '2.00'],
            $ampliado => ['parcial', '1.00'],
            $petacoItem => ['por_componentes', '0.00'],
        ];
        foreach ($esperado as $id => [$estado, $sinTraza]) {
            $fila = $this->fila($id);
            $this->assertSame([$estado, $sinTraza], [$fila->estado_trazabilidad, (string) $fila->cantidad_sin_trazabilidad], "Ítem {$id}");
        }
        $this->assertStringContainsString('concepto personalizado de alquiler o un producto eliminado', $this->fila($conceptoOEliminado)->detalle_trazabilidad);
        $this->assertStringContainsString('posible producto eliminado', $this->fila($eliminadoPos)->detalle_trazabilidad);
        $this->assertStringContainsString('2 unidades de insumo', $this->fila($parcial)->detalle_trazabilidad);

        foreach ([$bebidaHistorica => ['historica', '6.00'], $bebidaReciente => ['completa', '0.00'], $bebidaAumentada => ['parcial', '4.00']] as $id => [$estado, $sinTraza]) {
            $fila = $this->fila($id, 'petaco_productos');
            $this->assertSame([$estado, $sinTraza], [$fila->estado_trazabilidad, (string) $fila->cantidad_sin_trazabilidad], "Bebida {$id}");
        }
        $this->assertSame(9, array_sum($conteo['productosxfactura']));

        // El libro y el stock no cambian; repetir la clasificación no hace nada
        $this->assertEquals($movimientos, DB::table('movimientos_inventario')->orderBy('id')->get()->toArray());
        $this->assertSame($stock, [$this->stock($botella), $this->stock($lata)]);
        $this->assertSame(['productosxfactura' => [], 'petaco_productos' => []], $this->clasificar());
        $this->libroConsistente();
    }

    public function test_sin_corte_registrado_se_usa_solo_la_evidencia_del_libro(): void
    {
        // Actualización desde Production: el libro y la 100000 llegan juntos y no hay insumos
        $p = $this->producto('Cerveza');
        $f = $this->pedido($this->mesaNormal());
        $item = $this->itemSinEstado($f, $p, 2, 2, now()->subDays(5)->format('Y-m-d H:i:s'));

        $this->clasificar();

        $this->assertSame(['indeterminada', '2.00'], [$this->fila($item)->estado_trazabilidad, (string) $this->fila($item)->cantidad_sin_trazabilidad]);
    }

    // ---- Devoluciones parciales y completas tras la clasificación ------------

    public function test_historial_parcial_devuelve_solo_lo_registrado_y_concilia_lo_indeterminado(): void
    {
        $cerveza = $this->producto('Cerveza');
        $botella = $this->insumo($cerveza, 100, 1, 'Botella');
        $this->corte($botella, now()->subDay()->format('Y-m-d H:i:s'));
        $mesa = $this->mesaNormal();
        $f = $this->pedido($mesa);
        // 3 unidades anteriores al libro + 2 descontadas por el libro 04 (factor de entonces desconocido)
        $itemId = $this->itemSinEstado($f, $cerveza, 5, 0, now()->subDays(3)->format('Y-m-d H:i:s'));
        $this->movimiento04($botella, -2, 'Cantidad aumentada', $itemId, null, now()->subDays(2)->format('Y-m-d H:i:s'));
        $this->clasificar();
        $this->assertSame(98, $this->stock($botella));

        // Retiro parcial: no se puede justificar ninguna devolución
        $this->cambiar($mesa, $itemId, 3)->assertOk();
        $this->assertSame(98, $this->stock($botella));
        $this->assertSame(['parcial', '3.00'], [$this->fila($itemId)->estado_trazabilidad, (string) $this->fila($itemId)->cantidad_sin_trazabilidad]);

        // Retiro completo: se devuelve exactamente lo registrado (2) y se concilia el resto (3)
        $this->borrar($mesa, $itemId)->assertOk();
        $this->assertSame(100, $this->stock($botella));
        $conciliaciones = DB::table('conciliaciones_inventario')->orderBy('id')->get();
        $this->assertSame(['2.00', '3.00'], $conciliaciones->pluck('cantidad')->map(fn ($c) => (string) $c)->all());
        $this->assertStringContainsString('trazabilidad parcial', $conciliaciones[0]->motivo);
        $this->assertSame(0, (int) DB::table('movimientos_inventario')->where('productosxfactura_id', $itemId)->sum('cantidad'));
        $this->assertSame(1, DB::table('movimientos_inventario')->where('productosxfactura_id', $itemId)->where('tipo', 'devolucion')->count());
        $this->libroConsistente();
    }

    public function test_productos_eliminados_historicamente(): void
    {
        $cerveza = $this->producto('Cerveza');
        $botella = $this->insumo($cerveza, 100, 1, 'Botella');
        $this->corte($botella, now()->subDay()->format('Y-m-d H:i:s'));
        $mesa = $this->mesaNormal();
        $f = $this->pedido($mesa);
        // a) sin producto y sin movimientos: indeterminada; b) producto eliminado después de venderse con el libro 04
        $sinProducto = $this->itemSinEstado($f, null, 2, 2, now()->subDays(3)->format('Y-m-d H:i:s'));
        $eliminado = $this->itemSinEstado($f, null, 1, 0, now()->subDays(2)->format('Y-m-d H:i:s'));
        $this->movimiento04($botella, -1, 'Ítem agregado', $eliminado, null, now()->subDays(2)->format('Y-m-d H:i:s'));
        $this->clasificar();
        $this->assertSame('indeterminada', $this->fila($sinProducto)->estado_trazabilidad);
        $this->assertSame('completa', $this->fila($eliminado)->estado_trazabilidad);

        $this->borrar($mesa, $sinProducto)->assertOk();
        $this->borrar($mesa, $eliminado)->assertOk();

        // a) una conciliación sin devolución; b) devuelve lo registrado al insumo
        $this->assertSame(100, $this->stock($botella));
        $conciliacion = DB::table('conciliaciones_inventario')->sole();
        $this->assertSame('2.00', (string) $conciliacion->cantidad);
        $this->assertNull($conciliacion->producto_id);
        $this->assertStringContainsString('no se puede determinar si estas unidades descontaron', $conciliacion->motivo);
        $this->libroConsistente();
    }

    public function test_conciliaciones_no_se_repiten_para_las_mismas_unidades(): void
    {
        $cerveza = $this->producto('Cerveza');
        $botella = $this->insumo($cerveza, 100, 1, 'Botella');
        $this->corte($botella, now()->subDay()->format('Y-m-d H:i:s'));
        $mesa = $this->mesaNormal();
        $itemId = $this->itemSinEstado($this->pedido($mesa), $cerveza, 4, 4, now()->subDays(3)->format('Y-m-d H:i:s'));
        $this->clasificar();

        $this->cambiar($mesa, $itemId, 3)->assertOk();
        $this->cambiar($mesa, $itemId, 1)->assertOk();
        $this->borrar($mesa, $itemId)->assertOk();
        $this->borrar($mesa, $itemId)->assertNotFound();

        // 1 + 2 + 1 = las 4 unidades, una sola vez cada una
        $this->assertSame(['1.00', '2.00', '1.00'], DB::table('conciliaciones_inventario')->orderBy('id')->pluck('cantidad')->map(fn ($c) => (string) $c)->all());
        $this->assertSame(100, $this->stock($botella));

        // Alquiler histórico sin producto: una sola conciliación aunque se edite varias veces
        $evento = $this->pedido(null, 'evento');
        $this->itemSinEstado($evento, null, 1, 1, now()->subDays(3)->format('Y-m-d H:i:s'), 'Decoración');
        $this->clasificar();
        foreach ([1, 2] as $_) {
            $this->postJson('/admin/alquiler/update', ['invoice' => ['factura_id' => $evento->id, 'estatus' => 'pendiente', 'total' => 90000,
                'revision' => (int) DB::table('facturas')->where('id', $evento->id)->value('revision'),
                'items' => [['desc' => 'Decoración', 'cant' => 1, 'precio' => 90000, 'producto_id' => null]]]])->assertOk();
        }
        $this->assertSame(1, DB::table('conciliaciones_inventario')->where('factura_id', $evento->id)->count());
        $this->assertSame('sin_descuento', ProductoXFactura::where('factura_id', $evento->id)->value('estado_trazabilidad'));
        $this->libroConsistente();
    }

    public function test_petaco_historico_y_reciente_tras_la_clasificacion(): void
    {
        $petaco = $this->producto('Petaco', 'petaco');
        $gaseosa = $this->producto('Gaseosa');
        $lata = $this->insumo($gaseosa, 100, 1, 'Lata');
        $this->corte($lata, now()->subDay()->format('Y-m-d H:i:s'));
        $mesa = $this->mesaNormal();
        $itemId = $this->itemSinEstado($this->pedido($mesa), $petaco, 2, 2, now()->subDays(3)->format('Y-m-d H:i:s'));
        $historica = $this->bebidaSinEstado($itemId, $gaseosa, 2, 4, now()->subDays(3)->format('Y-m-d H:i:s'));
        $reciente = $this->bebidaSinEstado($itemId, $gaseosa, 1, 0, now()->subDays(2)->format('Y-m-d H:i:s'));
        $this->movimiento04($lata, -2, 'Bebida de petaco', $itemId, $reciente, now()->subDays(2)->format('Y-m-d H:i:s'));
        $this->clasificar();
        $this->assertSame(98, $this->stock($lata));

        // 2 -> 1 petaco: la histórica concilia 2; la reciente devuelve 1
        $this->cambiar($mesa, $itemId, 1)->assertOk();
        $this->assertSame(99, $this->stock($lata));
        $this->assertSame('2.00', (string) $this->fila($historica, 'petaco_productos')->cantidad_sin_trazabilidad);

        // Eliminar: la histórica concilia sus 2 restantes; la reciente devuelve 1
        $this->borrar($mesa, $itemId)->assertOk();
        $this->assertSame(100, $this->stock($lata));
        $this->assertSame(0, PetacoProducto::count());
        $this->assertSame(['2.00', '2.00'], DB::table('conciliaciones_inventario')->orderBy('id')->pluck('cantidad')->map(fn ($c) => (string) $c)->all());
        $this->assertSame([], DB::table('conciliaciones_inventario')->whereNull('petaco_producto_id')->pluck('id')->all(), 'El ítem principal no concilia');
        $this->libroConsistente();
    }
}
