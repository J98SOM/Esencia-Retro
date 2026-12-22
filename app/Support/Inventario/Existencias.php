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
 *   históricas y después las trazadas (devolución proporcional exacta).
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
                throw new OperacionRechazada(
                    "Inventario insuficiente de {$insumo->nombre}: disponible {$disponible}, se requieren {$unidades}"
                    .($insumo->unidad_medida ? " {$insumo->unidad_medida}" : '').'. No se registró ningún cambio.',
                    409
                );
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
            // Unidades de producto devueltas: no se conocen en una fila parcial
            $cantidadProducto = $estado === Trazabilidad::PARCIAL ? null : $retiroTrazado;
            $netos = self::consultaReferencia($referencia)
                ->select('inventario_id', DB::raw('-SUM(cantidad) as neto'))
                ->groupBy('inventario_id')
                ->orderBy('inventario_id')
                ->get();

            foreach ($netos as $fila) {
                $neto = (int) $fila->neto;
                if ($neto <= 0) {
                    continue;
                }
                $unidades = $todo ? $neto : min($neto, (int) bcdiv(bcmul((string) $neto, $retiroTrazado, 4), $trazadoAntes, 0));
                if ($unidades <= 0) {
                    continue;
                }

                $aplicado = DB::table('inventarios')->where('id', $fila->inventario_id)->increment('stock_inicial', $unidades);
                if ($aplicado === 0) {
                    // El insumo ya no existe (eliminado antes de la etapa 04.1): no se inventa stock
                    Conciliaciones::registrar($productoId, $retiroTrazado, $referencia,
                        $motivo.": el insumo #{$fila->inventario_id} ya no existe; no se pudieron devolver {$unidades} unidades");

                    continue;
                }
                self::registrar((int) $fila->inventario_id, $productoId, $unidades, 'devolucion', $referencia, $motivo, null, $cantidadProducto);
            }
        }

        return bcsub($sinTraza, $retiroSinTraza, 2);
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
