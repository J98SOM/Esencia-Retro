<?php

namespace Tests\Concurrencia;

use App\Models\Factura;
use App\Models\Inventario;
use App\Models\PagoAlquiler;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Alquiler\CuentaAlquiler;
use App\Support\Inventario\Existencias;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.1 con concurrencia REAL (procesos PHP y conexiones MySQL
 * independientes): abonos simultáneos, reintentos simultáneos del mismo abono,
 * ediciones simultáneas con la misma revisión y edición frente a pago.
 */
class ConcurrenciaAlquileresTest extends TestCase
{
    use ConUsuariosPorRol, ConcurrenciaReal;

    private Producto $vino;

    private Inventario $botellas;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
        $this->vino = Producto::create(['nombre' => 'Vino', 'precio' => 40000, 'categoria' => 'bebidas']);
        $this->botellas = Inventario::create(['producto_id' => $this->vino->id, 'nombre' => 'Botella vino', 'stock_inicial' => 50,
            'stock_minimo' => 0, 'unidad_medida' => 'und', 'descuento_inventario' => 1]);
        Existencias::registrarAlta($this->botellas);
    }

    /** Alquiler de 500.000 creado por la ruta real (confirmado para los workers). */
    private function alquiler($admin): Factura
    {
        $id = $this->actingAs($admin)->postJson('/admin/alquiler/store', ['invoice' => [
            'fecha' => '2026-12-24', 'cliente' => ['nombre' => 'Cliente', 'nit' => '1'],
            'items' => [['desc' => 'Salón', 'cant' => 1, 'precio' => 420000], ['desc' => 'Vino', 'cant' => 2, 'precio' => 40000, 'producto_id' => $this->vino->id]],
        ]])->assertCreated()->json('factura_id');

        return Factura::findOrFail($id);
    }

    private function pago(int $usuarioId, int $facturaId, array $pagos, ?string $clave = null): array
    {
        return ['metodo' => 'POST', 'uri' => "/admin/alquiler/{$facturaId}/pagos", 'usuario_id' => $usuarioId, 'json' => true,
            'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest', 'Idempotency-Key' => $clave ?? 'conc-'.Str::uuid()],
            'datos' => ['pagos' => $pagos]];
    }

    private function edicion(int $usuarioId, int $facturaId, int $revision, array $extra): array
    {
        return ['metodo' => 'POST', 'uri' => '/admin/alquiler/update', 'usuario_id' => $usuarioId, 'json' => true,
            'cabeceras' => ['X-Requested-With' => 'XMLHttpRequest'],
            'datos' => ['invoice' => $extra + ['factura_id' => $facturaId, 'revision' => $revision]]];
    }

    private function estados(array $resultados): array
    {
        $estados = array_map(fn ($r) => $r['status'], $resultados);
        sort($estados);

        return $estados;
    }

    public function test_abonos_simultaneos_no_superan_el_saldo(): void
    {
        $admin = $this->admin();
        $factura = $this->alquiler($admin);

        // 4 abonos de 200.000 sobre un saldo de 500.000: solo caben 2
        $resultados = $this->enParalelo(array_map(fn () => $this->pago($admin->id, $factura->id, [['metodo' => 'efectivo', 'valor' => 200000]]), range(1, 4)));

        $this->assertSame([201, 201, 422, 422], $this->estados($resultados), json_encode($resultados));
        $cuenta = CuentaAlquiler::para($factura->fresh());
        $this->assertSame(40000000, $cuenta->pagado);
        $this->assertSame(10000000, $cuenta->saldo());
        $this->assertSame(2, PagoAlquiler::count());
        $this->assertSame(2, (int) $factura->fresh()->revision);
    }

    public function test_reintentos_simultaneos_del_mismo_abono_registran_un_solo_pago(): void
    {
        $admin = $this->admin();
        $factura = $this->alquiler($admin);
        $clave = 'conc-'.Str::uuid();

        $resultados = $this->enParalelo(array_map(fn () => $this->pago($admin->id, $factura->id, [['metodo' => 'qr', 'valor' => 150000]], $clave), range(1, 5)));

        $this->assertSame([200, 200, 200, 200, 201], $this->estados($resultados), json_encode($resultados));
        $this->assertSame(1, PagoAlquiler::count());
        $this->assertSame(15000000, CuentaAlquiler::para($factura->fresh())->pagado);
    }

    public function test_pago_que_completa_el_saldo_frente_a_otros_abonos(): void
    {
        $admin = $this->admin();
        $factura = $this->alquiler($admin);
        $peticiones = [$this->pago($admin->id, $factura->id, [['metodo' => 'tarjeta', 'valor' => 500000]])];
        for ($i = 0; $i < 3; $i++) {
            $peticiones[] = $this->pago($admin->id, $factura->id, [['metodo' => 'efectivo', 'valor' => 100000]]);
        }
        $resultados = $this->enParalelo($peticiones);

        $cuenta = CuentaAlquiler::para($factura->fresh());
        $this->assertLessThanOrEqual($cuenta->total, $cuenta->pagado, json_encode($resultados));
        $this->assertSame((int) round(PagoAlquiler::sum('valor') * 100), $cuenta->pagado);
        $exitosos = array_filter($resultados, fn ($r) => $r['status'] === 201);
        $this->assertNotEmpty($exitosos);
        foreach ($resultados as $r) {
            $this->assertContains($r['status'], [201, 409, 422], json_encode($r));
        }
        $this->assertSame($cuenta->estado === CuentaAlquiler::PAGADO, $factura->fresh()->estatus === 'pagada');
    }

    public function test_ediciones_simultaneas_con_la_misma_revision_solo_aplica_una(): void
    {
        $admin = $this->admin();
        $factura = $this->alquiler($admin);
        $lineas = ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get()
            ->map(fn ($l) => ['id' => $l->id, 'desc' => $l->descripcion, 'cant' => (string) $l->cantidad, 'precio' => (string) $l->precio_unitario, 'producto_id' => $l->producto_id])->all();
        $peticiones = [];
        foreach ([3, 4, 5, 6] as $cantidad) {
            $items = $lineas;
            $items[1]['cant'] = $cantidad;
            $peticiones[] = $this->edicion($admin->id, $factura->id, 0, ['items' => $items, 'observaciones' => "Versión {$cantidad}"]);
        }
        $resultados = $this->enParalelo($peticiones);

        $this->assertSame([200, 409, 409, 409], $this->estados($resultados), json_encode($resultados));
        $ganadora = (int) ProductoXFactura::where('factura_id', $factura->id)->where('producto_id', $this->vino->id)->value('cantidad');
        $this->assertSame("Versión {$ganadora}", $factura->fresh()->observaciones);
        $this->assertSame(50 - $ganadora, (int) $this->botellas->fresh()->stock_inicial, 'Inventario ajustado una sola vez');
        $this->assertSame(1, (int) $factura->fresh()->revision);
        $this->assertSame((int) $this->botellas->fresh()->stock_inicial, (int) DB::table('movimientos_inventario')->sum('cantidad'));
    }

    public function test_edicion_de_cantidades_frente_a_un_pago_simultaneo(): void
    {
        $admin = $this->admin();
        $factura = $this->alquiler($admin);
        $lineas = ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get()
            ->map(fn ($l) => ['id' => $l->id, 'desc' => $l->descripcion, 'cant' => (string) $l->cantidad, 'precio' => (string) $l->precio_unitario, 'producto_id' => $l->producto_id])->all();
        $lineas[1]['cant'] = 1; // reduce el total a 460.000

        $resultados = $this->enParalelo([
            $this->edicion($admin->id, $factura->id, 0, ['items' => $lineas]),
            $this->pago($admin->id, $factura->id, [['metodo' => 'efectivo', 'valor' => 500000]]),
        ]);

        $edicion = $resultados[0]['status'];
        $pago = $resultados[1]['status'];
        $cuenta = CuentaAlquiler::para($factura->fresh());
        if ($pago === 201) {
            // El pago llegó primero: la edición (revisión vieja o cambio financiero) se rechaza
            $this->assertSame(409, $edicion, json_encode($resultados));
            $this->assertSame(50000000, $cuenta->total);
            $this->assertSame(CuentaAlquiler::PAGADO, $cuenta->estado);
            $this->assertSame(48, (int) $this->botellas->fresh()->stock_inicial);
        } else {
            // La edición llegó primero: el pago de 500.000 supera el nuevo saldo de 460.000
            $this->assertSame(200, $edicion, json_encode($resultados));
            $this->assertSame(422, $pago, json_encode($resultados));
            $this->assertSame(46000000, $cuenta->total);
            $this->assertSame(0, $cuenta->pagado);
            $this->assertSame(49, (int) $this->botellas->fresh()->stock_inicial);
        }
        $this->assertLessThanOrEqual($cuenta->total, $cuenta->pagado);
    }
}
