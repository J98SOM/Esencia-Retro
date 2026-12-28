<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 04.1 (corrección): estado de trazabilidad de inventario por ítem y por
 * bebida de petaco.
 *
 * La migración 2026_12_22_100000 marcó como "sin trazabilidad" solo las filas
 * sin ningún movimiento. Eso fallaba con historial parcial (unidades
 * anteriores al libro tratadas como trazadas), con ventas registradas después
 * del libro que no descontaron (se conciliaban sin motivo) y con el ítem
 * principal de los petacos (que nunca descuenta por sí mismo).
 *
 * Esta migración NO modifica la anterior ni borra datos: agrega
 * estado_trazabilidad / detalle_trazabilidad y reclasifica solo las filas sin
 * estado (idempotente; sirve para bases nuevas, para bases que ya recibieron
 * la 100000 y para actualizaciones desde Production). Los movimientos del
 * libro no se tocan. Estados: ver App\Support\Inventario\Trazabilidad.
 *
 * Evidencia utilizada (nunca el factor vigente ni fechas inventadas):
 *  - Corte: fecha del saldo inicial registrado por la migración 100000. Toda
 *    fila creada DESPUÉS fue registrada con el libro completo: sin movimientos
 *    significa que no descontó (sin_descuento).
 *  - Antes del corte, el libro de la etapa 04 (si existía) registra el alta con
 *    el motivo "Ítem agregado" / "Bebida de petaco": si existe, la fila está
 *    completa; si solo hay aumentos posteriores, es parcial y no se puede saber
 *    cuántas unidades cubren (el libro no guardaba el factor): todas sus
 *    unidades quedan sin trazabilidad, pero sus movimientos se conservan y se
 *    devuelven al retirar la fila completa.
 *  - Sin movimientos antes del corte: se conserva la cantidad sin trazabilidad
 *    que la migración 100000 dejó y el sistema mantuvo exacta desde entonces.
 *    Histórica si el producto descuenta inventario hoy; indeterminada si no
 *    (pudo tener insumo al venderse) o si la fila no tiene producto (concepto
 *    personalizado o producto eliminado: no se puede distinguir).
 *
 * Operaciones nuevas: los observers guardan el estado al crear, y cada
 * movimiento guarda el factor aplicado y las unidades de producto.
 */
