<?php

namespace Tests\Concurrencia;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Pruebas de concurrencia con conexiones MySQL independientes.
 *
 * Los datos de preparación se confirman (commit) en la base de pruebas para que
 * los workers, que son procesos PHP distintos con su propia conexión, puedan
 * verlos. Por eso estas pruebas no usan RefreshDatabase (cuya transacción sería
 * invisible para otras conexiones) sino truncado de tablas antes y después.
 */
trait ConcurrenciaReal
{
    use DatabaseTruncation;

    /** Tablas que nunca se truncan (estructura de migraciones). */
    protected $exceptTables = ['migrations'];

    /**
     * Filas de referencia que crean las migraciones (no son datos de negocio).
     * El truncado las borraba y las pruebas de concurrencia corrían en un estado
     * que la aplicación real no tiene: sin fila de secuencia, cada primera venta
     * creaba la fila del tipo y varias ventas simultáneas competían por crearla
     * (origen del interbloqueo 1213 de ConcurrenciaEtapa041Test). La rama de la
     * fila ausente se prueba aparte, a propósito, en ConcurrenciaConsecutivosTest.
     */
    protected function sembrarEstadoDeMigraciones(): void
    {
        foreach (['pos', 'evento'] as $tipo) { // igual que 2026_12_21_100200_create_secuencias_factura_table
            DB::table('secuencias_factura')->insertOrIgnore(['tipo' => $tipo, 'ultimo' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Hook de DatabaseTruncation: después de truncar, el estado de las migraciones. */
    protected function afterTruncatingDatabase(): void
    {
        $this->sembrarEstadoDeMigraciones();
    }

    protected function setUpConcurrenciaReal(): void
    {
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('Las pruebas de concurrencia real requieren MySQL.');
        }

        // Al terminar, la base de pruebas queda vacía para las demás clases
        // (que usan RefreshDatabase y esperan tablas sin datos confirmados).
        $this->beforeApplicationDestroyed(function () {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach (DB::select('SHOW TABLES') as $fila) {
                $tabla = array_values((array) $fila)[0];
                if ($tabla !== 'migrations') {
                    DB::table($tabla)->truncate();
                }
            }
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            $this->sembrarEstadoDeMigraciones();
        });
    }

    /**
     * Lanza todas las peticiones a la vez, cada una en su propio proceso PHP con
     * su propia conexión MySQL, y devuelve las respuestas en el mismo orden.
     *
     * @param  array<int, array<string, mixed>>  $peticiones
     * @return array<int, array{status:int, location:?string, cuerpo:string, sesion:?array}>
     */
    protected function enParalelo(array $peticiones): array
    {
        $base = (string) config('database.connections.mysql.database');
        if (! str_ends_with($base, '_testing')) {
            throw new RuntimeException("Concurrencia abortada: '{$base}' no es una base de pruebas.");
        }

        $inicio = microtime(true) + 2.5 + 0.15 * count($peticiones);
        $procesos = [];
        $archivos = [];

        foreach ($peticiones as $i => $peticion) {
            $archivo = tempnam(sys_get_temp_dir(), 'conc');
            file_put_contents($archivo, json_encode($peticion + ['base' => $base, 'inicio' => $inicio]));
            $archivos[] = $archivo;

            $tuberias = [];
            $proceso = proc_open(
                [PHP_BINARY, __DIR__.'/worker.php', $archivo],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $tuberias,
                base_path()
            );
            if (! is_resource($proceso)) {
                throw new RuntimeException('No se pudo iniciar el worker de concurrencia.');
            }
            $procesos[$i] = [$proceso, $tuberias];
        }

        $resultados = [];
        foreach ($procesos as $i => [$proceso, $tuberias]) {
            $salida = stream_get_contents($tuberias[1]);
            $errores = stream_get_contents($tuberias[2]);
            fclose($tuberias[1]);
            fclose($tuberias[2]);
            $codigo = proc_close($proceso);

            $decodificado = json_decode((string) $salida, true);
            if (! is_array($decodificado)) {
                throw new RuntimeException("Worker {$i} falló (código {$codigo}): ".trim($errores.' '.$salida));
            }
            $resultados[$i] = $decodificado;
        }

        foreach ($archivos as $archivo) {
            @unlink($archivo);
        }

        return $resultados;
    }

    /** @param  array<int, array{status:int}>  $resultados */
    protected function estados(array $resultados): array
    {
        $estados = array_map(fn ($r) => $r['status'], $resultados);
        sort($estados);

        return $estados;
    }
}
