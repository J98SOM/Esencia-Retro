<?php

namespace App\Support\Alquiler;

use App\Models\Factura;
use App\Models\ProductoXFactura;
use Illuminate\Validation\ValidationException;

/**
 * Edición segura de las líneas de un alquiler mediante identificadores
 * persistentes (productosxfactura.id). Antes, editar eliminaba todos los ítems
 * y los creaba de nuevo: se devolvía y se volvía a descontar inventario aunque
 * nada hubiera cambiado y, en facturas históricas sin movimientos trazados, se
 * descontaba otra vez y lo anterior quedaba en conciliación.
 *
 * Ahora, con la factura bloqueada:
 *  - Cada línea enviada con id debe pertenecer a la factura (si no, 422) y no
 *    puede repetirse.
 *  - Línea sin cambios: no se toca (ni inventario, ni movimientos, ni estado).
 *  - Descripción o precio: se actualizan solo esos campos; el inventario no se
 *    mueve (el observer solo actúa ante cambios de cantidad).
 *  - Cantidad: el observer ajusta EXACTAMENTE la diferencia (descuenta el
 *    aumento; la disminución devuelve lo justificado por el libro y concilia lo
 *    no trazado, ver Existencias::devolver).
 *  - Cambio de producto en una línea: se retira la línea anterior (devolución
 *    según el libro) y se crea una nueva con el producto elegido.
 *  - Líneas existentes que no se envían: se retiran. Líneas sin id: se crean.
 *  - Orden: retiros, actualizaciones y altas (lo devuelto queda disponible).
 *  - Si la factura tiene pagos (o es histórica), se rechaza cualquier cambio
 *    que altere los ítems facturados o el total (CuentaAlquiler).
 */
final class EdicionAlquiler
{
    /**
     * @param  array<int, array{id:?int, producto_id:?int, descripcion:?string, cantidad:string, precio_unitario:string}>  $lineas
     * @return array{retiradas:int, actualizadas:int, creadas:int, sin_cambios:int}
     */
    public static function aplicar(Factura $factura, array $lineas, CuentaAlquiler $cuenta): array
    {
        $actuales = ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        $vistos = [];
        foreach ($lineas as $i => $linea) {
            if ($linea['id'] === null) {
                continue;
            }
            if (! $actuales->has($linea['id'])) {
                throw ValidationException::withMessages(['items' => 'Ítem '.($i + 1).': la línea #'.$linea['id'].' no pertenece a esta factura.']);
            }
            if (isset($vistos[$linea['id']])) {
                throw ValidationException::withMessages(['items' => 'Ítem '.($i + 1).': la línea #'.$linea['id'].' está repetida.']);
            }
            $vistos[$linea['id']] = true;
        }

        $retirar = [];
        $actualizar = [];
        $crear = [];
        $sinCambios = 0;
        $financiero = false;

        foreach ($lineas as $linea) {
            $actual = $linea['id'] !== null ? $actuales[$linea['id']] : null;
            if (! $actual) {
                $crear[] = $linea;
                $financiero = true;

                continue;
            }

            $productoActual = $actual->producto_id !== null ? (int) $actual->producto_id : null;
            if ($productoActual !== $linea['producto_id']) {
                $retirar[] = $actual;
                $crear[] = $linea;
                $financiero = true;

                continue;
            }

            $cambios = [];
            if (bccomp((string) $actual->cantidad, $linea['cantidad'], 2) !== 0) {
                $cambios['cantidad'] = $linea['cantidad'];
            }
            if (bccomp((string) $actual->precio_unitario, $linea['precio_unitario'], 2) !== 0) {
                $cambios['precio_unitario'] = $linea['precio_unitario'];
            }
            if ($cambios !== []) {
                $financiero = true;
            }
            // El formulario muestra el nombre del producto cuando la línea no tiene descripción propia
            $descripcionMostrada = $actual->descripcion ?? $actual->producto?->nombre;
            if ((string) $descripcionMostrada !== (string) $linea['descripcion']) {
                $cambios['descripcion'] = $linea['descripcion'];
            }

            if ($cambios === []) {
                $sinCambios++;
            } else {
                $actualizar[] = [$actual, $cambios];
            }
        }

        foreach ($actuales as $id => $actual) {
            if (! isset($vistos[$id])) {
                $retirar[] = $actual;
                $financiero = true;
            }
        }

        if ($financiero) {
            $cuenta->exigirCambiosFinancierosPermitidos();
        }

        foreach ($retirar as $item) {
            $item->delete(); // el observer devuelve según el libro y concilia lo no trazado
        }
        foreach ($actualizar as [$item, $cambios]) {
            $item->fill($cambios)->save(); // el observer ajusta solo la diferencia de cantidad
        }
        FacturaAlquiler::crearItems($factura, $crear);

        return ['retiradas' => count($retirar), 'actualizadas' => count($actualizar), 'creadas' => count($crear), 'sin_cambios' => $sinCambios];
    }
}
