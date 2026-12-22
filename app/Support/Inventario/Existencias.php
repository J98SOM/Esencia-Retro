<?php

namespace App\Support\Inventario;

use App\Exceptions\OperacionRechazada;
use App\Models\Inventario;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Existencias de inventario: descuentos, devoluciones y ajustes atómicos,
 * exactos y registrados.
 *
 * - Cada variación es un UPDATE atómico sobre la fila del insumo, dentro de la
 *   transacción de la operación, y queda en movimientos_inventario con su tipo,
 *   el stock anterior, la cantidad y el stock resultante.
 * - Descuento: solo si hay existencias suficientes; si no, 409 y la operación
 *   completa se revierte. Productos sin insumo activo (o con factor 0) se venden
 *   sin control de inventario.
 * - Devolución: SOLO desde el libro de movimientos (nunca con el factor o el
 *   insumo vigentes). Se distinguen dos casos:
 *     a) operación nueva que no descontó nada (sin insumo o factor 0 al vender):
 *        no hay movimientos y no se devuelve nada, aunque después se vincule un
 *        insumo o cambie el factor;
 *     b) unidades históricas (vendidas antes del libro, cantidad_sin_trazabilidad):
 *        su descuento real es desconocido; no se devuelven y se registra una
 *        conciliación pendiente para revisión con conteo físico.
 *   Al retirar parte de un ítem mixto se consumen primero las unidades
 *   históricas y después las trazadas, por lotes (último en entrar, primero en
 *   salir) con el factor que registró cada descuento (devolucionPorLotes).
 * - Ajustes manuales (entrada, salida, corrección por conteo): bloqueo de la
 *   fila del insumo; la corrección exige el stock que el usuario estaba viendo,
 *   de modo que un formulario antiguo nunca sobrescribe una venta posterior.
 * - Los insumos se ajustan en orden de id (orden de bloqueo estable).
 */
final class Existencias
{
    public const TIPOS_AJUSTE = ['entrada', 'salida', 'correccion'];

    public const MAX_AJUSTE = 10_000_000;

    /**
     * Descuenta $cantidad unidades del producto para la referencia dada.
     * Devuelve las unidades de insumo descontadas: 0 si el producto no tiene
     * insumo activo o su factor es 0 (la operación queda "sin descuento").
     */
    public static function descontar(?int $productoId, string $cantidad, array $referencia, string $motivo): int
    {
        if (! $productoId || bccomp($cantidad, '0', 2) <= 0) {
            return 0;
        }
        $total = 0;

        $insumos = Inventario::where('producto_id', $productoId)
            ->whereNull('archivado_at')
            ->where('descuento_inventario', '>', 0)
            ->orderBy('id')
            ->get(['id', 'nombre', 'descuento_inventario', 'unidad_medida']);

        foreach ($insumos as $insumo) {
            $unidades = self::unidades($cantidad, (int) $insumo->descuento_inventario, $insumo->nombre);

            $aplicado = DB::table('inventarios')
                ->where('id', $insumo->id)
                ->where('stock_inicial', '>=', $unidades)
                ->decrement('stock_inicial', $unidades);

            if ($aplicado === 0) {
                $disponible = (int) DB::table('inventarios')->where('id', $insumo->id)->value('stock_inicial');
                throw (new OperacionRechazada(
                    "Inventario insuficiente de {$insumo->nombre}: disponible {$disponible}, se requieren {$unidades}"
                    .($insumo->unidad_medida ? " {$insumo->unidad_medida}" : '').'. No se registró ningún cambio.',
                    409
                ))->conCodigo('inventario_insuficiente');
            }

            self::registrar($insumo->id, $productoId, -$unidades, 'venta', $referencia, $motivo, (int) $insumo->descuento_inventario, $cantidad);
            $total += $unidades;
        }

        return $total;
    }

