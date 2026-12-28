<?php

namespace App\Observers;

use App\Models\PetacoProducto;
use App\Models\ProductoXFactura;
use App\Support\Inventario\Existencias;
use App\Support\Inventario\Trazabilidad;
use Illuminate\Support\Facades\DB;

/**
 * Inventario de las bebidas de un petaco: cada bebida descuenta
 * (cantidad de la bebida x cantidad de petacos del ítem) y al eliminarse
 * devuelve exactamente lo que descontó según el libro de movimientos. Las
 * unidades sin trazabilidad (anteriores al libro o indeterminadas) no se
 * devuelven: quedan como conciliación pendiente (ver Existencias y
 * Trazabilidad). Cada bebida guarda su propio estado de trazabilidad.
 */
class PetacoProductoObserver
{
    public function created(PetacoProducto $bebida): void
    {
        $item = $bebida->productoXFactura;
        $petacos = $item ? (string) $item->cantidad : '1';

        $descontado = Existencias::descontar($bebida->producto_id, bcmul((string) $bebida->cantidad, $petacos, 2), self::referencia($bebida, $item), 'Bebida de petaco');

        DB::table('petaco_productos')->where('id', $bebida->id)->update([
            'estado_trazabilidad' => $descontado > 0 ? Trazabilidad::COMPLETA : Trazabilidad::SIN_DESCUENTO,
            'detalle_trazabilidad' => $descontado > 0 ? null : 'La bebida no tenía insumo activo con descuento al registrarse',
        ]);
    }

    public function deleted(PetacoProducto $bebida): void
    {
        $item = $bebida->productoXFactura;
        $total = bcmul((string) $bebida->cantidad, $item ? (string) $item->cantidad : '1', 2);

        Existencias::devolver($bebida->producto_id, $total, $total, self::sinTraza($bebida), self::referencia($bebida, $item),
            'Bebida de petaco retirada', $bebida->getRawOriginal('estado_trazabilidad'));
    }

    public static function sinTraza(PetacoProducto $bebida): string
    {
        return bcadd((string) ($bebida->getRawOriginal('cantidad_sin_trazabilidad') ?? '0'), '0', 2);
    }

    /** Estado guardado de la bebida (leído de la base: el modelo puede no tenerlo). */
    public static function estado(PetacoProducto $bebida): ?string
    {
        return DB::table('petaco_productos')->where('id', $bebida->id)->value('estado_trazabilidad');
    }

    /** Guarda las unidades sin trazabilidad que quedan y el estado resultante. */
    public static function actualizarTrazabilidad(PetacoProducto $bebida, ?string $estado, string $sinTraza, ?ProductoXFactura $item): void
    {
        DB::table('petaco_productos')->where('id', $bebida->id)->update([
            'cantidad_sin_trazabilidad' => $sinTraza,
            'estado_trazabilidad' => Trazabilidad::trasCambio($estado, $sinTraza, Existencias::netoReferencia(self::referencia($bebida, $item))),
        ]);
    }

    public static function referencia(PetacoProducto $bebida, ?ProductoXFactura $item): array
    {
        return [
            'petaco_producto_id' => $bebida->id,
            'productosxfactura_id' => $bebida->productosxfactura_id,
            'factura_id' => $item?->factura_id,
        ];
    }
}
