<?php

namespace Tests\Feature\Rendimiento;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.4 - B: el layout ya no consulta el menú completo ni las mesas libres en
 * todas las páginas. El menú se prepara solo en la vista del pedido y las mesas
 * libres se piden al abrir el modal «Nueva orden», con las mismas reglas.
 */
class LayoutCargaBajoDemandaTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    private function consultasA(string $tabla, callable $accion): int
    {
        $n = 0;
        DB::listen(function ($q) use (&$n, $tabla) {
            if (preg_match('/from `'.$tabla.'`/', $q->sql)) {
                $n++;
            }
        });
        $accion();

        return $n;
    }

    public function test_las_paginas_sin_pedido_no_cargan_el_menu_ni_las_mesas_libres(): void
    {
        Producto::create(['nombre' => 'Cerveza Prueba', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->abrirCaja();
        $this->mesaNormal();

        $respuesta = null;
        $productos = $this->consultasA('productos', function () use (&$respuesta) {
            $respuesta = $this->actingAs($this->admin())->get('/admin/mesas')->assertOk();
        });
        $respuesta->assertDontSee('id="modal-add-product-order"', false)
            ->assertDontSee('Cerveza Prueba')
            ->assertSee('id="modal-new-order"', false)
            ->assertSee('data-url="'.route('admin.nueva_orden.mesas').'"', false)
            ->assertSee('const availableBeverages = []', false);
        $this->assertSame(0, $productos, 'la vista de mesas no consulta productos');
    }

    public function test_el_pedido_conserva_el_menu_con_petacos_precios_y_bebidas(): void
    {
        $this->abrirCaja();
        $mesa = $this->mesaNormal();
        $cerveza = Producto::create(['nombre' => 'Cerveza Prueba', 'precio' => 8000, 'categoria' => 'bebidas']);
        $petaco = Producto::create(['nombre' => 'Petaco Prueba', 'precio' => 60000, 'categoria' => 'petaco']);
        $archivado = Producto::create(['nombre' => 'Producto Archivado', 'precio' => 1000, 'categoria' => 'comida']);
        $archivado->forceFill(['archivado_at' => now()])->save();

        $r = $this->actingAs($this->mesero())->get("/admin/mesas/{$mesa->id}/pedido")->assertOk();
        $r->assertSee('id="modal-add-product-order"', false)
            ->assertSee('name="products['.$cerveza->id.']"', false)
            ->assertSee('id="petaco-qty-'.$petaco->id.'"', false)
            ->assertSee("openPetacoConfigModal({$petaco->id}, 'Petaco Prueba', '60.000')", false)
            ->assertDontSee('Producto Archivado');
        // Bebidas elegibles para el petaco: todo el menú activo salvo los petacos
        $r->assertSee('const availableBeverages = '.\Illuminate\Support\Js::from([['id' => $cerveza->id, 'nombre' => 'Cerveza Prueba']]), false);
        $r->assertViewHas('menuProductos', fn ($m) => $m->pluck('id')->sort()->values()->all() === [$cerveza->id, $petaco->id]);
    }

    public function test_mesas_libres_con_las_mismas_reglas_y_permisos(): void
    {
        $libre = $this->mesaNormal();
        $ocupada = \App\Models\Mesa::create(['nombre' => 'Mesa Ocupada', 'capacidad' => 2, 'es_admin' => false]);
        $this->facturaPos($ocupada); // pedido pendiente
        $pagada = \App\Models\Mesa::create(['nombre' => 'Mesa Pagada', 'capacidad' => 2, 'es_admin' => false]);
        $this->facturaPos($pagada, 'pagada');
        $admin = $this->mesaAdministrativa();
        $archivada = \App\Models\Mesa::create(['nombre' => 'Mesa Archivada', 'capacidad' => 2, 'es_admin' => false]);
        $archivada->forceFill(['archivado_at' => now()])->save();

        // Caja cerrada: las mesas abren el aviso de caja cerrada
        $this->actingAs($this->admin())->get('/admin/nueva-orden/mesas')->assertOk()
            ->assertHeader('Cache-Control')
            ->assertSee('Mesa 1')->assertSee('Mesa Pagada')->assertSee('Reservado Gerencia')
            ->assertDontSee('Mesa Ocupada')->assertDontSee('Mesa Archivada')
            ->assertSee("openModal('modal-caja-cerrada-alerta')", false)
            ->assertDontSee(route('admin.pedido', ['id' => $libre->id]), false);

        // Caja abierta: enlaces al pedido; el mesero no ve mesas administrativas
        $this->abrirCaja();
        $this->actingAs($this->mesero())->get('/admin/nueva-orden/mesas')->assertOk()
            ->assertSee(route('admin.pedido', ['id' => $libre->id]), false)
            ->assertDontSee('Reservado Gerencia')
            ->assertDontSee("openModal('modal-caja-cerrada-alerta')", false);
        $this->actingAs($this->cocina())->get('/admin/nueva-orden/mesas')->assertOk()->assertDontSee('Reservado Gerencia');
        $this->actingAs($this->admin())->get('/admin/nueva-orden/mesas')->assertOk()
            ->assertSee(route('admin.pedido', ['id' => $admin->id]), false);

        // Sin permiso de pedidos o sin sesión: denegado
        // (usuario sin rol o con un rol desconocido: la aplicación cierra la sesión y redirige)
        foreach ([null, 'rol-desconocido'] as $rol) {
            $this->actingAs($this->usuario($rol))->get('/admin/nueva-orden/mesas')
                ->assertRedirect()->assertDontSee('Mesa 1');
        }
        auth()->logout();
        $this->get('/admin/nueva-orden/mesas')->assertRedirect()->assertDontSee('Mesa 1');
    }
}
