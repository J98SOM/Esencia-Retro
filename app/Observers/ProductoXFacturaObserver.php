<?php

namespace App\Observers;

use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Inventario\Existencias;

/**
 * Inventario de los ítems de factura (ver App\Support\Inventario\Existencias).
 *
 * - Producto normal: crear descuenta, aumentar cantidad descuenta la
 *   diferencia, disminuir devuelve la parte proporcional de lo descontado y
 *   eliminar devuelve todo lo descontado por el ítem.
 * - Petaco: el ítem no descuenta por sí mismo; descuentan sus bebidas
 *   (PetacoProductoObserver). Cambiar la cantidad de petacos ajusta cada bebida
 *   en proporción; eliminar el ítem elimina (y devuelve) sus bebidas.
 *
 * Si no hay existencias suficientes se lanza una excepción y la transacción de
 * la operación se revierte por completo.
 */
class ProductoXFacturaObserver
{
    public function created(ProductoXFactura $item): void
    {
        if (! $this->esPetaco($item)) {
            Existencias::descontar($item->producto_id, $this->cantidad($item->cantidad), $this->referencia($item), 'Ítem agregado');
        }
    }

    public function updated(ProductoXFactura $item): void
    {
        if (! $item->wasChanged('cantidad')) {
            return;
        }

        $antes = $this->cantidad($item->getOriginal('cantidad'));
        $ahora = $this->cantidad($item->cantidad);
        $diferencia = bcsub($ahora, $antes, 2);
        if (bccomp($diferencia, '0', 2) === 0) {
            return;
        }

        if ($this->esPetaco($item)) {
            foreach (PetacoProducto::where('productosxfactura_id', $item->id)->orderBy('id')->get() as $bebida) {
                $porPetaco = (string) $bebida->cantidad;
                if (bccomp($diferencia, '0', 2) > 0) {
                    Existencias::descontar($bebida->producto_id, bcmul($porPetaco, $diferencia, 2), PetacoProductoObserver::referencia($bebida, $item), 'Petacos aumentados');
                } else {
                    Existencias::devolver($bebida->producto_id, bcmul($porPetaco, bcmul($diferencia, '-1', 2), 2), bcmul($porPetaco, $antes, 2), PetacoProductoObserver::referencia($bebida, $item), 'Petacos disminuidos');
                }
            }

            return;
        }

        if (bccomp($diferencia, '0', 2) > 0) {
            Existencias::descontar($item->producto_id, $diferencia, $this->referencia($item), 'Cantidad aumentada');
        } else {
            Existencias::devolver($item->producto_id, bcmul($diferencia, '-1', 2), $antes, $this->referencia($item), 'Cantidad disminuida');
        }
    }

    public function deleting(ProductoXFactura $item): void
    {
        // Las bebidas del petaco se eliminan una a una para que su observer devuelva el inventario
        if ($this->esPetaco($item)) {
            foreach (PetacoProducto::where('productosxfactura_id', $item->id)->orderBy('id')->get() as $bebida) {
                $bebida->delete();
            }
        }
    }

    public function deleted(ProductoXFactura $item): void
    {
        if (! $this->esPetaco($item)) {
            $cantidad = $this->cantidad($item->cantidad);
            Existencias::devolver($item->producto_id, $cantidad, $cantidad, $this->referencia($item), 'Ítem retirado');
        }
    }

    private function esPetaco(ProductoXFactura $item): bool
    {
        $producto = $item->producto_id ? Producto::find($item->producto_id) : null;

        return $producto !== null && $producto->esPetaco();
    }

    private function cantidad(mixed $valor): string
    {
        return bcadd((string) ($valor ?? '0'), '0', 2);
    }

    private function referencia(ProductoXFactura $item): array
    {
        return ['productosxfactura_id' => $item->id, 'factura_id' => $item->factura_id];
    }
}