    /**
     * Devuelve la parte $cantidad de un total registrado $cantidadAntes (por
     * ejemplo, retirar 2 de 5 unidades). $sinTrazaAntes son las unidades sin
     * trazabilidad incluidas en $cantidadAntes ($estado indica por qué; ver
     * Trazabilidad). Devuelve las unidades sin trazabilidad que quedan después
     * del retiro (para guardarlas en la fila).
     *
     * - Retiro parcial: primero se retiran (y concilian) las unidades sin
     *   trazabilidad; después, las trazadas en proporción a lo registrado.
     * - Retiro completo: se devuelve exactamente lo que el libro registra como
     *   descontado y aún no devuelto para la referencia, y se concilian las
     *   unidades sin trazabilidad que quedaban.
     */
    public static function devolver(?int $productoId, string $cantidad, string $cantidadAntes, string $sinTrazaAntes, array $referencia, string $motivo, ?string $estado = null): string
    {
        if (bccomp($cantidad, '0', 2) <= 0) {
            return self::max0(self::min($sinTrazaAntes, $cantidadAntes));
        }

        $sinTraza = self::max0(self::min($sinTrazaAntes, $cantidadAntes));
        $retiroSinTraza = self::min($cantidad, $sinTraza);
        $retiroTrazado = bcsub(self::min($cantidad, $cantidadAntes), $retiroSinTraza, 2);
        $trazadoAntes = bcsub($cantidadAntes, $sinTraza, 2);
        $completo = bccomp($cantidad, $cantidadAntes, 2) >= 0;

        if (bccomp($retiroSinTraza, '0', 2) > 0) {
            Conciliaciones::registrar($productoId, $retiroSinTraza, $referencia, Trazabilidad::motivoConciliacion($estado, $motivo));
        }

        if ($completo || (bccomp($retiroTrazado, '0', 2) > 0 && bccomp($trazadoAntes, '0', 2) > 0)) {
            $todo = $completo || bccomp($retiroTrazado, $trazadoAntes, 2) >= 0;
            $movimientos = self::consultaReferencia($referencia)
                ->orderBy('id')
                ->get(['id', 'inventario_id', 'cantidad', 'factor', 'cantidad_producto', 'created_at']);
            $sinDeterminar = '0.00';

            if ($todo) {
                // Retiro completo: exactamente lo que el libro registra como descontado neto
                $porInsumo = [];
                foreach ($movimientos->groupBy('inventario_id')->sortKeys() as $inventarioId => $filas) {
                    $porInsumo[(int) $inventarioId] = (int) -$filas->sum('cantidad');
                }
                $cantidadProducto = $estado === Trazabilidad::PARCIAL ? null : $retiroTrazado;
            } else {
                [$porInsumo, $cantidadProducto, $sinDeterminar] = self::devolucionPorLotes($movimientos, $retiroTrazado, $trazadoAntes);
            }

            foreach ($porInsumo as $inventarioId => $unidades) {
                if ($unidades <= 0) {
                    continue;
                }

                $aplicado = DB::table('inventarios')->where('id', $inventarioId)->increment('stock_inicial', $unidades);
                if ($aplicado === 0) {
                    // El insumo ya no existe (eliminado antes de la etapa 04.1): no se inventa stock
                    Conciliaciones::registrar($productoId, $retiroTrazado, $referencia,
                        $motivo.": el insumo #{$inventarioId} ya no existe; no se pudieron devolver {$unidades} unidades");

                    continue;
                }
                self::registrar((int) $inventarioId, $productoId, $unidades, 'devolucion', $referencia, $motivo, null, $cantidadProducto);
            }

            if (bccomp($sinDeterminar, '0', 2) > 0) {
                // Varios lotes del libro sin factor (anteriores a la etapa 04.1): no se inventa cuánto descontó cada uno
                Conciliaciones::registrar($productoId, $sinDeterminar, $referencia,
                    $motivo.': los descuentos originales de estas unidades no registraron su factor; no se puede determinar cuánto devolver');
            }
        }
        return bcsub($sinTraza, $retiroSinTraza, 2);
    }

