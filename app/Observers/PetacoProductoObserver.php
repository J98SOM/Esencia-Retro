<?php

namespace App\Observers;

use App\Models\PetacoProducto;
use App\Models\ProductoXFactura;
use App\Support\Inventario\Existencias;

/**
 * Inventario de las bebidas de un petaco: cada bebida descuenta
 * (cantidad de la bebida x cantidad de petacos del ítem) y al eliminarse
 * devuelve exactamente lo que descontó según el libro de movimientos. Las
 * unidades históricas (anteriores al libro) no se devuelven: quedan como
 * conciliación pendiente (ver Existencias).
 */
class PetacoProductoObserver
{
    public function created(PetacoProducto $bebida): void
    {
        $item = $bebida->productoXFactura;
        $petacos = $item ? (string) $item->cantidad : '1';

        Existencias::descontar($bebida->producto_id, bcmul((string) $bebida->cantidad, $petacos, 2), self::referencia($bebida, $item), 'Bebida de petaco');
    }

    public function deleted(PetacoProducto $bebida): void
    {
        $item = $bebida->productoXFactura;
        $total = bcmul((string) $bebida->cantidad, $item ? (string) $item->cantidad : '1', 2);

        Existencias::devolver($bebida->producto_id, $total, $total, self::sinTraza($bebida), self::referencia($bebida, $item), 'Bebida de petaco retirada');
    }

    public static function sinTraza(PetacoProducto $bebida): string
    {
        return bcadd((string) ($bebida->getRawOriginal('cantidad_sin_trazabilidad') ?? '0'), '0', 2);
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
