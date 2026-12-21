<?php

namespace Tests\Feature\Seguridad;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Gestión de usuarios y roles: solo administración, sin escalada de privilegios
 * y con protección del último administrador (web y API).
 */
class UsuariosYRolesTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
    }

    private function rolId(string $nombre): int
    {
        return Role::where('name', $nombre)->value('id');
    }

    public function test_cocina_y_mesero_no_pueden_crear_administradores_por_web(): void
    {
        foreach (['cocina', 'mesero'] as $rol) {
            $this->actingAs($this->usuario($rol));
            $this->assertDenegadoWeb($this->post('/admin/users', [
                'name' => 'Intruso', 'email' => "intruso-{$rol}@example.com",
                'password' => 'secreto-123', 'role_id' => $this->rolId('admin'),
            ]));
        }

        $this->assertDatabaseMissing('users', ['email' => 'intruso-cocina@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'intruso-mesero@example.com']);
    }

    public function test_cocina_y_mesero_no_pueden_crear_administradores_por_api(): void
    {
        foreach (['cocina', 'mesero'] as $rol) {
            Sanctum::actingAs($this->usuario($rol));
            $this->postJson('/api/users', [
                'name' => 'Intruso', 'email' => "api-{$rol}@example.com",
                'password' => 'secreto-1234', 'role_id' => $this->rolId('admin'),
            ])->assertForbidden();
        }

        $this->assertDatabaseMissing('users', ['email' => 'api-cocina@example.com']);
        $this->assertDatabaseMissing('users', ['email' => 'api-mesero@example.com']);
    }

    public function test_usuario_no_admin_no_puede_cambiar_su_propio_rol(): void
    {
        $mesero = $this->mesero();
        $idMesero = $this->rolId('mesero');

        // Web
        $this->actingAs($mesero);
        $this->assertDenegadoWeb($this->post("/admin/users/{$mesero->id}", [
            'name' => $mesero->name, 'email' => $mesero->email, 'role_id' => $this->rolId('admin'),
        ]));

        // API
        Sanctum::actingAs($mesero);
        $this->putJson("/api/users/{$mesero->id}", ['role_id' => $this->rolId('admin')])->assertForbidden();

        $this->assertSame($idMesero, (int) $mesero->fresh()->role_id);
    }

    public function test_cocina_no_puede_eliminar_usuarios(): void
    {
        $victima = $this->mesero();

        $this->actingAs($this->cocina());
        $this->assertDenegadoWeb($this->post("/admin/users/{$victima->id}/delete"));

        Sanctum::actingAs($this->cocina());
        $this->deleteJson("/api/users/{$victima->id}")->assertForbidden();

        $this->assertDatabaseHas('users', ['id' => $victima->id]);
    }

    public function test_columna_role_legada_no_otorga_privilegios(): void
    {
        $mesero = $this->mesero();
        // La columna "role" (texto) se ignora: la única fuente es role_id -> roles.name
        User::whereKey($mesero->id)->update(['role' => 'admin']);

        $this->actingAs($mesero->fresh());
        $this->assertDenegadoWeb($this->get('/admin/users'));
        $this->assertFalse($mesero->fresh()->esAdmin());
    }

    public function test_admin_puede_crear_y_editar_usuarios(): void
    {
        $this->actingAs($this->admin());

        $this->post('/admin/users', [
            'name' => 'Nuevo Mesero', 'email' => 'nuevo@example.com',
            'password' => 'secreto-123', 'role_id' => $this->rolId('mesero'),
        ])->assertRedirect(route('admin.users'))->assertSessionHas('success');

        $nuevo = User::where('email', 'nuevo@example.com')->firstOrFail();
        $this->assertSame('mesero', $nuevo->rolNormalizado());

        $this->post("/admin/users/{$nuevo->id}", [
            'name' => 'Nuevo Cocinero', 'email' => 'nuevo@example.com', 'role_id' => $this->rolId('cocina'),
        ])->assertSessionHas('success');

        $this->assertSame('cocina', $nuevo->fresh()->rolNormalizado());
    }

    public function test_no_se_puede_degradar_ni_eliminar_al_ultimo_admin_por_web(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->post("/admin/users/{$admin->id}", [
            'name' => $admin->name, 'email' => $admin->email, 'role_id' => $this->rolId('mesero'),
        ])->assertRedirect(route('admin.users'))->assertSessionHas('acceso_denegado');

        $this->post("/admin/users/{$admin->id}/delete")
            ->assertRedirect(route('admin.users'))->assertSessionHas('acceso_denegado');

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role_id' => $this->rolId('admin')]);
    }

    public function test_no_se_puede_degradar_ni_eliminar_al_ultimo_admin_por_api(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $this->putJson("/api/users/{$admin->id}", ['role_id' => $this->rolId('cocina')])->assertStatus(422);
        $this->putJson("/api/users/{$admin->id}", ['role_id' => null])->assertStatus(422);
        $this->deleteJson("/api/users/{$admin->id}")->assertStatus(422);

        $this->assertDatabaseHas('users', ['id' => $admin->id, 'role_id' => $this->rolId('admin')]);
    }

    public function test_con_dos_admins_si_se_puede_degradar_a_uno(): void
    {
        $admin = $this->admin();
        $otro = $this->admin();
        $this->actingAs($admin);

        $this->post("/admin/users/{$otro->id}", [
            'name' => $otro->name, 'email' => $otro->email, 'role_id' => $this->rolId('mesero'),
        ])->assertSessionHas('success');

        $this->assertSame('mesero', $otro->fresh()->rolNormalizado());

        // Ahora $admin es el último: ya no puede eliminarse
        $this->post("/admin/users/{$admin->id}/delete")->assertSessionHas('acceso_denegado');
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
    }

    public function test_cocina_y_mesero_no_gestionan_roles(): void
    {
        $idAdmin = $this->rolId('admin');

        foreach (['cocina', 'mesero'] as $rol) {
            $usuario = $this->usuario($rol);

            $this->actingAs($usuario);
            $this->assertDenegadoWeb($this->post('/admin/roles', ['name' => "nuevo-{$rol}"]));
            $this->assertDenegadoWeb($this->post("/admin/roles/{$idAdmin}", ['name' => 'hackeado']));
            $this->assertDenegadoWeb($this->post("/admin/roles/{$idAdmin}/delete"));

            Sanctum::actingAs($usuario);
            $this->getJson('/api/roles')->assertForbidden();
            $this->postJson('/api/roles', ['name' => "api-{$rol}"])->assertForbidden();
            $this->putJson("/api/roles/{$idAdmin}", ['name' => 'hackeado'])->assertForbidden();
            $this->deleteJson("/api/roles/{$idAdmin}")->assertForbidden();
        }

        $this->assertDatabaseCount('roles', 3); // solo los 3 del sistema: no se creó ninguno
        $this->assertDatabaseHas('roles', ['id' => $idAdmin, 'name' => 'admin']);
    }

    public function test_roles_del_sistema_no_se_pueden_renombrar_ni_eliminar(): void
    {
        $idAdmin = $this->rolId('admin');
        $admin = $this->admin();

        $this->actingAs($admin);
        $this->post("/admin/roles/{$idAdmin}", ['name' => 'superusuario'])->assertSessionHas('acceso_denegado');
        $this->post("/admin/roles/{$idAdmin}/delete")->assertSessionHas('acceso_denegado');

        Sanctum::actingAs($admin);
        $this->putJson("/api/roles/{$idAdmin}", ['name' => 'superusuario'])->assertStatus(422);
        $this->deleteJson("/api/roles/{$idAdmin}")->assertStatus(422);

        $this->assertDatabaseHas('roles', ['id' => $idAdmin, 'name' => 'admin']);
    }

    public function test_admin_puede_crear_y_eliminar_roles_personalizados(): void
    {
        $this->actingAs($this->admin());

        $this->post('/admin/roles', ['name' => 'auditor'])->assertSessionHas('success');
        $rol = Role::where('name', 'auditor')->firstOrFail();

        $this->post("/admin/roles/{$rol->id}/delete")->assertSessionHas('success');
        $this->assertDatabaseMissing('roles', ['name' => 'auditor']);
    }
}
