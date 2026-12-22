<?php

namespace App\Observers;

use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Inventario\Existencias;
use App\Support\Inventario\Trazabilidad;
use Illuminate\Support\Facades\DB;

/**
 * Inventario de los ítems de factura (ver App\Support\Inventario\Existencias).
 *
 * - Producto normal: crear descuenta, aumentar cantidad descuenta la
 *   diferencia, disminuir devuelve la parte proporcional de lo descontado y
 *   eliminar devuelve todo lo descontado por el ítem (según el libro).
 * - Petaco: el ítem no descuenta por sí mismo (estado "por_componentes");
 *   descuentan sus bebidas (PetacoProductoObserver). Cambiar la cantidad de
 *   petacos ajusta cada bebida en proporción; eliminar el ítem elimina (y
 *   devuelve) sus bebidas. Un ítem se trata como petaco si tiene bebidas
 *   registradas, aunque el producto haya cambiado de categoría.
 * - Estado de trazabilidad (ver Trazabilidad): al crear, "completa" si
 *   descontó y "sin_descuento" si no (sin insumo, factor 0 o concepto sin
 *   producto); se recalcula con cada cambio de cantidad.
 * - Unidades sin trazabilidad: nunca se devuelven; al retirarlas se registra
 *   una conciliación pendiente.
 *
 * Si no hay existencias suficientes se lanza una excepción y la transacción de
 * la operación se revierte por completo.
 */
class ProductoXFacturaObserver
{
    /** Ítems eliminados que eran petacos (decidido antes de borrar sus bebidas). */
    private static array $petacosEliminados = [];

    public function created(ProductoXFactura $item): void
    {
        if ($this->esPetaco($item)) {
            $this->guardarEstado($item, Trazabilidad::POR_COMPONENTES, 'El petaco descuenta inventario mediante sus bebidas');

            return;
        }

        $descontado = Existencias::descontar($item->producto_id, $this->cantidad($item->cantidad), $this->referencia($item), 'Ítem agregado');
        if ($descontado > 0) {
            $this->guardarEstado($item, Trazabilidad::COMPLETA, null);
        } else {
            $this->guardarEstado($item, Trazabilidad::SIN_DESCUENTO, $item->producto_id
                ? 'El producto no tenía insumo activo con descuento al registrarse'
                : 'Concepto sin producto asociado (registrado sin producto)');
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
                $estado = PetacoProductoObserver::estado($bebida);
                $referencia = PetacoProductoObserver::referencia($bebida, $item);
                if (bccomp($diferencia, '0', 2) > 0) {
                    Existencias::descontar($bebida->producto_id, bcmul($porPetaco, $diferencia, 2), $referencia, 'Petacos aumentados');
                    $restante = PetacoProductoObserver::sinTraza($bebida);
                } else {
                    $restante = Existencias::devolver($bebida->producto_id, bcmul($porPetaco, bcmul($diferencia, '-1', 2), 2), bcmul($porPetaco, $antes, 2),
                        PetacoProductoObserver::sinTraza($bebida), $referencia, 'Petacos disminuidos', $estado);
                }
                PetacoProductoObserver::actualizarTrazabilidad($bebida, $estado, $restante, $item);
            }

            return;
        }

        $estado = $this->estado($item);
        if (bccomp($diferencia, '0', 2) > 0) {
            Existencias::descontar($item->producto_id, $diferencia, $this->referencia($item), 'Cantidad aumentada');
            $restante = $this->sinTrazaGuardado($item);
        } else {
            $restante = Existencias::devolver($item->producto_id, bcmul($diferencia, '-1', 2), $antes, $this->sinTrazaGuardado($item), $this->referencia($item), 'Cantidad disminuida', $estado);
        }
        DB::table('productosxfactura')->where('id', $item->id)->update([
            'cantidad_sin_trazabilidad' => $restante,
            'estado_trazabilidad' => Trazabilidad::trasCambio($estado, $restante, Existencias::netoReferencia($this->referencia($item))),
        ]);
    }

    public function deleting(ProductoXFactura $item): void
    {
        // Las bebidas del petaco se eliminan una a una para que su observer devuelva el inventario
        if ($this->esPetaco($item)) {
            self::$petacosEliminados[spl_object_id($item)] = true;
            foreach (PetacoProducto::where('productosxfactura_id', $item->id)->orderBy('id')->get() as $bebida) {
                $bebida->delete();
            }
        }
    }

    public function deleted(ProductoXFactura $item): void
    {
        if (isset(self::$petacosEliminados[spl_object_id($item)])) {
            unset(self::$petacosEliminados[spl_object_id($item)]);

            return;
        }

        $cantidad = $this->cantidad($item->cantidad);
        Existencias::devolver($item->producto_id, $cantidad, $cantidad, $this->sinTraza($item), $this->referencia($item), 'Ítem retirado',
            $item->getRawOriginal('estado_trazabilidad'));
    }

    private function esPetaco(ProductoXFactura $item): bool
    {
        if ($item->exists && PetacoProducto::where('productosxfactura_id', $item->id)->exists()) {
            return true;
        }
        $producto = $item->producto_id ? Producto::find($item->producto_id) : null;

        return $producto !== null && $producto->esPetaco();
    }

    private function guardarEstado(ProductoXFactura $item, string $estado, ?string $detalle): void
    {
        DB::table('productosxfactura')->where('id', $item->id)->update(['estado_trazabilidad' => $estado, 'detalle_trazabilidad' => $detalle]);
    }

    /** Estado guardado (leído de la base: el modelo recién creado no lo tiene). */
    private function estado(ProductoXFactura $item): ?string
    {
        return DB::table('productosxfactura')->where('id', $item->id)->value('estado_trazabilidad');
    }

    /** Unidades sin trazabilidad guardadas (la fila está bloqueada por el UPDATE en curso). */
    private function sinTrazaGuardado(ProductoXFactura $item): string
    {
        return bcadd((string) (DB::table('productosxfactura')->where('id', $item->id)->value('cantidad_sin_trazabilidad') ?? '0'), '0', 2);
    }

    private function sinTraza(ProductoXFactura $item): string
    {
        return bcadd((string) ($item->getRawOriginal('cantidad_sin_trazabilidad') ?? '0'), '0', 2);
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
