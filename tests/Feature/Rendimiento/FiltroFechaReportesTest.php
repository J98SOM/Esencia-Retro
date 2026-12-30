<?php

namespace Tests\Feature\Rendimiento;

use App\Models\Producto;
use App\Support\Reportes\ReporteVentas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.4 - D: el filtro de fecha indexable selecciona exactamente las mismas
 * facturas que FECHA_SQL BETWEEN, el índice existe (migración nueva, repetible) y
 * los rankings tienen un desempate fijo.
 */
class FiltroFechaReportesTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private const INDICE = 'facturas_reporte_fecha_index';

    private function factura(?string $pagada, ?string $creada, ?string $fecha, string $estatus = 'pagada', string $tipo = 'pos'): int
    {
        return DB::table('facturas')->insertGetId(['tipo' => $tipo, 'numero_orden' => (string) random_int(1, 999999), 'estatus' => $estatus,
            'monto_total' => 1000, 'cambio' => 0, 'pagada_at' => $pagada, 'created_at' => $creada, 'fecha' => $fecha, 'updated_at' => $creada]);
    }

    private function ids(callable $filtro): array
    {
        return $filtro(DB::table('facturas'))->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public function test_mismas_facturas_que_la_expresion_original(): void
    {
        // Cobro registrado / solo creación / solo fecha del pedido, en los bordes exactos y fuera
        foreach (['2026-12-20 00:00:00', '2026-12-20 23:59:59', '2026-12-19 23:59:59', '2026-12-21 00:00:00', '2026-12-20 12:30:00'] as $t) {
            $this->factura($t, '2026-11-01 10:00:00', '2026-11-01');           // cobro manda aunque la creación esté fuera
            $this->factura(null, $t, '2026-11-01');                            // sin cobro: creación
            $this->factura($t, null, null);
        }
        $this->factura('2026-11-01 10:00:00', '2026-12-20 10:00:00', '2026-12-20'); // cobro fuera, creación dentro: fuera
        foreach (['2026-12-19', '2026-12-20', '2026-12-21'] as $dia) {
            $this->factura(null, null, $dia);                                  // solo fecha: 00:00:00 de ese día
        }
        $this->factura(null, null, null);                                      // sin ninguna fecha: nunca entra

        $rangos = [
            ['2026-12-20 00:00:00', '2026-12-20 23:59:59'],
            ['2026-12-20 00:00:01', '2026-12-21 00:00:00'],
            ['2026-12-19 18:00:00', '2026-12-20 03:30:59'],
            ['2026-12-21 00:00:00', '2026-12-20 00:00:00'],                   // invertido: ninguna
            ['2000-01-01 00:00:00', '2100-12-31 23:59:59'],                   // fuera de la ventana: expresión original
            ['1969-06-01 00:00:00', '2026-12-20 12:00:00'],
            ['2026-01-01 00:00:00', '2038-01-20 00:00:00'],
            ['1970-01-03 00:00:00', '2038-01-17 00:00:00'],                   // límites exactos de la ventana
        ];
        foreach ($rangos as [$desde, $hasta]) {
            $original = $this->ids(fn ($q) => $q->whereBetween(DB::raw(ReporteVentas::FECHA_SQL), [$desde, $hasta]));
            $nuevo = $this->ids(fn ($q) => ReporteVentas::filtrarPorFecha($q, $desde, $hasta));
            $this->assertSame($original, $nuevo, "rango $desde - $hasta");
        }
        $this->assertCount(10, $this->ids(fn ($q) => ReporteVentas::filtrarPorFecha($q, '2026-12-20 00:00:00', '2026-12-20 23:59:59')));
    }

    public function test_fuera_de_la_ventana_usa_la_expresion_original_y_dentro_la_indexable(): void
    {
        $sql = fn ($desde, $hasta) => ReporteVentas::filtrarPorFecha(DB::table('facturas'), $desde, $hasta)->toSql();
        $this->assertStringContainsString('COALESCE', $sql('2000-01-01 00:00:00', '2100-12-31 23:59:59'));
        $this->assertStringContainsString('COALESCE', $sql('1969-01-01 00:00:00', '2026-01-01 00:00:00'));
        $this->assertStringNotContainsString('COALESCE', $sql('2026-12-20 00:00:00', '2026-12-20 23:59:59'));
        $this->assertStringContainsString('`facturas`.`pagada_at` between', $sql('2026-12-20 00:00:00', '2026-12-20 23:59:59'));
    }

    public function test_la_migracion_crea_el_indice_y_es_repetible(): void
    {
        $this->assertTrue(Schema::hasIndex('facturas', self::INDICE));
        $columnas = collect(Schema::getIndexes('facturas'))->firstWhere('name', self::INDICE)['columns'];
        $this->assertSame(['pagada_at', 'created_at', 'fecha', 'tipo'], $columnas);
        $this->assertTrue(Schema::hasIndex('facturas', 'facturas_pagada_at_index'), 'los índices existentes se conservan');

        $migracion = require database_path('migrations/2026_12_29_100000_agrega_indice_reporte_fecha_a_facturas.php');
        $migracion->up(); // ya existe: no falla ni duplica
        $this->assertSame(1, collect(Schema::getIndexes('facturas'))->where('name', self::INDICE)->count());
    }

    public function test_desempate_fijo_en_el_ranking_de_productos(): void
    {
        $this->prepararEscenario();
        $b = Producto::create(['nombre' => 'B', 'precio' => 1000, 'categoria' => 'bebidas']);
        $a = Producto::create(['nombre' => 'A', 'precio' => 2000, 'categoria' => 'bebidas']);
        $hoy = now()->format('Y-m-d H:i:s');
        foreach ([$a, $b] as $producto) { // misma cantidad vendida: empate
            $id = $this->factura($hoy, $hoy, now()->toDateString());
            DB::table('productosxfactura')->insert(['factura_id' => $id, 'producto_id' => $producto->id, 'cantidad' => 2,
                'precio_unitario' => $producto->precio, 'descripcion' => $producto->nombre]);
        }
        $nombres = ReporteVentas::desdeRequest(new Request(['periodo' => 'diario']))->productos()->pluck('nombre')->all();
        $this->assertSame(['B', 'A'], $nombres, 'empate: por id de producto (B se creó primero)');
    }
}
