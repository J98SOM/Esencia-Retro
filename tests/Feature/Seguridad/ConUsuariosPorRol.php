<?php

namespace Tests\Feature\Seguridad;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Models\Producto;
use App\Models\ProductoXFactura;

/**
 * Utilidades compartidas por las pruebas de autorización.
 */
trait ConUsuariosPorRol
{
    protected function prepararEscenario(): void
    {
        $this->withoutVite();
        $this->seed(RoleSeeder::class);
    }

    /**
     * Crea un usuario con el rol indicado. null => sin rol; un nombre que no
     * existe se crea como rol (sirve para probar roles desconocidos).
     */
    protected function usuario(?string $rol): User
    {
        $roleId = $rol === null ? null : Role::firstOrCreate(['name' => $rol])->id;

        return User::factory()->create(['role_id' => $roleId]);
    }

    protected function admin(): User
    {
        return $this->usuario('admin');
    }

    protected function cocina(): User
    {
        return $this->usuario('cocina');
    }

    protected function mesero(): User
    {
        return $this->usuario('mesero');
    }

    protected function abrirCaja(): AperturaCaja
    {
        return AperturaCaja::create([
            'trabajador' => 'Pruebas',
            'last_factura_id' => 0,
            'monto_inicial' => 0,
            'fecha_apertura' => now(),
            'estado' => 'abierta',
        ]);
    }

    protected function mesaNormal(): Mesa
    {
        return Mesa::create(['nombre' => 'Mesa 1', 'capacidad' => 4, 'es_admin' => false]);
    }

    protected function mesaAdministrativa(?string $password = 'clave-mesa-admin'): Mesa
    {
        return Mesa::create([
            'nombre' => 'Reservado Gerencia',
            'capacidad' => 4,
            'es_admin' => true,
            'password' => $password ? Hash::make($password) : null,
        ]);
    }

    /**
     * Factura POS de 10.000 con un ítem real (1 x 10.000): desde la etapa 04 el
     * total de un cobro se calcula siempre desde los ítems registrados.
     */
    protected function facturaPos(?Mesa $mesa = null, string $estatus = 'pendiente'): Factura
    {
        $factura = Factura::create([
            'tipo' => 'pos',
            'numero_orden' => '0001',
            'fecha' => now(),
            'mesa_id' => $mesa?->id,
            'estatus' => $estatus,
            'monto_total' => 10000,
            'cambio' => 0,
        ]);
        ProductoXFactura::create([
            'factura_id' => $factura->id,
            'producto_id' => Producto::create(['nombre' => 'Producto de prueba', 'precio' => 10000, 'categoria' => 'comida'])->id,
            'cantidad' => 1,
            'precio_unitario' => 10000,
            'descripcion' => 'Producto de prueba',
        ]);

        return $factura;
    }

    protected function claveUnica(): string
    {
        return 'prueba-'.Str::uuid();
    }

    /**
     * Cobro de la mesa por el formulario real: identifica la factura pendiente
     * (o la indicada) y envía una clave de idempotencia nueva.
     */
    protected function cobrarMesa(Mesa $mesa, array $montos, ?Factura $factura = null, array $extra = [], bool $json = false)
    {
        $factura ??= Factura::where('mesa_id', $mesa->id)->where('tipo', 'pos')->latest('id')->firstOrFail();
        $datos = $montos + $extra + ['factura_id' => $factura->id, 'idempotency_key' => $this->claveUnica()];

        return $json
            ? $this->postJson("/admin/mesas/{$mesa->id}/checkout/pay", $datos, ['X-Requested-With' => 'XMLHttpRequest'])
            : $this->post("/admin/mesas/{$mesa->id}/checkout/pay", $datos);
    }

    protected function facturaAlquiler(): Factura
    {
        return Factura::create([
            'tipo' => 'evento',
            'numero_orden' => '0001',
            'fecha' => now(),
            'persona' => 'Cliente Evento',
            'estatus' => 'pendiente',
            'monto_total' => 350000,
            'cambio' => 0,
        ]);
    }

    /** Respuesta web de acceso denegado: redirección al dashboard con mensaje. */
    protected function assertDenegadoWeb($response): void
    {
        $response->assertRedirect(route('admin.dashboard'));
        $response->assertSessionHas('acceso_denegado');
    }
}
