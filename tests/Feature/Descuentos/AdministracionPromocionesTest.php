<?php

namespace Tests\Feature\Descuentos;

use App\Models\Producto;
use App\Models\Promocion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3.1: módulo "Descuentos" (web y API). Solo administración crea, edita,
 * activa, desactiva y archiva; cocina y mesero solo consultan precios vigentes.
 * La protección está en las rutas (matriz de permisos), no en los botones.
 */
class AdministracionPromocionesTest extends TestCase
{
    use ConPromociones, ConUsuariosPorRol, RefreshDatabase;

    private Producto $mojito;

    private Producto $cerveza;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->mojito = Producto::create(['nombre' => 'Mojito', 'precio' => 30000, 'categoria' => 'Cocteles']);
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'Bebidas']);
        $this->enBogota('2026-12-29 15:00'); // martes
    }

    private function datos(array $extra = []): array
    {
        return $extra + [
            'nombre' => 'Martes de mojitos',
            'modalidad' => 'semanal',
            'porcentaje' => '5',
            'alcance' => 'productos',
            'dias_semana' => [2],
            'productos' => [$this->mojito->id],
            'activa' => '1',
        ];
    }

    public function test_admin_crea_edita_activa_desactiva_y_archiva_por_web(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/descuentos')->assertOk()->assertSee('Descuentos y Promociones')->assertSee('Ninguna promoción aplica hoy.');

        $this->post('/admin/descuentos', $this->datos())->assertRedirect(route('admin.descuentos'))->assertSessionHas('success');
        $promo = Promocion::firstOrFail();
        $this->assertSame(['Martes de mojitos', 'semanal', '5.00', 'productos', true, 1], [$promo->nombre, $promo->modalidad, $promo->porcentajeTexto(), $promo->alcance, $promo->activa, $promo->version]);
        $this->get('/admin/descuentos')->assertOk()->assertSee('Vigente ahora')->assertSee('$28.500');

        // Edición con la versión vista
        $this->post("/admin/descuentos/{$promo->id}", $this->datos(['nombre' => 'Martes y jueves', 'dias_semana' => [2, 4], 'porcentaje' => '7.5', 'version' => 1]))
            ->assertSessionHas('success');
        $promo->refresh();
        $this->assertSame(['Martes y jueves', '7.50', 2], [$promo->nombre, $promo->porcentajeTexto(), $promo->version]);
        $this->assertSame([2, 4], $promo->dias()->orderBy('dia_semana')->pluck('dia_semana')->map(fn ($d) => (int) $d)->all());

        // Formulario desactualizado (versión 1 ya no es la actual): se rechaza sin cambios
        $this->post("/admin/descuentos/{$promo->id}", $this->datos(['nombre' => 'Pisado', 'version' => 1]))->assertSessionHas('error');
        $this->assertSame('Martes y jueves', $promo->fresh()->nombre);

        $this->post("/admin/descuentos/{$promo->id}/estado", ['activa' => 0, 'version' => 2])->assertSessionHas('success');
        $this->assertFalse($promo->fresh()->activa);
        $this->post("/admin/descuentos/{$promo->id}/estado", ['activa' => 1, 'version' => 3])->assertSessionHas('success');
        $this->assertTrue($promo->fresh()->activa);
        $this->post("/admin/descuentos/{$promo->id}/archivar", ['version' => 4])->assertSessionHas('success');
        $this->assertNotNull($promo->fresh()->archivado_at);

        // Archivada: no se edita ni se reactiva
        $this->post("/admin/descuentos/{$promo->id}/estado", ['activa' => 1, 'version' => 5])->assertSessionHas('error');
        $this->post("/admin/descuentos/{$promo->id}", $this->datos(['version' => 5]))->assertSessionHas('error');
        $this->assertFalse($promo->fresh()->activa);
        $this->get('/admin/descuentos')->assertSee('Archivadas (historial)');
    }

    public function test_api_de_administracion_y_conflicto_de_version(): void
    {
        Sanctum::actingAs($this->admin());
        $r = $this->postJson('/api/descuentos', $this->datos(['alcance' => 'categorias', 'categorias' => ['bebidas'], 'productos' => null]))
            ->assertCreated()->assertJsonPath('promocion.categorias', ['Bebidas'])->assertJsonPath('promocion.version', 1);
        $id = $r->json('promocion.id');

        $this->putJson("/api/descuentos/{$id}", $this->datos(['version' => 1, 'porcentaje' => 12.5]))->assertOk()->assertJsonPath('promocion.porcentaje', '12.50');
        $this->putJson("/api/descuentos/{$id}", $this->datos(['version' => 1]))->assertStatus(409)->assertJsonPath('codigo', 'promocion_cambiada');
        $this->putJson("/api/descuentos/{$id}", $this->datos(['porcentaje' => '100']))->assertStatus(422);

        $lista = $this->getJson('/api/descuentos')->assertOk();
        $this->assertSame([$id], $lista->json('vigentes_en_dia'));
        $this->assertSame('America/Bogota', $lista->json('zona_horaria'));
        $this->assertSame([['producto_id' => $this->mojito->id, 'precio_final' => '26250.00', 'porcentaje' => '12.50']],
            collect($lista->json('precios_del_dia'))->map(fn ($p) => ['producto_id' => $p['producto_id'], 'precio_final' => $p['precio_final'], 'porcentaje' => $p['porcentaje']])->all());

        $this->postJson("/api/descuentos/{$id}/archivar", ['version' => 2])->assertOk();
        $this->postJson('/api/descuentos/999999/archivar', ['version' => 1])->assertStatus(404);
    }

    public function test_vista_previa_calcula_en_el_servidor_sin_guardar(): void
    {
        $this->actingAs($this->admin());
        $r = $this->postJson('/admin/descuentos/vista-previa', $this->datos(['alcance' => 'todos', 'porcentaje' => '10']))->assertOk();
        $this->assertSame(2, $r->json('total'));
        $this->assertSame(['Cerveza' => '7200.00', 'Mojito' => '27000.00'], collect($r->json('productos'))->pluck('precio_final', 'nombre')->all());
        $this->assertSame(0, Promocion::count(), 'la vista previa no guarda');
        $this->postJson('/admin/descuentos/vista-previa', $this->datos(['porcentaje' => '0']))->assertStatus(422);
    }

    public function test_cocina_y_mesero_no_administran_descuentos_ni_por_web_ni_por_api(): void
    {
        $promo = $this->promocion(['nombre' => 'Martes', 'dias_semana' => [2]]);
        foreach (['cocina' => $this->cocina(), 'mesero' => $this->mesero()] as $rol => $usuario) {
            $this->actingAs($usuario);
            // Web: redirección al panel con aviso (formularios) o 403 (AJAX); nunca se ejecuta
            $this->get('/admin/descuentos')->assertRedirect(route('admin.dashboard'))->assertSessionHas('acceso_denegado');
            $this->post('/admin/descuentos', $this->datos())->assertRedirect(route('admin.dashboard'));
            $this->postJson('/admin/descuentos', $this->datos())->assertForbidden();
            $this->postJson('/admin/descuentos/vista-previa', $this->datos())->assertForbidden();
            $this->post("/admin/descuentos/{$promo->id}", $this->datos(['version' => 1]))->assertRedirect(route('admin.dashboard'));
            $this->postJson("/admin/descuentos/{$promo->id}", $this->datos(['version' => 1]))->assertForbidden();
            $this->postJson("/admin/descuentos/{$promo->id}/estado", ['activa' => 0, 'version' => 1])->assertForbidden();
            $this->postJson("/admin/descuentos/{$promo->id}/archivar", ['version' => 1])->assertForbidden();
            $this->get('/admin/dashboard')->assertOk()->assertDontSee(route('admin.descuentos'), false);

            Sanctum::actingAs($usuario);
            $this->getJson('/api/descuentos')->assertForbidden();
            $this->postJson('/api/descuentos', $this->datos())->assertForbidden();
            $this->putJson("/api/descuentos/{$promo->id}", $this->datos(['version' => 1]))->assertForbidden();
            $this->postJson("/api/descuentos/{$promo->id}/estado", ['activa' => 0, 'version' => 1])->assertForbidden();
            $this->postJson("/api/descuentos/{$promo->id}/archivar", ['version' => 1])->assertForbidden();

            // Sí consultan los precios vigentes (solo hoy)
            $precios = $this->getJson('/api/precios-vigentes')->assertOk();
            $this->assertSame('27000.00', collect($precios->json('productos'))->firstWhere('producto_id', $this->mojito->id)['precio_final'], $rol);
            $this->getJson('/api/precios-vigentes?fecha=2026-12-30')->assertForbidden();
            $this->actingAs($usuario)->getJson('/admin/precios-vigentes')->assertOk();
        }
        $this->assertSame(['Martes', true, 1], [$promo->fresh()->nombre, $promo->fresh()->activa, $promo->fresh()->version]);
        $this->assertSame(1, Promocion::count());

        // Sin sesión
        auth()->forgetGuards();
        $this->get('/admin/descuentos')->assertRedirect();
        $this->getJson('/api/descuentos')->assertUnauthorized();
        $this->getJson('/api/precios-vigentes')->assertUnauthorized();
    }

    public function test_menu_muestra_descuentos_solo_al_administrador(): void
    {
        $this->actingAs($this->admin())->get('/admin/dashboard')->assertOk()->assertSee(route('admin.descuentos'), false);
        Sanctum::actingAs($this->admin());
        $this->getJson('/api/precios-vigentes?fecha=2026-12-30')->assertOk()->assertJsonPath('fecha', '2026-12-30');
    }

    public function test_consulta_por_dia_muestra_las_promociones_y_precios_de_ese_dia(): void
    {
        $this->promocion(['nombre' => 'Martes', 'porcentaje' => '10', 'dias_semana' => [2]]);
        $this->promocion(['nombre' => 'Fin de año', 'modalidad' => 'fechas', 'porcentaje' => '30', 'fechas' => ['2026-12-31'], 'alcance' => 'productos', 'productos' => [$this->cerveza->id]]);
        $this->actingAs($this->admin());

        $this->get('/admin/descuentos?dia=2026-12-31')->assertOk()
            ->assertSee('1 promoción(es), 1 producto(s) con descuento')->assertSee('$5.600');
        $this->get('/admin/descuentos?dia=2027-01-05')->assertOk()
            ->assertSee('1 promoción(es), 2 producto(s) con descuento')->assertSee('$27.000');
        $this->get('/admin/descuentos?dia=invalida')->assertOk(); // fecha inválida: se usa hoy
    }

    public function test_los_nombres_de_promociones_no_se_insertan_como_html(): void
    {
        $this->promocion(['nombre' => '<script>alert(1)</script>', 'dias_semana' => [2]]);
        $this->actingAs($this->admin())->get('/admin/descuentos')->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_la_migracion_no_altera_ventas_anteriores(): void
    {
        // Las líneas registradas antes de la etapa no tienen instantánea comercial
        $this->assertSame(0, DB::table('productosxfactura')->whereNotNull('precio_original')->count());
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumns('productosxfactura', ['precio_original', 'promocion_id', 'promocion_nombre', 'descuento_porcentaje', 'descuento_unitario']));
    }
}
