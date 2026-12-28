<?php

namespace Tests\Feature\Descuentos;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\MetodoPago;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Models\Promocion;
use App\Support\Caja\Arqueo;
use App\Support\Descuentos\GestionPromociones;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3.1: descuentos aplicados por el servidor en pedidos de mesa, unidades
 * nuevas, petacos y ventas directas; precios históricos fijados por unidad;
 * recibos, reportes, cierres, reintentos, mesas administrativas y alquileres.
 */
class VentasConPromocionesTest extends TestCase
{
    use ConPromociones, ConUsuariosPorRol, RefreshDatabase;

    private Producto $mojito;

    private Producto $cerveza;

    private Producto $petaco;

    private Inventario $ron;

    private Inventario $botellas;

    private AperturaCaja $turno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->mojito = Producto::create(['nombre' => 'Mojito', 'precio' => 30000, 'categoria' => 'Cocteles']);
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'Bebidas']);
        $this->petaco = Producto::create(['nombre' => 'Petaco Fiesta', 'precio' => 90000, 'categoria' => 'petaco']);
        $this->ron = Inventario::create(['producto_id' => $this->mojito->id, 'nombre' => 'Ron', 'stock_inicial' => 100,
            'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->botellas = Inventario::create(['producto_id' => $this->cerveza->id, 'nombre' => 'Botella', 'stock_inicial' => 200,
            'stock_minimo' => 1, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        $this->enBogota('2026-12-29 20:00'); // martes
        $this->turno = $this->abrirCaja();
    }

    // ---- utilidades ---------------------------------------------------------------

    private function martesMojito(array $extra = []): Promocion
    {
        return $this->promocion($extra + ['nombre' => 'Martes de mojitos', 'porcentaje' => '5', 'dias_semana' => [2],
            'alcance' => Promocion::PRODUCTOS, 'productos' => [$this->mojito->id]]);
    }

    private function agregar(Mesa $mesa, array $productos, array $extra = [])
    {
        return $this->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => $productos] + $extra);
    }

    private function pedidoDe(Mesa $mesa): Factura
    {
        return Factura::where('mesa_id', $mesa->id)->where('tipo', 'pos')->latest('id')->firstOrFail();
    }

    private function lineas(Factura $factura)
    {
        return ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get();
    }

    private function snapshot(ProductoXFactura $l): array
    {
        $l->refresh();

        return [(int) $l->cantidad, (string) $l->getRawOriginal('precio_unitario'), $l->getRawOriginal('precio_original'),
            $l->promocion_nombre, $l->getRawOriginal('descuento_porcentaje'), $l->getRawOriginal('descuento_unitario')];
    }

    private function vender(array $invoice, ?string $clave = null)
    {
        return $this->postJson('/admin/caja/ventas', ['invoice' => $invoice + ['turno_id' => $this->turno->id]], ['Idempotency-Key' => $clave ?? $this->claveUnica()]);
    }

    // ---- 6. Precios históricos por unidad --------------------------------------------

    public function test_ejemplo_martes_y_miercoles_de_mojitos(): void
    {
        $this->martesMojito();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->mesero());

        // Martes: 2 mojitos de $30.000 con 5 % = $57.000
        $this->agregar($mesa, [$this->mojito->id => 2], ['precios_esperados' => [$this->mojito->id => '28500.00']])->assertOk();
        $factura = $this->pedidoDe($mesa);
        [$martes] = $this->lineas($factura)->all();
        $this->assertSame([2, '28500.00', '30000.00', 'Martes de mojitos', '5.00', '1500.00'], $this->snapshot($martes));
        $this->assertSame('57000.00', $factura->fresh()->monto_total);

        // Miércoles: otro mojito sin descuento = $30.000, en una línea aparte
        $this->enBogota('2026-12-30 13:00');
        $this->agregar($mesa, [$this->mojito->id => 1])->assertOk();
        [$martes, $miercoles] = $this->lineas($factura)->all();
        $this->assertSame([2, '28500.00', '30000.00', 'Martes de mojitos', '5.00', '1500.00'], $this->snapshot($martes), 'los anteriores no cambian');
        $this->assertSame([1, '30000.00', '30000.00', null, null, null], $this->snapshot($miercoles));
        $this->assertSame('87000.00', $factura->fresh()->monto_total, 'total del pedido = 57.000 + 30.000');

        // La promoción editada o archivada después no cambia lo registrado
        $promo = Promocion::firstOrFail();
        GestionPromociones::actualizar($promo->id, ['nombre' => 'Renombrada', 'modalidad' => 'semanal', 'porcentaje' => '50', 'alcance' => 'todos', 'dias_semana' => [2]], $promo->version, $this->admin());
        GestionPromociones::archivar($promo->id, $promo->fresh()->version, $this->admin());
        $this->assertSame([2, '28500.00', '30000.00', 'Martes de mojitos', '5.00', '1500.00'], $this->snapshot($martes));

        // El cobro no recalcula promociones: cobra lo registrado
        $this->actingAs($this->cocina())->postJson("/admin/mesas/{$mesa->id}/checkout/pay", [
            'factura_id' => $factura->id, 'monto_efectivo' => '87000', 'monto_tarjeta' => 0, 'monto_qr' => 0, 'total_esperado' => '87000.00',
            'turno_id' => $this->turno->id, 'idempotency_key' => $this->claveUnica(),
        ])->assertOk();
        $this->assertSame(['87000.00', 'pagado'], [$factura->fresh()->monto_total, $factura->fresh()->estatus]);
        $this->assertSame(3, 100 - (int) $this->ron->fresh()->stock_inicial, 'inventario: 3 unidades, sin efecto del descuento');
    }

    public function test_aumento_desde_la_edicion_usa_el_precio_vigente_en_una_linea_aparte(): void
    {
        $this->martesMojito();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->mesero());
        $this->agregar($mesa, [$this->mojito->id => 2])->assertOk();
        $factura = $this->pedidoDe($mesa);
        [$linea] = $this->lineas($factura)->all();

        // Mismo día y misma promoción: el ítem pendiente se aumenta
        $this->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$linea->id}/update", ['cantidad' => 3, 'precio_esperado' => '28500'], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertJsonPath('message', 'Cantidad actualizada.');
        $this->assertCount(1, $this->lineas($factura));
        $this->assertSame(3, (int) $linea->fresh()->cantidad);

        // La pantalla del pedido informa el precio de las unidades adicionales
        $this->enBogota('2026-12-30 09:00');
        $this->get("/admin/mesas/{$mesa->id}/pedido")->assertOk()
            ->assertSee('Unidades adicionales hoy: $30.000')
            ->assertSee('name="precio_esperado" value="30000.00"', false);

        // Formulario abierto el martes y confirmado el miércoles: se rechaza sin cambios
        $this->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$linea->id}/update", ['cantidad' => 4, 'precio_esperado' => '28500.00'], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertStatus(409)->assertJsonPath('codigo', 'precio_cambiado');
        $this->assertCount(1, $this->lineas($factura));
        $this->assertSame(97, (int) $this->ron->fresh()->stock_inicial);

        // Con el precio informado: línea nueva pendiente a $30.000; la anterior conserva el suyo
        $this->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$linea->id}/update", ['cantidad' => 5, 'precio_esperado' => '30000.00'], ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->assertJsonPath('message', 'Se agregaron 2 unidades nuevas en una línea pendiente aparte, a $30.000 c/u (precio vigente); las unidades ya registradas conservan su precio.');
        [$original, $nueva] = $this->lineas($factura)->all();
        $this->assertSame([3, '28500.00', '30000.00', 'Martes de mojitos', '5.00', '1500.00'], $this->snapshot($original));
        $this->assertSame([2, '30000.00', '30000.00', null, null, null], $this->snapshot($nueva));
        $this->assertSame('145500.00', $factura->fresh()->monto_total);
        $this->assertSame(95, (int) $this->ron->fresh()->stock_inicial);
    }

    public function test_no_se_acumulan_lineas_con_distinta_promocion_aunque_el_precio_final_coincida(): void
    {
        $a = $this->martesMojito(['nombre' => 'Promo A', 'porcentaje' => '10']);
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->mojito->id => 1])->assertOk();
        $this->agregar($mesa, [$this->mojito->id => 1])->assertOk();
        $factura = $this->pedidoDe($mesa);
        $this->assertCount(1, $this->lineas($factura), 'misma promoción: se acumula');

        GestionPromociones::archivar($a->id, $a->version, $this->admin());
        $this->martesMojito(['nombre' => 'Promo B', 'porcentaje' => '10']);
        $this->agregar($mesa, [$this->mojito->id => 1])->assertOk();
        $lineas = $this->lineas($factura);
        $this->assertCount(2, $lineas);
        $this->assertSame(['27000.00', '27000.00'], $lineas->map(fn ($l) => (string) $l->getRawOriginal('precio_unitario'))->all());
        $this->assertSame(['Promo A', 'Promo B'], $lineas->pluck('promocion_nombre')->all());
        $this->assertSame([2, 1], $lineas->map(fn ($l) => (int) $l->cantidad)->all());
    }

    public function test_pedido_abierto_cuando_termina_la_promocion(): void
    {
        $this->martesMojito();
        $mesa = $this->mesaNormal();
        $this->enBogota('2026-12-29 23:50');
        $this->actingAs($this->mesero());
        $this->agregar($mesa, [$this->mojito->id => 2])->assertOk();
        $factura = $this->pedidoDe($mesa);

        // Pasada la medianoche: menú y precio de unidades nuevas sin promoción; lo registrado igual
        $this->enBogota('2026-12-30 00:10');
        $this->agregar($mesa, [$this->mojito->id => 1], ['precios_esperados' => [$this->mojito->id => '28500.00']])
            ->assertStatus(409)->assertJsonPath('codigo', 'precio_cambiado');
        $this->assertCount(1, $this->lineas($factura), 'adición con el precio de ayer: rechazada sin cambios');
        $this->assertSame('57000.00', $factura->fresh()->monto_total);

        $this->actingAs($this->cocina())->get("/admin/mesas/{$mesa->id}/checkout")->assertOk()
            ->assertSee('Total ahorrado')->assertSee('$3.000')->assertSee('Martes de mojitos');
    }

    // ---- 5. Petacos ----------------------------------------------------------------

    public function test_petaco_recibe_solo_el_descuento_del_producto_principal(): void
    {
        $this->promocion(['nombre' => 'Petacos martes', 'porcentaje' => '20', 'dias_semana' => [2], 'alcance' => Promocion::CATEGORIAS, 'categorias' => ['petaco']]);
        $this->promocion(['nombre' => 'Cerveza martes', 'porcentaje' => '50', 'dias_semana' => [2], 'alcance' => Promocion::PRODUCTOS, 'productos' => [$this->cerveza->id]]);
        $mesa = $this->mesaNormal();
        $this->actingAs($this->mesero());
        $this->agregar($mesa, [$this->petaco->id => 2], ['petaco_components' => [$this->petaco->id => [['producto_id' => $this->cerveza->id, 'cantidad' => 6]]]])->assertOk();
        $factura = $this->pedidoDe($mesa);
        [$linea] = $this->lineas($factura)->all();

        $this->assertSame([2, '72000.00', '90000.00', 'Petacos martes', '20.00', '18000.00'], $this->snapshot($linea));
        $this->assertSame('144000.00', $factura->fresh()->monto_total, 'las bebidas no suman precio ni descuento propio');
        $this->assertSame(1, PetacoProducto::where('productosxfactura_id', $linea->id)->count());
        $this->assertSame(188, (int) $this->botellas->fresh()->stock_inicial, '2 petacos x 6 cervezas: inventario exacto');
        $this->assertSame(-12, (int) DB::table('movimientos_inventario')->where('inventario_id', $this->botellas->id)->sum('cantidad'));

        // Más petacos otro día: línea nueva pendiente a precio vigente con la misma composición
        $this->enBogota('2026-12-30 10:00');
        $this->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$linea->id}/update", ['cantidad' => 3], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        [$linea, $nueva] = $this->lineas($factura)->all();
        $this->assertSame([1, '90000.00', '90000.00', null, null, null], $this->snapshot($nueva));
        $this->assertSame([[(int) $this->cerveza->id, 6]], PetacoProducto::where('productosxfactura_id', $nueva->id)->get()->map(fn ($c) => [(int) $c->producto_id, (int) $c->cantidad])->all());
        $this->assertSame(182, (int) $this->botellas->fresh()->stock_inicial);
        $this->assertSame('234000.00', $factura->fresh()->monto_total);
    }

    // ---- Caja POS ---------------------------------------------------------------------

    public function test_venta_directa_con_promocion_y_pago_mixto(): void
    {
        $this->martesMojito(['porcentaje' => '10']);
        $this->actingAs($this->cocina());
        $this->assertSame(1, preg_match('#<script type="application/json" id="caja-config">(.*?)</script>#s', $this->get('/admin/caja')->assertOk()->getContent(), $m));
        $catalogo = collect(json_decode($m[1], true, flags: JSON_THROW_ON_ERROR)['catalogo']);
        $mojito = $catalogo->firstWhere('id', $this->mojito->id);
        $this->assertSame(['27000.00', '30000.00', '10.00', 'Martes de mojitos'], [$mojito['precio'], $mojito['precio_original'], $mojito['porcentaje'], $mojito['promocion']]);
        $this->assertArrayNotHasKey('porcentaje', $catalogo->firstWhere('id', $this->cerveza->id), 'sin promoción: misma forma de siempre');

        // 2 mojitos (27.000) + 1 cerveza (8.000) = 62.000: 30.000 tarjeta + 40.000 efectivo (cambio 8.000)
        $r = $this->vender([
            'items' => [['producto_id' => $this->mojito->id, 'cantidad' => 2, 'precio_esperado' => '27000.00'], ['producto_id' => $this->cerveza->id, 'cantidad' => 1, 'precio_esperado' => '8000.00']],
            'monto_efectivo' => '40000', 'monto_tarjeta' => '22000', 'monto_qr' => '0', 'total' => '62000.00',
        ])->assertOk()->assertJsonPath('total', '62000.00')->assertJsonPath('cambio', '0.00');
        $factura = Factura::findOrFail($r->json('factura_id'));
        $lineas = $this->lineas($factura);
        $this->assertSame([2, '27000.00', '30000.00', 'Martes de mojitos', '10.00', '3000.00'], $this->snapshot($lineas[0]));
        $this->assertSame([1, '8000.00', '8000.00', null, null, null], $this->snapshot($lineas[1]));
        $this->assertSame(['efectivo' => '40000.00', 'tarjeta' => '22000.00'], MetodoPago::where('factura_id', $factura->id)->pluck('valor', 'metodo')->map(fn ($v) => (string) $v)->all());

        // Arqueo y recibo
        $arqueo = Arqueo::calcular($this->turno->fresh());
        $this->assertSame([6200000, 4000000, 2200000], [$arqueo['total_ventas'], $arqueo['ventas_netas_efectivo'], $arqueo['ventas_tarjeta']], 'el cierre usa lo cobrado (neto)');
        $this->get("/admin/factura/{$factura->id}/pos-receipt")->assertOk()
            ->assertSee('Subtotal antes de descuentos')->assertSee('$68.000')
            ->assertSee('Total ahorrado')->assertSee('-$6.000')
            ->assertSee('Desc. 10% Martes de mojitos');
    }

    public function test_venta_directa_desactualizada_o_manipulada_se_rechaza_sin_registrar_nada(): void
    {
        $promo = $this->martesMojito(['porcentaje' => '10']);
        $this->actingAs($this->cocina());
        $base = ['items' => [['producto_id' => $this->mojito->id, 'cantidad' => 1, 'precio_esperado' => '27000.00']], 'medio_pago' => 'efectivo', 'total' => '27000.00'];

        // La promoción se desactiva después de que el cajero preparó la venta
        GestionPromociones::cambiarEstado($promo->id, false, $promo->version, $this->admin());
        $this->actingAs($this->cocina());
        $this->vender($base)->assertStatus(409)->assertJsonPath('codigo', 'precio_cambiado');
        // Sin precio esperado, el total enviado también lo detecta
        $this->vender(['items' => [['producto_id' => $this->mojito->id, 'cantidad' => 1]], 'medio_pago' => 'efectivo', 'total' => '27000.00'])
            ->assertStatus(409)->assertJsonPath('codigo', 'precio_cambiado');
        $this->assertSame(0, Factura::count());
        $this->assertSame(0, DB::table('movimientos_inventario')->count());

        // Manipulación: precio, porcentaje o descuento enviados se ignoran; precio esperado falso se rechaza
        $promo = $promo->fresh();
        GestionPromociones::cambiarEstado($promo->id, true, $promo->version, $this->admin());
        $this->actingAs($this->cocina());
        $this->vender(['items' => [['producto_id' => $this->mojito->id, 'cantidad' => 1, 'precio_esperado' => '1.00']], 'medio_pago' => 'efectivo'])
            ->assertStatus(409)->assertJsonPath('codigo', 'precio_cambiado');
        $r = $this->vender(['items' => [['producto_id' => $this->mojito->id, 'cantidad' => 1, 'precio' => 1, 'precio_unitario' => 1, 'porcentaje' => 99, 'descuento_unitario' => 29999, 'promocion_id' => 999]],
            'medio_pago' => 'efectivo'])->assertOk();
        $this->assertSame([1, '27000.00', '30000.00', 'Martes de mojitos', '10.00', '3000.00'], $this->snapshot($this->lineas(Factura::findOrFail($r->json('factura_id')))[0]));
        $this->vender(['items' => [['producto_id' => $this->mojito->id, 'cantidad' => 1]], 'medio_pago' => 'efectivo', 'total' => '1000'])
            ->assertStatus(409);
        $this->vender(['items' => [['producto_id' => $this->mojito->id, 'cantidad' => 1, 'precio_esperado' => '-5']], 'medio_pago' => 'efectivo'])->assertStatus(422);
        $this->assertSame(1, Factura::count());
    }

    public function test_manipulacion_de_precios_en_pedidos_web_y_api(): void
    {
        $this->martesMojito(['porcentaje' => '10']);
        $mesa = $this->mesaNormal();
        $this->actingAs($this->mesero());
        $this->agregar($mesa, [$this->mojito->id => 1], ['precio_unitario' => 1, 'precios' => [$this->mojito->id => 1], 'descuento' => 99])->assertOk();
        $this->agregar($mesa, [$this->mojito->id => 1], ['precios_esperados' => [$this->mojito->id => '1.00']])->assertStatus(409);
        $this->agregar($mesa, [$this->mojito->id => 1], ['precios_esperados' => 'x'])->assertStatus(422);
        $this->agregar($mesa, [$this->mojito->id => 1], ['precios_esperados' => [$this->mojito->id => 'abc']])->assertStatus(422);
        $factura = $this->pedidoDe($mesa);
        $this->assertSame([1, '27000.00', '30000.00', 'Martes de mojitos', '10.00', '3000.00'], $this->snapshot($this->lineas($factura)[0]));

        // API de caja para cobrar el pedido: no admite ítems ni precios
        Sanctum::actingAs($this->cocina());
        $this->postJson('/api/caja', ['factura_id' => $factura->id, 'items' => [['producto_id' => $this->mojito->id, 'cantidad' => 1, 'precio' => 1]], 'medio_pago' => 'efectivo'],
            ['Idempotency-Key' => $this->claveUnica()])->assertStatus(422);
        $this->postJson('/api/caja', ['factura_id' => $factura->id, 'medio_pago' => 'efectivo', 'total' => '1.00'], ['Idempotency-Key' => $this->claveUnica()])->assertStatus(409);
        $this->postJson('/api/caja', ['factura_id' => $factura->id, 'medio_pago' => 'efectivo', 'total' => '27000.00'], ['Idempotency-Key' => $this->claveUnica()])
            ->assertOk()->assertJsonPath('total', '27000.00');
    }

    public function test_reintento_de_venta_confirmada_devuelve_la_original_aunque_la_promocion_expire(): void
    {
        $promo = $this->martesMojito(['porcentaje' => '10']);
        $cajero = $this->cocina(); // la idempotencia es por usuario
        $this->actingAs($cajero);
        $venta = ['items' => [['producto_id' => $this->mojito->id, 'cantidad' => 2, 'precio_esperado' => '27000.00']], 'monto_efectivo' => '54000', 'total' => '54000.00'];
        $original = $this->vender($venta, 'clave-reintento-promo')->assertOk()->assertJsonPath('repetida', false);

        GestionPromociones::archivar($promo->id, $promo->version, $this->admin());
        $this->enBogota('2026-12-30 08:00');
        $this->actingAs($cajero);
        $this->vender($venta, 'clave-reintento-promo')->assertOk()
            ->assertJsonPath('repetida', true)->assertJsonPath('factura_id', $original->json('factura_id'))->assertJsonPath('total', '54000.00');
        $this->assertSame(1, Factura::count());
        $this->assertSame(1, MetodoPago::count());
        $this->assertSame(98, (int) $this->ron->fresh()->stock_inicial);

        // Una venta nueva (otra clave) con la misma pantalla ya no es válida
        $this->vender($venta)->assertStatus(409)->assertJsonPath('codigo', 'precio_cambiado');
        $this->assertSame(1, Factura::count());
    }

    // ---- Exclusiones --------------------------------------------------------------------

    public function test_mesas_administrativas_siguen_a_precio_cero_sin_promocion(): void
    {
        $this->martesMojito(['porcentaje' => '10']);
        $mesa = $this->mesaAdministrativa(null);
        $this->actingAs($this->admin());
        $this->agregar($mesa, [$this->mojito->id => 2], ['precios_esperados' => [$this->mojito->id => '27000.00']])->assertOk();
        $factura = $this->pedidoDe($mesa);
        [$linea] = $this->lineas($factura)->all();
        $this->assertSame([2, '0.00', '0.00', null, null, null], $this->snapshot($linea));
        $this->postJson("/admin/mesas/{$mesa->id}/pedido/item/{$linea->id}/update", ['cantidad' => 3, 'precio_esperado' => '27000.00'], ['X-Requested-With' => 'XMLHttpRequest'])->assertOk();
        $this->assertSame([3, '0.00', '0.00', null, null, null], $this->snapshot($linea));
        $this->assertSame('0.00', $factura->fresh()->monto_total);
        $this->assertSame(97, (int) $this->ron->fresh()->stock_inicial, 'el consumo administrativo descuenta inventario');
    }

    public function test_alquileres_no_reciben_promociones(): void
    {
        $this->promocion(['nombre' => 'Todo martes', 'porcentaje' => '50', 'dias_semana' => [2]]);
        $r = $this->actingAs($this->admin())->postJson('/admin/alquiler/store', ['invoice' => [
            'fecha' => '2026-12-29', 'cliente' => ['nombre' => 'Cliente Evento', 'nit' => '900123'],
            'items' => [['desc' => 'Alquiler salón', 'cant' => 1, 'precio' => 420000], ['desc' => 'Mojito', 'cant' => 2, 'precio' => 30000, 'producto_id' => $this->mojito->id]],
            'total' => 480000,
        ]]);
        $r->assertSuccessful();
        $factura = Factura::where('tipo', 'evento')->firstOrFail();
        $this->assertSame('480000.00', (string) $factura->monto_total);
        $this->assertSame(0, ProductoXFactura::where('factura_id', $factura->id)->whereNotNull('promocion_id')->count());
        $this->assertSame(['420000.00', '30000.00'], ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get()->map(fn ($l) => (string) $l->getRawOriginal('precio_unitario'))->all());
    }

    public function test_facturas_historicas_no_cambian_ni_reciben_descuentos_inventados(): void
    {
        // Venta anterior a la etapa: sin instantánea comercial
        $vieja = Factura::create(['tipo' => 'pos', 'numero_orden' => '0099', 'fecha' => '2026-12-01', 'estatus' => 'pagada', 'monto_total' => 60000, 'cambio' => 0,
            'pagada_at' => '2026-12-29 10:00:00', 'apertura_caja_id' => $this->turno->id]);
        $item = ProductoXFactura::withoutEvents(fn () => ProductoXFactura::create(['factura_id' => $vieja->id, 'producto_id' => $this->mojito->id, 'cantidad' => 2, 'precio_unitario' => 30000, 'descripcion' => 'Mojito']));
        MetodoPago::create(['factura_id' => $vieja->id, 'metodo' => 'efectivo', 'valor' => 60000]);
        $antes = DB::table('productosxfactura')->where('id', $item->id)->first();

        $this->martesMojito(['porcentaje' => '50']);
        $this->actingAs($this->admin());
        $this->get("/admin/factura/{$vieja->id}/pos-receipt")->assertOk()->assertDontSee('Total ahorrado')->assertSee('$60.000');
        $this->get('/admin/reportes?fecha=2026-12-29')->assertOk();
        $this->assertEquals($antes, DB::table('productosxfactura')->where('id', $item->id)->first());
        $this->assertSame('60000.00', (string) $vieja->fresh()->monto_total);
    }

    // ---- 8. Reportes -----------------------------------------------------------------------

    public function test_reportes_muestran_brutas_descuentos_netas_y_promociones_usadas(): void
    {
        $this->martesMojito(['porcentaje' => '10']);
        $this->promocion(['nombre' => 'Cerveza 25', 'porcentaje' => '25', 'dias_semana' => [2], 'alcance' => Promocion::PRODUCTOS, 'productos' => [$this->cerveza->id]]);
        $this->actingAs($this->cocina());
        $this->vender(['items' => [['producto_id' => $this->mojito->id, 'cantidad' => 3], ['producto_id' => $this->cerveza->id, 'cantidad' => 4]], 'medio_pago' => 'efectivo'])->assertOk()->assertJsonPath('total', '105000.00');
        $this->vender(['items' => [['producto_id' => $this->mojito->id, 'cantidad' => 1]], 'medio_pago' => 'tarjeta'])->assertOk();
        // Una venta sin promoción el miércoles
        $this->enBogota('2026-12-30 10:00');
        $this->actingAs($this->cocina());
        $this->vender(['items' => [['producto_id' => $this->cerveza->id, 'cantidad' => 1]], 'medio_pago' => 'qr'])->assertOk();

        $reporte = \App\Support\Reportes\ReporteVentas::desdeRequest(\Illuminate\Http\Request::create('/', 'GET', ['fecha_inicio' => '2026-12-29', 'fecha_fin' => '2026-12-30']));
        $d = $reporte->descuentos();
        // Netas: 81.000 + 24.000 + 27.000 + 8.000 = 140.000; descuentos: 4 x 3.000 + 4 x 2.000 = 20.000
        $this->assertSame([16000000, 2000000, 14000000], [$d['brutas'], $d['descuentos'], $d['netas']]);
        $this->assertSame($reporte->resumen()['ventas'], $d['netas'], 'netas = ventas del resumen y de los cierres');
        $this->assertSame($reporte->resumen()['total_metodos'], $d['netas'], 'los pagos cubren exactamente lo neto');
        $this->assertSame([['Martes de mojitos', '4', 2, 1200000], ['Cerveza 25', '4', 1, 800000]],
            array_map(fn ($p) => [$p['nombre'], $p['unidades'], $p['facturas'], $p['descuento']], $d['promociones']));

        $this->actingAs($this->admin());
        $this->get('/admin/reportes?fecha_inicio=2026-12-29&fecha_fin=2026-12-30')->assertOk()
            ->assertSee('Ventas brutas')->assertSee('$160.000')->assertSee('−$20.000')->assertSee('$140.000')->assertSee('Martes de mojitos');
        $csv = $this->get('/admin/reportes/exportar?fecha_inicio=2026-12-29&fecha_fin=2026-12-30')->streamedContent();
        $filas = array_map(fn ($l) => str_getcsv($l, ';'), array_values(array_filter(explode("\n", trim(preg_replace('/^\xEF\xBB\xBF/', '', $csv))))));
        $c = array_flip($filas[0]);
        // 3 mojitos x 3.000 + 4 cervezas x 2.000 = 17.000 de descuento
        $this->assertSame(['105000.00', '122000.00', '17000.00'], [$filas[1][$c['Monto Total']], $filas[1][$c['Subtotal antes de descuentos']], $filas[1][$c['Descuentos']]]);
        $this->assertSame(['8000.00', '8000.00', '0.00'], [$filas[3][$c['Monto Total']], $filas[3][$c['Subtotal antes de descuentos']], $filas[3][$c['Descuentos']]]);
    }

    public function test_el_menu_de_pedidos_muestra_original_tachado_porcentaje_y_precio_final(): void
    {
        $this->martesMojito();
        $mesa = $this->mesaNormal();
        $this->actingAs($this->mesero())->get("/admin/mesas/{$mesa->id}/pedido")->assertOk()
            ->assertSee('data-precio-promocion="'.$this->mojito->id.'"', false)
            ->assertSee('$30.000')->assertSee('−5%')->assertSee('$28.500')
            ->assertSee('name="precios_esperados['.$this->mojito->id.']" value="28500.00"', false)
            ->assertSee('name="precios_esperados['.$this->cerveza->id.']" value="8000.00"', false);
    }
}
