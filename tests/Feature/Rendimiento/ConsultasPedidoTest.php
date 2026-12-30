<?php

namespace Tests\Feature\Rendimiento;

use App\Models\EstatusXFactura;
use App\Models\Factura;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Models\User;
use App\Support\Descuentos\PreciosPromocionales;
use App\Support\Ventas\EdicionPetaco;
use App\Support\Ventas\PedidoPos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.4 - E: consultas por ítem eliminadas sin cambiar resultados.
 * - itemPendienteAcumulable: bebidas y estados de todos los candidatos en dos consultas.
 * - estadosPreparacion: igual a estadoPreparacion ítem por ítem.
 * - EdicionPetaco::versionCargada: igual a version() (la que valida al guardar).
 * - Usuarios: el rol se precarga (sin una consulta por usuario).
 */
class ConsultasPedidoTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private Producto $cerveza;

    private Factura $factura;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        $this->cerveza = Producto::create(['nombre' => 'Cerveza', 'precio' => 8000, 'categoria' => 'bebidas']);
        $this->factura = Factura::create(['tipo' => 'pos', 'numero_orden' => '0001', 'fecha' => now(), 'mesa_id' => $this->mesaNormal()->id,
            'estatus' => 'pendiente', 'monto_total' => 0, 'cambio' => 0]);
    }

    private function linea(?Producto $producto = null, array $estados = [], array $bebidas = []): ProductoXFactura
    {
        $producto ??= $this->cerveza;
        $item = ProductoXFactura::create(['factura_id' => $this->factura->id, 'producto_id' => $producto->id, 'cantidad' => 1,
            'precio_unitario' => $producto->precio, 'descripcion' => $producto->nombre]);
        foreach ($estados as $estado) {
            EstatusXFactura::create(['productosxfactura_id' => $item->id, 'estatus' => $estado]);
        }
        foreach ($bebidas as [$bebida, $cantidad]) {
            PetacoProducto::create(['productosxfactura_id' => $item->id, 'producto_id' => $bebida->id, 'cantidad' => $cantidad]);
        }

        return $item;
    }

    private function consultas(callable $accion): array
    {
        $sql = [];
        DB::listen(function ($q) use (&$sql) { $sql[] = $q->sql; });
        $resultado = $accion();

        return [$resultado, count($sql)];
    }

    /** La lógica anterior (una consulta de bebidas y otra de estado por candidato), como referencia. */
    private function acumulableAnterior(int $productoId, $comercial): ?int
    {
        foreach (ProductoXFactura::where('factura_id', $this->factura->id)->where('producto_id', $productoId)->orderByDesc('id')->get() as $item) {
            if (! \App\Support\Descuentos\PrecioComercial::desdeLinea($item)->coincideCon($comercial)) {
                continue;
            }
            if (PetacoProducto::where('productosxfactura_id', $item->id)->exists()) {
                continue;
            }
            if (PedidoPos::estadoPreparacion($item) === \App\Support\Cocina\PedidosCocina::PENDIENTE) {
                return $item->id;
            }
        }

        return null;
    }

    private function acumulable(): ?int
    {
        $comercial = PreciosPromocionales::resolverUno($this->cerveza);

        return DB::transaction(function () use ($comercial) {
            [$item, $n] = $this->consultas(fn () => PedidoPos::itemPendienteAcumulable($this->factura, $this->cerveza->id, $comercial));
            $this->assertLessThanOrEqual(3, $n, 'candidatos + bebidas + estados, sin importar cuántos candidatos haya');
            $this->assertSame($this->acumulableAnterior($this->cerveza->id, $comercial), $item?->id, 'mismo resultado que la lógica anterior');

            return $item?->id;
        });
    }

    public function test_item_acumulable_igual_que_antes_con_consultas_constantes(): void
    {
        $this->assertNull($this->acumulable(), 'sin líneas');

        $entregada = $this->linea(null, ['pendiente', 'preparando', 'entregado']);
        $this->assertNull($this->acumulable(), 'solo una línea entregada');

        $pendiente = $this->linea(null, ['pendiente']);
        $this->linea(null, ['pendiente', 'preparando']);
        $this->linea(null, ['pendiente'], [[$this->cerveza, 2]]); // con bebidas registradas: nunca acumula
        $this->assertSame($pendiente->id, $this->acumulable(), 'la más reciente pendiente sin bebidas');

        $sinRegistro = $this->linea(); // sin registro de estado: pendiente
        $this->assertSame($sinRegistro->id, $this->acumulable());

        $otroPrecio = $this->linea();
        $otroPrecio->forceFill(['precio_unitario' => 9000])->save(); // otra información comercial: no coincide
        $this->assertSame($sinRegistro->id, $this->acumulable());

        for ($i = 0; $i < 10; $i++) {
            $this->linea(null, ['pendiente', 'entregado']);
        }
        $this->assertSame($sinRegistro->id, $this->acumulable(), 'muchos candidatos: mismas consultas');
        $this->assertNotNull($entregada);
    }

    public function test_estados_en_lote_iguales_a_los_individuales(): void
    {
        $items = [
            $this->linea(),
            $this->linea(null, ['pendiente']),
            $this->linea(null, ['pendiente', 'preparando']),
            $this->linea(null, ['pendiente', 'preparando', 'entregado']),
            $this->linea(null, ['entregado', 'pendiente']),
            $this->linea(null, ['  Preparando ']),
        ];
        $ids = array_map(fn ($i) => $i->id, $items);
        [$lote, $n] = $this->consultas(fn () => PedidoPos::estadosPreparacion($ids));
        $this->assertSame(1, $n);
        foreach ($items as $item) {
            $this->assertSame(PedidoPos::estadoPreparacion($item), $lote[$item->id], "ítem {$item->id}");
        }
        $this->assertSame($ids, array_keys($lote));
    }

    public function test_version_del_petaco_con_relacion_cargada_igual_a_la_de_la_base(): void
    {
        $gaseosa = Producto::create(['nombre' => 'Gaseosa', 'precio' => 5000, 'categoria' => 'bebidas']);
        $petaco = Producto::create(['nombre' => 'Petaco', 'precio' => 60000, 'categoria' => 'petaco']);
        $item = $this->linea($petaco, [], [[$gaseosa, 3], [$this->cerveza, 2], [$gaseosa, 1]]);
        $vacio = $this->linea($petaco);

        foreach ([$item, $vacio] as $linea) {
            $cargado = ProductoXFactura::with('petacoItems')->findOrFail($linea->id);
            [$version, $n] = $this->consultas(fn () => EdicionPetaco::versionCargada($cargado));
            $this->assertSame(0, $n);
            $this->assertSame(EdicionPetaco::version($linea->fresh()), $version);
        }
        // Sin la relación cargada consulta la base (mismo resultado)
        $this->assertSame(EdicionPetaco::version($item), EdicionPetaco::versionCargada(ProductoXFactura::findOrFail($item->id)));
    }

    public function test_listado_de_usuarios_sin_una_consulta_por_usuario(): void
    {
        $admin = $this->admin();
        $contar = function () use ($admin) {
            [, $n] = $this->consultas(fn () => $this->actingAs($admin)->get('/admin/users')->assertOk());

            return $n;
        };
        $contar(); // calentamiento: la primera petición carga el rol del usuario autenticado
        $base = $contar();
        foreach (['cocina', 'mesero', 'admin'] as $rol) {
            $this->usuario($rol);
            $this->usuario($rol);
        }
        $this->assertSame($base, $contar());
        $this->assertSame(User::count(), preg_match_all('/openEditModal\(\d+,/', $this->actingAs($admin)->get('/admin/users')->getContent())); // una fila por usuario
    }
}