    /**
     * Devolución parcial por lotes, con un criterio fijo y comprobable:
     *
     * 1. Lotes: cada descuento del libro (una venta o un aumento de cantidad) es
     *    un lote con las unidades de producto que cubrió (cantidad_producto) y lo
     *    que descontó de cada insumo con su factor. Se reconstruyen a partir de
     *    los movimientos de la referencia (los de un mismo descuento son
     *    consecutivos, con la misma cantidad de producto y la misma hora). Las
     *    devoluciones anteriores consumen los lotes más recientes de cada insumo.
     * 2. Primero se retiran las unidades que nunca descontaron (agregadas cuando
     *    el producto no tenía insumo o su factor era 0): no hay nada que
     *    devolver. Igual que con las históricas, nunca se devuelve de más.
     * 3. Después, los lotes del más reciente al más antiguo (último en entrar,
     *    primero en salir): de cada lote se devuelve lo que descontaron las
     *    unidades retiradas con SU factor, no una proporción del total.
     * 4. Lotes anteriores a la etapa 04.1 (sin factor ni unidades de producto):
     *    si hay uno solo, cubre las unidades trazadas que no cubren los demás
     *    lotes (dato del libro, nunca el factor vigente). Si hay varios, no se
     *    puede saber cuánto descontó cada uno: al llegar a ellos se detiene y lo
     *    que falte queda "sin determinar" (conciliación).
     *
     * @return array{0: array<int,int>, 1: string, 2: string} unidades a devolver
     *   por insumo, unidades de producto cubiertas por lotes y sin determinar
     */
    private static function devolucionPorLotes(\Illuminate\Support\Collection $movimientos, string $retiro, string $trazadoAntes): array
    {
        // 1. Reconstrucción de lotes
        $lotes = [];
        $abierto = false;
        foreach ($movimientos as $m) {
            $insumo = (int) $m->inventario_id;
            $cantidad = (int) $m->cantidad;
            if ($cantidad < 0) {
                $cp = $m->cantidad_producto !== null ? bcadd((string) $m->cantidad_producto, '0', 2) : null;
                $ultimo = $abierto ? count($lotes) - 1 : -1;
                $mismo = $ultimo >= 0 && $lotes[$ultimo]['cp'] === $cp
                    && $lotes[$ultimo]['hora'] === (string) $m->created_at && ! isset($lotes[$ultimo]['u'][$insumo]);
                if (! $mismo) {
                    $lotes[] = ['cp' => $cp, 'hora' => (string) $m->created_at, 'u' => [], 'original' => []];
                    $ultimo = count($lotes) - 1;
                }
                $lotes[$ultimo]['u'][$insumo] = -$cantidad;
                $lotes[$ultimo]['original'][$insumo] = -$cantidad;
                $abierto = true;
            } elseif ($cantidad > 0) {
                $resto = $cantidad;
                for ($i = count($lotes) - 1; $i >= 0 && $resto > 0; $i--) {
                    if (! empty($lotes[$i]['u'][$insumo])) {
                        $toma = min($resto, $lotes[$i]['u'][$insumo]);
                        $lotes[$i]['u'][$insumo] -= $toma;
                        $resto -= $toma;
                    }
                }
                $abierto = false;
            }
        }

        // Unidades de producto que siguen cubiertas por cada lote
        $desconocidos = 0;
        $cubiertoTotal = '0.00';
        foreach ($lotes as $i => $lote) {
            if (array_sum($lote['u']) <= 0) {
                unset($lotes[$i]);

                continue;
            }
            if ($lote['cp'] === null) {
                $desconocidos++;

                continue;
            }
            $lotes[$i]['cp_restante'] = self::cpRestante($lote);
            $cubiertoTotal = bcadd($cubiertoTotal, $lotes[$i]['cp_restante'], 2);
        }
        $lotes = array_values($lotes);

        if ($desconocidos === 1) {
            foreach ($lotes as $i => $lote) {
                if ($lote['cp'] === null) {
                    $inferido = bcsub($trazadoAntes, $cubiertoTotal, 2);
                    $lotes[$i]['cp_restante'] = bccomp($inferido, '0', 2) > 0 ? $inferido : '0.00';
                    $lotes[$i]['cp'] = 'inferido';
                    $cubiertoTotal = bcadd($cubiertoTotal, $lotes[$i]['cp_restante'], 2);
                }
            }
            $desconocidos = 0;
        }

        // 2. Unidades sin descuento: se retiran primero (solo si todos los lotes son conocidos)
        $pendiente = bcadd($retiro, '0', 2);
        if ($desconocidos === 0) {
            $sinDescuento = bcsub($trazadoAntes, $cubiertoTotal, 2);
            if (bccomp($sinDescuento, '0', 2) > 0) {
                $pendiente = bccomp($pendiente, $sinDescuento, 2) <= 0 ? '0.00' : bcsub($pendiente, $sinDescuento, 2);
            }
        }

        // 3. Lotes, del más reciente al más antiguo
        $porInsumo = [];
        $cubierto = '0.00';
        for ($i = count($lotes) - 1; $i >= 0 && bccomp($pendiente, '0', 2) > 0; $i--) {
            $lote = $lotes[$i];
            if ($lote['cp'] === null) {
                // 4. Varios lotes sin factor: lo que falte queda sin determinar
                return [$porInsumo, $cubierto, $pendiente];
            }
            $disponible = $lote['cp_restante'];
            if (bccomp($disponible, '0', 2) <= 0) {
                continue;
            }
            $toma = bccomp($pendiente, $disponible, 2) <= 0 ? $pendiente : $disponible;
            foreach ($lote['u'] as $insumo => $unidades) {
                $devolver = bccomp($toma, $disponible, 2) === 0
                    ? $unidades
                    : min($unidades, (int) bcdiv(bcmul((string) $unidades, $toma, 4), $disponible, 0));
                if ($devolver > 0) {
                    $porInsumo[$insumo] = ($porInsumo[$insumo] ?? 0) + $devolver;
                }
            }
            $cubierto = bcadd($cubierto, $toma, 2);
            $pendiente = bcsub($pendiente, $toma, 2);
        }

        ksort($porInsumo);

        // Lotes agotados: las unidades restantes no descontaron inventario
        return [$porInsumo, $cubierto, '0.00'];
    }

