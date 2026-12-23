<?php

namespace Tests\Feature\Descuentos;

use App\Http\Controllers\DescuentoController;
use App\Models\Producto;
use App\Models\Promocion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3.1 (ajustes de interfaz): buscador de productos del formulario de
 * promociones. El navegador no recibe el catálogo completo: consulta por nombre
 * en el servidor, con resultados limitados, solo productos activos y en una
 * consulta. Al editar se cargan los productos ya asociados (aunque luego se
 * hayan archivado).
 */
class BuscadorProductosTest extends TestCase
{
    use ConPromociones, ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->enBogota('2026-12-29 15:00'); // martes
    }

    private function catalogoGrande(int $cantidad = 300): void
    {
        $filas = [];
        for ($i = 1; $i <= $cantidad; $i++) {
            $filas[] = ['nombre' => sprintf('Coctel ficticio %03d', $i), 'categoria' => 'Cat '.($i % 7), 'precio' => 10000 + $i * 100, 'created_at' => now(), 'updated_at' => now()];
        }
        foreach (array_chunk($filas, 100) as $lote) {
            Producto::insert($lote);
        }
    }

    public function test_busca_por_nombre_con_resultados_limitados_y_en_una_consulta(): void
    {
        $this->catalogoGrande();
        $this->actingAs($this->admin());

        DB::enableQueryLog();
        $r = $this->getJson('/admin/descuentos/productos?q=coctel')->assertOk();
        $consultasProductos = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], '`productos`'))->count();
        DB::disableQueryLog();

        $this->assertSame(1, $consultasProductos, 'Una sola consulta al catálogo (sin N+1)');
        $this->assertCount(DescuentoController::BUSQUEDA_LIMITE, $r->json('productos'));
        $this->assertTrue($r->json('hay_mas'));
        $primero = $r->json('productos.0');
        $this->assertSame(['id', 'nombre', 'categoria', 'precio_centavos', 'precio_texto', 'archivado'], array_keys($primero));
        $this->assertSame('Coctel ficticio 001', $primero['nombre']);
        $this->assertSame(1010000, $primero['precio_centavos']);
        $this->assertSame('$10.100', $primero['precio_texto']);

        // Texto más preciso: pocas coincidencias, sin "hay más"
        $r = $this->getJson('/admin/descuentos/productos?q='.urlencode('ficticio 25'))->assertOk();
        $this->assertSame(['Coctel ficticio 250', 'Coctel ficticio 251', 'Coctel ficticio 252', 'Coctel ficticio 253', 'Coctel ficticio 254', 'Coctel ficticio 255', 'Coctel ficticio 256', 'Coctel ficticio 257', 'Coctel ficticio 258', 'Coctel ficticio 259'],
            collect($r->json('productos'))->pluck('nombre')->all());
        $this->assertFalse($r->json('hay_mas'));
    }

    public function test_texto_corto_no_consulta_y_comodines_se_buscan_literalmente(): void
    {
        Producto::create(['nombre' => 'Mojito', 'precio' => 30000, 'categoria' => 'Cocteles']);
        Producto::create(['nombre' => 'Promo 50% limón', 'precio' => 9000, 'categoria' => 'Cocteles']);
        Producto::create(['nombre' => 'Agua_con gas', 'precio' => 4000, 'categoria' => 'Bebidas']);
        $this->actingAs($this->admin());

        $this->getJson('/admin/descuentos/productos?q=m')->assertOk()->assertJson(['productos' => [], 'hay_mas' => false, 'minimo' => 2]);
        $this->getJson('/admin/descuentos/productos')->assertOk()->assertJson(['productos' => []]);
        $this->getJson('/admin/descuentos/productos?q[]=mo')->assertOk()->assertJson(['productos' => []]);

        $this->assertSame(['Promo 50% limón'], collect($this->getJson('/admin/descuentos/productos?q='.urlencode('0%'))->json('productos'))->pluck('nombre')->all());
        $this->assertSame([], $this->getJson('/admin/descuentos/productos?q='.urlencode('%%'))->json('productos'));
        $this->assertSame(['Agua_con gas'], collect($this->getJson('/admin/descuentos/productos?q='.urlencode('a_c'))->json('productos'))->pluck('nombre')->all());
        // Sin distinguir mayúsculas
        $this->assertSame(['Mojito'], collect($this->getJson('/admin/descuentos/productos?q=MOJ')->json('productos'))->pluck('nombre')->all());
    }

    public function test_prioriza_los_que_empiezan_por_el_texto_y_excluye_archivados(): void
    {
        Producto::create(['nombre' => 'Limonada de coco', 'precio' => 9000, 'categoria' => 'Bebidas']);
        Producto::create(['nombre' => 'Coco loco', 'precio' => 22000, 'categoria' => 'Cocteles']);
        $archivado = Producto::create(['nombre' => 'Coco viejo', 'precio' => 15000, 'categoria' => 'Cocteles']);
        $archivado->forceFill(['archivado_at' => now()])->save();
        $this->actingAs($this->admin());

        $nombres = collect($this->getJson('/admin/descuentos/productos?q=coco')->json('productos'))->pluck('nombre')->all();
        $this->assertSame(['Coco loco', 'Limonada de coco'], $nombres);
    }

    public function test_solo_administracion_usa_el_buscador_web_y_api(): void
    {
        Producto::create(['nombre' => 'Mojito', 'precio' => 30000, 'categoria' => 'Cocteles']);

        foreach ([$this->cocina(), $this->mesero()] as $usuario) {
            $this->actingAs($usuario);
            $this->getJson('/admin/descuentos/productos?q=moj')->assertForbidden();
            $this->get('/admin/descuentos/productos?q=moj')->assertRedirect();
            Sanctum::actingAs($usuario);
            $this->getJson('/api/descuentos/productos?q=moj')->assertForbidden();
        }

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/descuentos/productos?q=moj')->assertOk()->assertJsonPath('productos.0.nombre', 'Mojito');
    }

    public function test_la_pagina_no_envia_el_catalogo_y_la_edicion_carga_los_productos_asociados(): void
    {
        $this->catalogoGrande(120);
        $mojito = Producto::create(['nombre' => 'Mojito', 'precio' => 30000, 'categoria' => 'Cocteles']);
        $margarita = Producto::create(['nombre' => 'Margarita', 'precio' => 28000, 'categoria' => 'Cocteles']);
        $promo = $this->promocion(['nombre' => 'Martes de cocteles', 'porcentaje' => '5', 'alcance' => Promocion::PRODUCTOS, 'dias_semana' => [2], 'productos' => [$mojito->id, $margarita->id]]);
        // La margarita se archiva después: la promoción la conserva y la edición la muestra
        $margarita->forceFill(['archivado_at' => now()])->save();

        $this->actingAs($this->admin());
        $html = $this->get('/admin/descuentos')->assertOk()->getContent();

        // El módulo Descuentos (contenido y formulario) no envía el catálogo. El layout
        // general tiene su propio menú de pedido, ajeno a este módulo.
        $inicio = strpos($html, 'id="descuentos-pagina"');
        $fin = strpos($html, 'id="descuentos-config"');
        $inicioModal = strpos($html, 'id="modal-promocion"');
        $modal = substr($html, $inicioModal, strpos($html, '</form>', $inicioModal) - $inicioModal);
        $this->assertNotFalse($inicio);
        $this->assertNotFalse($fin);
        foreach ([substr($html, $inicio, $fin - $inicio), $modal] as $parte) {
            $this->assertStringNotContainsString('Coctel ficticio 077', $parte, 'El catálogo no se envía al navegador');
            $this->assertStringNotContainsString('name="productos[]"', $parte, 'Ya no hay casillas por producto');
        }
        $this->assertStringContainsString('id="promo-buscar-producto"', $modal);

        $this->assertSame(1, preg_match('/data-promocion-json="([^"]+)"/', $html, $m));
        $datos = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertSame($promo->id, $datos['id']);
        $porNombre = collect($datos['productos'])->keyBy('nombre');
        $this->assertSame(['Margarita', 'Mojito'], $porNombre->keys()->sort()->values()->all());
        $this->assertSame([2800000, '$28.000', true], [$porNombre['Margarita']['precio_centavos'], $porNombre['Margarita']['precio_texto'], $porNombre['Margarita']['archivado']]);
        $this->assertFalse($porNombre['Mojito']['archivado']);

        // Guardar la edición con los productos cargados conserva el archivado ya asociado
        $this->postJson("/admin/descuentos/{$promo->id}", [
            'nombre' => 'Martes de cocteles', 'modalidad' => 'semanal', 'porcentaje' => '6', 'alcance' => 'productos',
            'dias_semana' => [2], 'productos' => [$mojito->id, $margarita->id], 'activa' => '1', 'version' => $promo->version,
        ])->assertOk();
        $this->assertSame([$mojito->id, $margarita->id], $promo->fresh()->alcances()->orderBy('producto_id')->pluck('producto_id')->map(fn ($id) => (int) $id)->all());
    }
}
