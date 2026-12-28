<?php

namespace Tests\Feature\Seguridad;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Matriz de acceso a las páginas web por rol (acceso directo por URL,
 * no solo opciones visibles en el menú).
 */
class AccesoPorRolTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->abrirCaja();
    }

    /** ruta => [admin, cocina, mesero] (true = permitido) */
    public static function paginas(): array
    {
        return [
            'dashboard' => ['/admin/dashboard', true, true, true],
            'mesas' => ['/admin/mesas', true, true, true],
            'productos' => ['/admin/productos', true, false, false],
            'inventario' => ['/admin/inventario', true, false, false],
            'cocina' => ['/admin/cocina', true, true, false],
            'caja' => ['/admin/caja', true, true, false],
            'facturas' => ['/admin/alquiler/list', true, true, false],
            'alquiler' => ['/admin/alquiler', true, false, false],
            'reportes' => ['/admin/reportes', true, false, false],
            'reportes csv' => ['/admin/reportes/exportar', true, false, false],
            'usuarios' => ['/admin/users', true, false, false],
            'roles' => ['/admin/roles', true, false, false],
        ];
    }

    #[DataProvider('paginas')]
    public function test_acceso_a_paginas_segun_rol(string $url, bool $admin, bool $cocina, bool $mesero): void
    {
        foreach (['admin' => $admin, 'cocina' => $cocina, 'mesero' => $mesero] as $rol => $permitido) {
            $respuesta = $this->actingAs($this->usuario($rol))->get($url);

            if ($permitido) {
                $respuesta->assertOk();
            } else {
                $this->assertDenegadoWeb($respuesta);
            }
        }
    }

    public function test_pedido_de_mesa_normal_permitido_para_los_tres_roles(): void
    {
        $mesa = $this->mesaNormal();

        foreach (['admin', 'cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol))->get("/admin/mesas/{$mesa->id}/pedido")->assertOk();
        }
    }

    public function test_cobro_permitido_a_admin_y_cocina_y_denegado_a_mesero(): void
    {
        $mesa = $this->mesaNormal();
        $this->facturaPos($mesa);

        $this->actingAs($this->admin())->get("/admin/mesas/{$mesa->id}/checkout")->assertOk();
        $this->actingAs($this->cocina())->get("/admin/mesas/{$mesa->id}/checkout")->assertOk();
        $this->assertDenegadoWeb($this->actingAs($this->mesero())->get("/admin/mesas/{$mesa->id}/checkout"));
    }

    public function test_sin_sesion_las_rutas_protegidas_redirigen_al_login(): void
    {
        foreach (['/admin/dashboard', '/admin/users', '/admin/caja', '/admin/reportes'] as $url) {
            $this->get($url)->assertRedirect('/');
        }
        $this->post('/admin/users', [])->assertRedirect('/');
    }

    public function test_menu_muestra_solo_opciones_permitidas(): void
    {
        $this->actingAs($this->mesero())->get('/admin/dashboard')
            ->assertOk()
            ->assertDontSee(route('admin.users'), false)
            ->assertDontSee(route('admin.productos'), false)
            ->assertDontSee(route('admin.reportes'), false)
            ->assertDontSee(route('admin.caja'), false)
            ->assertSee(route('admin.mesas'), false);

        $this->actingAs($this->cocina())->get('/admin/dashboard')
            ->assertOk()
            ->assertDontSee(route('admin.users'), false)
            ->assertDontSee(route('admin.inventario'), false)
            ->assertSee(route('admin.caja'), false)
            ->assertSee(route('admin.cocina'), false);

        $this->actingAs($this->admin())->get('/admin/dashboard')
            ->assertOk()
            ->assertSee(route('admin.users'), false)
            ->assertSee(route('admin.roles'), false);
    }
}
