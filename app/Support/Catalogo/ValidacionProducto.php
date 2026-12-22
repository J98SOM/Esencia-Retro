<?php

namespace App\Support\Catalogo;

use App\Models\Producto;
use App\Support\Dinero;
use App\Support\EstadoFactura;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Validación única de productos para web y API (creación y edición).
 *
 * - Precio: número no negativo con máximo dos decimales, sin signos,
 *   exponentes ni separadores de miles, y dentro de la capacidad de la columna
 *   productos.precio DECIMAL(10,2) (máximo 99.999.999,99).
 * - Cambio de categoría entre petaco y otra categoría: no se permite mientras
 *   el producto forme parte de pedidos pendientes, porque cambiaría cómo se
 *   devuelve el inventario de esos pedidos.
 * Los datos históricos no se corrigen automáticamente.
 */
final class ValidacionProducto
{
    /** DECIMAL(10,2): 99.999.999,99 */
    public const PRECIO_MAXIMO_CENTAVOS = 9_999_999_999;

    /** Reglas de los campos de texto (el precio se valida con precio()). */
    public static function reglas(): array
    {
        return [
            'nombre' => 'required|string|max:255',
            'categoria' => 'required|string|max:255',
            'precio' => 'required',
        ];
    }

    /** Precio validado como texto DECIMAL ("8000.00"). */
    public static function precio(mixed $valor): string
    {
        if (is_bool($valor) || is_array($valor)) {
            throw ValidationException::withMessages(['precio' => 'El precio debe ser un número válido con máximo dos decimales.']);
        }
        if (is_string($valor) && preg_match('/[eE,]/', $valor)) {
            throw ValidationException::withMessages(['precio' => 'El precio debe escribirse sin separadores de miles ni notación científica (por ejemplo 8000 o 8000.50).']);
        }
        $centavos = Dinero::aCentavos($valor, 'precio');
        if ($centavos > self::PRECIO_MAXIMO_CENTAVOS) {
            throw ValidationException::withMessages(['precio' => 'El precio excede el máximo permitido ($99.999.999,99).']);
        }

        return Dinero::aDecimal($centavos);
    }

    /** Precio guardado utilizable para vender (no negativo y dentro de rango). */
    public static function precioVendible(mixed $precioBaseDeDatos): bool
    {
        $centavos = Dinero::desdeBaseDeDatos($precioBaseDeDatos);

        return $centavos >= 0 && $centavos <= self::PRECIO_MAXIMO_CENTAVOS;
    }

    public static function verificarCambioCategoria(Producto $producto, string $nuevaCategoria): void
    {
        $eraPetaco = $producto->esPetaco();
        $seraPetaco = strtolower(trim($nuevaCategoria)) === 'petaco';
        if ($eraPetaco === $seraPetaco) {
            return;
        }

        $pendientes = DB::table('facturas')
            ->whereNotIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA)
            ->where(function ($q) use ($producto) {
                $q->whereIn('facturas.id', DB::table('productosxfactura')->where('producto_id', $producto->id)->select('factura_id'))
                    ->orWhereIn('facturas.id', DB::table('productosxfactura')
                        ->join('petaco_productos', 'petaco_productos.productosxfactura_id', '=', 'productosxfactura.id')
                        ->where('petaco_productos.producto_id', $producto->id)->select('productosxfactura.factura_id'));
            })
            ->orderBy('id')->limit(5)->pluck('numero_orden', 'id');

        if ($pendientes->isNotEmpty()) {
            $ordenes = $pendientes->map(fn ($n, $id) => $n ?: '#'.$id)->implode(', ');
            throw ValidationException::withMessages(['categoria' => 'No se puede cambiar el producto entre "petaco" y otra categoría mientras esté en pedidos pendientes '
                ."(órdenes {$ordenes}). Cobra o ajusta esos pedidos primero."]);
        }
    }
}