return new class extends Migration
{
    private const CREACION_ITEM = 'Ítem agregado';

    private const CREACION_BEBIDA = 'Bebida de petaco';

    public function up(): void
    {
        foreach (['productosxfactura', 'petaco_productos'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->string('estado_trazabilidad', 20)->nullable()->after('cantidad_sin_trazabilidad');
                $table->string('detalle_trazabilidad', 255)->nullable()->after('estado_trazabilidad');
            });
        }
        Schema::table('movimientos_inventario', function (Blueprint $table) {
            $table->unsignedInteger('factor')->nullable()->after('cantidad');
            $table->decimal('cantidad_producto', 12, 2)->nullable()->after('factor');
        });

        $this->clasificar();
    }

    /**
     * Clasifica las filas sin estado. Solo DML: se puede ejecutar de nuevo sin
     * efecto sobre las filas ya clasificadas.
     *
     * @return array<string, array<string, int>> conteo por tabla y estado
     */
    public function clasificar(): array
    {
        $corte = DB::table('movimientos_inventario')->where('tipo', 'saldo_inicial')->max('created_at');
        $conInsumo = DB::table('inventarios')->whereNull('archivado_at')->where('descuento_inventario', '>', 0)
            ->whereNotNull('producto_id')->distinct()->pluck('producto_id')->flip();
        $conteo = ['productosxfactura' => [], 'petaco_productos' => []];

        // ---- Ítems ----------------------------------------------------------
        $movs = $this->resumenMovimientos('productosxfactura_id', self::CREACION_ITEM, $corte, true);
        $petacos = DB::table('petaco_productos')->distinct()->pluck('productosxfactura_id')->flip();

        DB::table('productosxfactura as p')
            ->leftJoin('facturas as f', 'f.id', '=', 'p.factura_id')
            ->whereNull('p.estado_trazabilidad')
            ->select('p.id', 'p.producto_id', 'p.cantidad', 'p.cantidad_sin_trazabilidad', 'p.created_at', 'p.descripcion', 'f.tipo')
            ->chunkById(500, function ($filas) use ($movs, $petacos, $conInsumo, $corte, &$conteo) {
                foreach ($filas as $fila) {
                    if (isset($petacos[$fila->id])) {
                        $r = ['por_componentes', '0', 'El petaco descuenta inventario mediante sus bebidas'];
                    } else {
                        $r = $this->estado($fila, $movs[$fila->id] ?? null, $corte, $fila->cantidad, $conInsumo, $fila->tipo);
                    }
                    DB::table('productosxfactura')->where('id', $fila->id)->update([
                        'estado_trazabilidad' => $r[0], 'cantidad_sin_trazabilidad' => $r[1], 'detalle_trazabilidad' => $r[2],
                    ]);
                    $conteo['productosxfactura'][$r[0]] = ($conteo['productosxfactura'][$r[0]] ?? 0) + 1;
                }
            }, 'p.id', 'id');

        // ---- Bebidas de petaco ----------------------------------------------
        $movs = $this->resumenMovimientos('petaco_producto_id', self::CREACION_BEBIDA, $corte, false);

        DB::table('petaco_productos as b')
            ->leftJoin('productosxfactura as p', 'p.id', '=', 'b.productosxfactura_id')
            ->whereNull('b.estado_trazabilidad')
            ->select('b.id', 'b.producto_id', 'b.cantidad', 'b.cantidad_sin_trazabilidad', 'b.created_at', 'p.cantidad as petacos')
            ->chunkById(500, function ($filas) use ($movs, $conInsumo, $corte, &$conteo) {
                foreach ($filas as $fila) {
                    $total = bcmul((string) $fila->cantidad, (string) ($fila->petacos ?? '1'), 2);
                    $r = $this->estado($fila, $movs[$fila->id] ?? null, $corte, $total, $conInsumo, null);
                    DB::table('petaco_productos')->where('id', $fila->id)->update([
                        'estado_trazabilidad' => $r[0], 'cantidad_sin_trazabilidad' => $r[1], 'detalle_trazabilidad' => $r[2],
                    ]);
                    $conteo['petaco_productos'][$r[0]] = ($conteo['petaco_productos'][$r[0]] ?? 0) + 1;
                }
            }, 'b.id', 'id');

        return $conteo;
    }

    /**
     * @return array{0:string, 1:string, 2:?string} estado, cantidad sin trazabilidad, detalle
     */
    private function estado(object $fila, ?object $m, ?string $corte, string $cantidad, $conInsumo, ?string $tipoFactura): array
    {
        $actual = bcadd((string) ($fila->cantidad_sin_trazabilidad ?? '0'), '0', 2);
        $netoTotal = (int) ($m->neto ?? 0);
        $netoPosterior = (int) ($m->neto_posterior ?? 0);

        // Registrada después del corte: el libro es completo para esta fila
        if ($corte !== null && $fila->created_at !== null && $fila->created_at > $corte) {
            if (($m->total ?? 0) > 0) {
                return ['completa', $actual, null];
            }

            return ['sin_descuento', $actual, $fila->producto_id
                ? 'Registrada con el libro de movimientos sin descuento (sin insumo activo o factor 0)'
                : 'Concepto sin producto asociado registrado con el libro de movimientos'];
        }

        // Alta registrada por el libro de la etapa 04
        if (($m->creacion ?? 0) > 0) {
            return ['completa', $actual, null];
        }

        // Solo aumentos u otros movimientos anteriores al corte: historial parcial
        if (($m->previos ?? 0) > 0) {
            return ['parcial', bcadd($cantidad, '0', 2),
                "Historial parcial: el libro registra {$netoTotal} unidades de insumo descontadas netas desde {$m->primero}; "
                .'no se puede determinar cuántas unidades de la fila cubren (el libro no guardaba el factor). Se devuelven al retirar la fila completa.'];
        }

        // Sin movimientos antes del corte: cantidad mantenida exacta desde la migración 100000
        if (bccomp($actual, '0', 2) <= 0) {
            return $netoPosterior > 0
                ? ['completa', $actual, null]
                : ['indeterminada', $actual, 'Sin movimientos ni unidades pendientes de conciliar; no se puede confirmar si descontó'];
        }
        if ($netoPosterior > 0) {
            return ['parcial', $actual, 'Unidades anteriores al libro más unidades agregadas después (registradas en el libro)'];
        }
        if (! $fila->producto_id) {
            return ['indeterminada', $actual, $tipoFactura === 'evento'
                ? 'Sin producto asociado: puede ser un concepto personalizado de alquiler o un producto eliminado; no se puede distinguir'
                : 'Sin producto asociado: posible producto eliminado históricamente; no se puede saber si descontó'];
        }
        if (isset($conInsumo[$fila->producto_id])) {
            return ['historica', $actual, 'Vendida antes del libro de movimientos; su descuento real es desconocido'];
        }

        return ['indeterminada', $actual, 'El producto no tiene insumo con descuento hoy; no se puede saber si lo tenía al venderse'];
    }

    /** Resumen de movimientos por referencia: totales, previos al corte, alta registrada y neto posterior. */
    private function resumenMovimientos(string $columna, string $motivoCreacion, ?string $corte, bool $soloItem): array
    {
        $previo = $corte === null ? '1=1' : 'created_at <= ?';
        $posterior = $corte === null ? '1=0' : 'created_at > ?';
        $consulta = DB::table('movimientos_inventario')
            ->whereNotNull($columna)
            ->when($soloItem, fn ($q) => $q->whereNull('petaco_producto_id'))
            ->groupBy($columna)
            ->select($columna.' as ref')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('-SUM(cantidad) as neto')
            ->selectRaw('MIN(created_at) as primero')
            ->selectRaw("SUM(CASE WHEN {$previo} THEN 1 ELSE 0 END) as previos", $corte === null ? [] : [$corte])
            ->selectRaw("SUM(CASE WHEN {$previo} AND tipo = 'venta' AND motivo = ? THEN 1 ELSE 0 END) as creacion", $corte === null ? [$motivoCreacion] : [$corte, $motivoCreacion])
            ->selectRaw("-SUM(CASE WHEN {$posterior} THEN cantidad ELSE 0 END) as neto_posterior", $corte === null ? [] : [$corte]);

        return $consulta->get()->keyBy('ref')->all();
    }

    public function down(): void
    {
        // Los valores corregidos de cantidad_sin_trazabilidad se conservan (son
        // válidos también para el código anterior); solo se quitan las columnas nuevas.
        Schema::table('movimientos_inventario', function (Blueprint $table) {
            $table->dropColumn(['factor', 'cantidad_producto']);
        });
        foreach (['petaco_productos', 'productosxfactura'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropColumn(['estado_trazabilidad', 'detalle_trazabilidad']);
            });
        }
    }
};