    /**
     * Unidades de producto que aún cubre un lote conocido: las unidades
     * restantes de cada insumo divididas por su factor en ese lote (unidades
     * originales / cantidad de producto del lote); manda el mayor.
     */
    private static function cpRestante(array $lote): string
    {
        $restante = '0.00';
        foreach ($lote['u'] as $insumo => $unidades) {
            $original = $lote['original'][$insumo] ?? 0;
            if ($original <= 0) {
                continue;
            }
            $valor = bcdiv(bcmul((string) $unidades, $lote['cp'], 4), (string) $original, 2);
            if (bccomp($valor, $restante, 2) > 0) {
                $restante = $valor;
            }
        }

        return $restante;
    }
    /**
     * Ajuste manual: entrada de mercancía, salida (merma, consumo interno...) o
     * corrección por conteo físico (fija el stock en $cantidad). Debe llamarse
     * dentro de una transacción. La corrección exige $stockEsperado (el stock que
     * el usuario estaba viendo): si cambió mientras tanto, se rechaza sin cambios.
     *
     * @return array{anterior:int, cantidad:int, resultante:int, movimiento_id:int}
     */
    public static function ajustar(int $inventarioId, string $tipo, int $cantidad, string $motivo, ?int $stockEsperado = null): array
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Los ajustes de inventario deben ejecutarse dentro de una transacción.');
        }
        if (! in_array($tipo, self::TIPOS_AJUSTE, true)) {
            throw ValidationException::withMessages(['tipo' => 'Tipo de ajuste inválido.']);
        }
        if ($cantidad < 0 || $cantidad > self::MAX_AJUSTE || ($tipo !== 'correccion' && $cantidad === 0)) {
            throw ValidationException::withMessages(['cantidad' => 'La cantidad debe ser un entero positivo de hasta '.number_format(self::MAX_AJUSTE, 0, ',', '.').'.']);
        }
        $motivo = trim($motivo);
        if ($motivo === '') {
            throw ValidationException::withMessages(['motivo' => 'Indica el motivo del ajuste.']);
        }

        $insumo = DB::table('inventarios')->where('id', $inventarioId)->lockForUpdate()->first();
        if (! $insumo) {
            throw new OperacionRechazada('El insumo no existe.', 404);
        }
        $anterior = (int) $insumo->stock_inicial;

        if ($stockEsperado !== null && $stockEsperado !== $anterior) {
            throw OperacionRechazada::conflicto("El stock de {$insumo->nombre} cambió de {$stockEsperado} a {$anterior} mientras realizabas el ajuste "
                .'(por ejemplo, por una venta). No se registró ningún cambio: revisa el stock actual y vuelve a intentarlo.');
        }
        if ($tipo === 'correccion' && $stockEsperado === null) {
            throw ValidationException::withMessages(['stock_esperado' => 'La corrección por conteo requiere el stock que estabas viendo. Recarga la pantalla.']);
        }

        $delta = match ($tipo) {
            'entrada' => $cantidad,
            'salida' => -$cantidad,
            'correccion' => $cantidad - $anterior,
        };
        if ($anterior + $delta < 0) {
            throw OperacionRechazada::conflicto("No se pueden retirar {$cantidad} unidades de {$insumo->nombre}: el stock actual es {$anterior}.");
        }
        if ($anterior + $delta > 2_000_000_000) {
            throw ValidationException::withMessages(['cantidad' => 'El stock resultante excede el máximo permitido.']);
        }
        if ($delta === 0) {
            throw ValidationException::withMessages(['cantidad' => "El conteo coincide con el stock actual ({$anterior}); no hay nada que corregir."]);
        }

        DB::table('inventarios')->where('id', $inventarioId)->update(['stock_inicial' => $anterior + $delta, 'updated_at' => now()]);

        $etiqueta = ['entrada' => 'Entrada de mercancía', 'salida' => 'Salida manual', 'correccion' => 'Corrección por conteo físico'][$tipo];
        $id = self::insertar($inventarioId, $insumo->producto_id ? (int) $insumo->producto_id : null, $delta, $tipo, $anterior, $anterior + $delta, [], $etiqueta, $motivo);

        return ['anterior' => $anterior, 'cantidad' => $delta, 'resultante' => $anterior + $delta, 'movimiento_id' => $id];
    }

    /** Movimiento de stock inicial de un insumo recién creado (dentro de la transacción del alta). */
    public static function registrarAlta(Inventario $insumo): void
    {
        $stock = (int) $insumo->stock_inicial;
        self::insertar($insumo->id, $insumo->producto_id, $stock, 'stock_inicial', 0, $stock, [], 'Stock inicial del insumo', null);
    }

    /** Unidades enteras a mover: cantidad x factor. */
    public static function unidades(string $cantidad, int $factor, string $insumo): int
    {
        $unidades = bcmul($cantidad, (string) $factor, 2);
        if (bccomp($unidades, bcadd($unidades, '0', 0), 2) !== 0) {
            throw ValidationException::withMessages([
                'cantidad' => "La cantidad debe ser entera para descontar el insumo {$insumo} (inventario en unidades enteras).",
            ]);
        }

        return (int) $unidades;
    }

    private static function consultaReferencia(array $referencia)
    {
        $consulta = DB::table('movimientos_inventario');
        if (! empty($referencia['petaco_producto_id'])) {
            return $consulta->where('petaco_producto_id', $referencia['petaco_producto_id']);
        }

        return $consulta->where('productosxfactura_id', $referencia['productosxfactura_id'] ?? 0)->whereNull('petaco_producto_id');
    }

    /** Unidades de insumo descontadas netas por la referencia, según el libro. */
    public static function netoReferencia(array $referencia): int
    {
        return (int) -self::consultaReferencia($referencia)->sum('cantidad');
    }

    /**
     * Registra un movimiento de venta o devolución leyendo el stock resultante
     * (fila ya bloqueada por el UPDATE). Guarda el factor aplicado y las
     * unidades de producto, para no depender nunca del factor vigente.
     */
    private static function registrar(int $inventarioId, ?int $productoId, int $cantidad, string $tipo, array $referencia, string $motivo, ?int $factor = null, ?string $cantidadProducto = null): void
    {
        $resultante = (int) DB::table('inventarios')->where('id', $inventarioId)->value('stock_inicial');
        self::insertar($inventarioId, $productoId, $cantidad, $tipo, $resultante - $cantidad, $resultante, $referencia, $motivo, null, $factor, $cantidadProducto);
    }

    private static function insertar(int $inventarioId, ?int $productoId, int $cantidad, string $tipo, ?int $anterior, ?int $resultante, array $referencia, string $motivo, ?string $detalle, ?int $factor = null, ?string $cantidadProducto = null): int
    {
        return DB::table('movimientos_inventario')->insertGetId([
            'inventario_id' => $inventarioId,
            'producto_id' => $productoId,
            'factura_id' => $referencia['factura_id'] ?? null,
            'productosxfactura_id' => $referencia['productosxfactura_id'] ?? null,
            'petaco_producto_id' => $referencia['petaco_producto_id'] ?? null,
            'cantidad' => $cantidad,
            'tipo' => $tipo,
            'stock_anterior' => $anterior,
            'stock_resultante' => $resultante,
            'motivo' => mb_substr($motivo, 0, 60),
            'detalle' => $detalle !== null ? mb_substr($detalle, 0, 255) : null,
            'factor' => $factor,
            'cantidad_producto' => $cantidadProducto,
            'user_id' => auth()->id(),
            'created_at' => now(),
        ]);
    }

    private static function min(string $a, string $b): string
    {
        return bccomp($a, $b, 2) <= 0 ? bcadd($a, '0', 2) : bcadd($b, '0', 2);
    }

    private static function max0(string $a): string
    {
        return bccomp($a, '0', 2) < 0 ? '0.00' : bcadd($a, '0', 2);
    }
}
