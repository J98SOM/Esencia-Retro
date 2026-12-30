<?php

namespace Tests\Feature\Rendimiento;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.4 - G: la exportación CSV procesa las facturas por lotes de 1.000 y
 * conserva el contenido completo, el orden (fecha de referencia, id), los importes
 * y las observaciones de cada factura aunque caigan en lotes distintos.
 */
class ExportacionPorLotesTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    public function test_exportacion_de_varios_lotes_completa_y_ordenada(): void
    {
        $this->prepararEscenario();
        $base = now()->startOfDay()->addHours(10);
        $facturas = [];
        $esperado = []; // [fecha de referencia, id, monto en centavos, efectivo neto, observación?]
        for ($i = 0; $i < 2350; $i++) {
            // Fechas desordenadas respecto al id: el orden del CSV no puede ser el de inserción
            $momento = $base->copy()->addSeconds(($i * 7919) % 36000)->format('Y-m-d H:i:s');
            $sinCobro = $i % 9 === 0; // histórica: fecha de referencia = creación
            $facturas[] = ['tipo' => 'pos', 'numero_orden' => sprintf('%04d', $i + 1), 'estatus' => $i % 13 === 0 ? 'Pagado' : 'pagada',
                'monto_total' => 1000 + $i, 'cambio' => $i % 5 === 0 ? 200 : 0, 'fecha' => $base->toDateString(),
                'pagada_at' => $sinCobro ? null : $momento, 'created_at' => $momento, 'updated_at' => $momento];
        }
        foreach (array_chunk($facturas, 500) as $parte) {
            DB::table('facturas')->insert($parte);
        }
        $filas = DB::table('facturas')->orderBy('id')->get(['id', 'monto_total', 'cambio', 'pagada_at', 'created_at']);
        $pagos = [];
        foreach ($filas as $n => $f) {
            if ($n % 211 === 7) {
                continue; // sin métodos de pago: observación en el CSV
            }
            $pagos[] = ['factura_id' => $f->id, 'metodo' => 'efectivo', 'valor' => $f->monto_total + $f->cambio];
            $esperado[$f->id] = true;
        }
        foreach (array_chunk($pagos, 500) as $parte) {
            DB::table('metodos_pago')->insert($parte);
        }

        $nivel = DB::transactionLevel();
        $csv = $this->actingAs($this->admin())->get('/admin/reportes/exportar?periodo=diario')->assertOk()->streamedContent();
        $this->assertSame($nivel, DB::transactionLevel(), 'la instantánea de lectura se cierra');

        $lineas = array_map(fn ($l) => str_getcsv($l, ';'), array_values(array_filter(explode("\n", trim(substr($csv, 3))))));
        $c = array_flip(array_shift($lineas));
        $this->assertCount(2350, $lineas, 'todas las facturas, una vez cada una');

        // Orden: fecha de referencia (cobro o creación) y luego id
        $orden = $filas->sortBy(fn ($f) => [$f->pagada_at ?? $f->created_at, $f->id])->pluck('id')->map(fn ($id) => (string) $id)->values()->all();
        $this->assertSame($orden, array_column($lineas, $c['ID Pedido']));
        $this->assertCount(2350, array_unique(array_column($lineas, $c['ID Pedido'])));

        // Importes y observaciones por factura
        $montos = $filas->keyBy('id');
        foreach ($lineas as $l) {
            $f = $montos[(int) $l[$c['ID Pedido']]];
            $this->assertSame(number_format($f->monto_total, 2, '.', ''), $l[$c['Monto Total']]);
            if (isset($esperado[$f->id])) {
                $this->assertSame(number_format($f->monto_total, 2, '.', ''), $l[$c['Efectivo neto']]);
                $this->assertSame('', $l[$c['Observaciones']]);
            } else {
                $this->assertSame('Sin métodos de pago registrados', $l[$c['Observaciones']]);
            }
        }
        $this->assertSame((float) DB::table('facturas')->sum('monto_total'), array_sum(array_map(fn ($l) => (float) $l[$c['Monto Total']], $lineas)));
    }
}
