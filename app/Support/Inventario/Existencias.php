<?php

namespace App\Support\Inventario;

use App\Exceptions\OperacionRechazada;
use App\Models\Inventario;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Existencias de inventario: descuentos y devoluciones atómicos y exactos.
 *
 * - Cada ajuste es un UPDATE atómico sobre la fila del insumo; el descuento
 *   solo se aplica si hay existencias suficientes (stock >= unidades). Dos
 *   ventas simultáneas del mismo producto no pierden actualizaciones.
 * - Si no alcanza, se lanza una excepción y la transacción de la operación
 *   completa se revierte. Ya no hay max(0, stock - cantidad) silencioso.
 * - Productos sin insumo asociado (o con factor 0) se venden sin control.
 * - Las unidades (cantidad x factor) deben ser enteras: el stock es entero.
 * - Toda variación queda en movimientos_inventario; las devoluciones salen de
 *   ese libro y nunca superan lo realmente descontado por ese ítem.
 * - Los insumos se ajustan en orden de id para un orden de bloqueo estable.
 *
 * Debe ejecutarse dentro de la transacción de la operación (lo garantizan los
 * flujos de pedido, cobro y alquiler que disparan los observers).
 */
final class Existencias
{
    /** Descuenta $cantidad unidades del producto para la referencia dada. */
    public static function descontar(?int $productoId, string $cantidad, array $referencia, string $motivo): void
    {
        if (! $productoId || bccomp($cantidad, '0', 2) <= 0) {
            return;
        }

        $insumos = Inventario::where('producto_id', $productoId)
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

            self::registrar($insumo->id, $productoId, -$unidades, $referencia, $motivo);
        }
    }

    /**
     * Devuelve la parte $cantidad de un total registrado $cantidadAntes (por
     * ejemplo, retirar 2 de 5 unidades). Con cantidad == cantidadAntes se
     * devuelve todo lo descontado por la referencia.
     */
    public static function devolver(?int $productoId, string $cantidad, string $cantidadAntes, array $referencia, string $motivo): void
    {
        if (bccomp($cantidad, '0', 2) <= 0) {
            return;
        }

        $netos = self::consultaReferencia($referencia)
            ->select('inventario_id', DB::raw('-SUM(cantidad) as neto'))
            ->groupBy('inventario_id')
            ->orderBy('inventario_id')
            ->get();

        if ($netos->isEmpty()) {
            // Ítem anterior al libro de movimientos: se conserva la regla previa
            // (factor actual), única información disponible para esos pedidos.
            self::devolverSinHistorial($productoId, $cantidad, $referencia, $motivo);

            return;
        }

        foreach ($netos as $fila) {
            $neto = (int) $fila->neto;
            if ($neto <= 0) {
                continue;
            }
            $unidades = bccomp($cantidad, $cantidadAntes, 2) >= 0 || bccomp($cantidadAntes, '0', 2) <= 0
                ? $neto
                : min($neto, (int) bcdiv(bcmul((string) $neto, $cantidad, 4), $cantidadAntes, 0));
            if ($unidades <= 0) {
                continue;
            }

            DB::table('inventarios')->where('id', $fila->inventario_id)->increment('stock_inicial', $unidades);
            self::registrar((int) $fila->inventario_id, $productoId, $unidades, $referencia, $motivo);
        }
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

    private static function devolverSinHistorial(?int $productoId, string $cantidad, array $referencia, string $motivo): void
    {
        if (! $productoId) {
            return;
        }
        $insumos = Inventario::where('producto_id', $productoId)->where('descuento_inventario', '>', 0)->orderBy('id')->get(['id', 'nombre', 'descuento_inventario']);
        foreach ($insumos as $insumo) {
            $unidades = (int) bcmul($cantidad, (string) $insumo->descuento_inventario, 0);
            if ($unidades > 0) {
                DB::table('inventarios')->where('id', $insumo->id)->increment('stock_inicial', $unidades);
                self::registrar($insumo->id, $productoId, $unidades, $referencia, $motivo.' (sin historial previo)');
            }
        }
    }

    private static function consultaReferencia(array $referencia)
    {
        $consulta = DB::table('movimientos_inventario');
        if (! empty($referencia['petaco_producto_id'])) {
            return $consulta->where('petaco_producto_id', $referencia['petaco_producto_id']);
        }

        return $consulta->where('productosxfactura_id', $referencia['productosxfactura_id'] ?? 0)->whereNull('petaco_producto_id');
    }

    private static function registrar(int $inventarioId, ?int $productoId, int $cantidad, array $referencia, string $motivo): void
    {
        DB::table('movimientos_inventario')->insert([
            'inventario_id' => $inventarioId,
            'producto_id' => $productoId,
            'factura_id' => $referencia['factura_id'] ?? null,
            'productosxfactura_id' => $referencia['productosxfactura_id'] ?? null,
            'petaco_producto_id' => $referencia['petaco_producto_id'] ?? null,
            'cantidad' => $cantidad,
            'motivo' => mb_substr($motivo, 0, 60),
            'user_id' => auth()->id(),
            'created_at' => now(),
        ]);
    }
}
