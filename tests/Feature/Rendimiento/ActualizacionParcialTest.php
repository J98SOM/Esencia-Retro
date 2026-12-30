<?php

namespace Tests\Feature\Rendimiento;

use App\Models\Producto;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Fase 06: la actualización en tiempo real de Pedido, Mesas y Dashboard pide solo las
 * secciones que cambian (antes descargaba la página completa en cada evento). Cada
 * sección parcial debe ser idéntica a la de la página, con los mismos permisos.
 */
class ActualizacionParcialTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    /** innerHTML de cada id, con espacios normalizados y sin la clave de idempotencia (nueva en cada render). */
    private function secciones(string $html, array $ids): array
    {
        $doc = new DOMDocument;
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        $xp = new DOMXPath($doc);
        $res = [];
        foreach ($ids as $id) {
            $nodo = $xp->query("//*[@id='$id']")->item(0);
            $this->assertNotNull($nodo, "falta #$id");
            $interno = '';
            foreach ($nodo->childNodes as $hijo) {
                $interno .= $doc->saveHTML($hijo);
            }
            $interno = preg_replace('/data-clave="[^"]*"/', 'data-clave=""', $interno);
            $res[$id] = trim(preg_replace('/\s+/', ' ', $interno));
        }

        return $res;
    }

    public function test_secciones_del_pedido_iguales_a_la_pagina_y_sin_layout_ni_menu(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $this->facturaPos($mesa);
        Producto::create(['nombre' => 'Producto del menú', 'precio' => 5000, 'categoria' => 'bebidas']);
        $admin = $this->admin();
        $ids = ['pedido-header', 'pedido-grid', 'pedido-summary'];

        $pagina = $this->actingAs($admin)->get("/admin/mesas/{$mesa->id}/pedido")->assertOk()->getContent();
        $parcial = $this->actingAs($admin)->get("/admin/mesas/{$mesa->id}/pedido/secciones")->assertOk();

        $this->assertSame($this->secciones($pagina, $ids), $this->secciones($parcial->getContent(), $ids));
        $this->assertStringContainsString('no-store', $parcial->headers->get('Cache-Control'));
        $parcial->assertDontSee('<html', false)->assertDontSee('id="modal-add-product-order"', false)
            ->assertDontSee('Producto del menú')->assertDontSee('id="sidebar"', false);
        $this->assertMatchesRegularExpression('/data-clave="[0-9a-f-]{36}"/', $parcial->getContent(), 'conserva la clave de idempotencia');
    }

    public function test_secciones_del_pedido_con_los_mismos_permisos_que_la_pantalla(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $reservada = $this->mesaAdministrativa();

        $this->get("/admin/mesas/{$mesa->id}/pedido/secciones")->assertRedirect(); // sin sesión
        foreach ([$this->admin(), $this->cocina(), $this->mesero()] as $usuario) {
            $this->actingAs($usuario)->get("/admin/mesas/{$mesa->id}/pedido/secciones")->assertOk();
        }
        // Mesa administrativa: mismo resultado que la pantalla para un mesero
        $mesero = $this->mesero();
        $pantalla = $this->actingAs($mesero)->get("/admin/mesas/{$reservada->id}/pedido");
        $parcial = $this->actingAs($mesero)->get("/admin/mesas/{$reservada->id}/pedido/secciones");
        $this->assertNotSame(200, $parcial->getStatusCode());
        $this->assertSame($pantalla->getStatusCode(), $parcial->getStatusCode());
        $this->actingAs($this->usuario(null))->get("/admin/mesas/{$mesa->id}/pedido/secciones")->assertRedirect(); // sin rol
    }

    public function test_secciones_del_pedido_con_la_caja_cerrada_no_devuelven_contenido(): void
    {
        $mesa = $this->mesaNormal();
        $this->actingAs($this->admin())->get("/admin/mesas/{$mesa->id}/pedido/secciones")->assertStatus(409)->assertContent('');
    }

    public function test_agregar_productos_responde_solo_con_las_secciones(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $producto = Producto::create(['nombre' => 'Gaseosa parcial', 'precio' => 5000, 'categoria' => 'bebidas']);
        $admin = $this->admin();

        $datos = $this->actingAs($admin)->postJson("/admin/mesas/{$mesa->id}/pedido/add", ['products' => [$producto->id => 2], 'idempotency_key' => $this->claveUnica()])
            ->assertOk()->assertJson(['success' => true])->json();
        $html = $datos['html'];
        $this->assertStringNotContainsString('<html', $html);
        $this->assertStringNotContainsString('id="modal-add-product-order"', $html);
        $secciones = $this->secciones($html, ['pedido-header', 'pedido-grid', 'pedido-summary']);
        $this->assertStringContainsString('Gaseosa parcial', $secciones['pedido-grid']);
        $this->assertStringContainsString('10.000', $secciones['pedido-summary']);
        $pagina = $this->actingAs($admin)->get("/admin/mesas/{$mesa->id}/pedido")->getContent();
        $this->assertSame($this->secciones($pagina, ['pedido-grid', 'pedido-summary']), array_intersect_key($secciones, ['pedido-grid' => 1, 'pedido-summary' => 1]));
    }

    public function test_secciones_de_mesas_iguales_a_la_pagina_y_sin_mesas_administrativas_para_el_mesero(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $this->facturaPos($mesa);
        $this->mesaAdministrativa();
        $this->get('/admin/mesas/secciones')->assertRedirect(); // sin sesión
        $ids = ['mesas-filters', 'mesas-grid'];
        foreach ([$this->admin(), $this->cocina(), $this->mesero()] as $usuario) {
            $pagina = $this->actingAs($usuario)->get('/admin/mesas')->assertOk()->getContent();
            $parcial = $this->actingAs($usuario)->get('/admin/mesas/secciones')->assertOk();
            $this->assertSame($this->secciones($pagina, $ids), $this->secciones($parcial->getContent(), $ids));
            $parcial->assertDontSee('<html', false);
            $this->assertStringContainsString('no-store', $parcial->headers->get('Cache-Control'));
        }
        $this->actingAs($this->mesero())->get('/admin/mesas/secciones')->assertDontSee('Reservado Gerencia');
        $this->actingAs($this->admin())->get('/admin/mesas/secciones')->assertSee('Reservado Gerencia');
    }

    public function test_cuadricula_del_dashboard_igual_a_la_pagina(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $this->facturaPos($mesa);
        $this->mesaAdministrativa();
        $this->get('/admin/dashboard/mesas')->assertRedirect(); // sin sesión
        foreach ([$this->admin(), $this->cocina(), $this->mesero()] as $usuario) {
            $pagina = $this->actingAs($usuario)->get('/admin/dashboard')->assertOk()->getContent();
            $parcial = $this->actingAs($usuario)->get('/admin/dashboard/mesas')->assertOk();
            $this->assertSame($this->secciones($pagina, ['dashboard-mesas-grid']), $this->secciones($parcial->getContent(), ['dashboard-mesas-grid']));
            $parcial->assertDontSee('<html', false);
        }
        $this->actingAs($this->mesero())->get('/admin/dashboard/mesas')->assertDontSee('Reservado Gerencia');
    }
}
