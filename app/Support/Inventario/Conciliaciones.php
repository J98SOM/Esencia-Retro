<?php

namespace App\Support\Inventario;

use App\Exceptions\OperacionRechazada;
use Illuminate\Support\Facades\DB;

/**
 * Conciliaciones de inventario pendientes.
 *
 * Se registran cuando se retiran unidades cuya devolución no puede justificarse
 * con el libro de movimientos (pedidos anteriores a él, o insumos eliminados
 * antes de la etapa 04.1). El sistema NO devuelve stock por ellas.
 *
 * Procedimiento seguro (administrador):
 *  1. Listar pendientes: php artisan inventario:conciliaciones
 *  2. Contar físicamente los insumos del producto indicado.
 *  3. Si el conteo difiere del sistema, registrar una "corrección por conteo
 *     físico" desde Inventario > Ajustar stock (queda en el libro, con motivo).
 *  4. Marcar la conciliación como resuelta con una nota:
 *     php artisan inventario:conciliaciones --resolver=ID --nota="..." --usuario=EMAIL
 */
final class Conciliaciones
{
    public static function registrar(?int $productoId, string $cantidad, array $referencia, string $motivo): void
    {
        DB::table('conciliaciones_inventario')->insert([
            'producto_id' => $productoId,
            'factura_id' => $referencia['factura_id'] ?? null,
            'productosxfactura_id' => $referencia['productosxfactura_id'] ?? null,
            'petaco_producto_id' => $referencia['petaco_producto_id'] ?? null,
            'cantidad' => $cantidad,
            'motivo' => mb_substr($motivo, 0, 120),
            'estado' => 'pendiente',
            'user_id' => auth()->id(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function resolver(int $id, int $usuarioId, string $nota): void
    {
        $nota = trim($nota);
        if ($nota === '') {
            throw new OperacionRechazada('Indica una nota con el resultado del conteo o la decisión tomada.', 422);
        }

        DB::transaction(function () use ($id, $usuarioId, $nota) {
            $fila = DB::table('conciliaciones_inventario')->where('id', $id)->lockForUpdate()->first();
            if (! $fila) {
                throw new OperacionRechazada("La conciliación #{$id} no existe.", 404);
            }
            if ($fila->estado !== 'pendiente') {
                throw OperacionRechazada::conflicto("La conciliación #{$id} ya fue resuelta.");
            }
            DB::table('conciliaciones_inventario')->where('id', $id)->update([
                'estado' => 'resuelta',
                'resuelta_por' => $usuarioId,
                'resuelta_at' => now(),
                'nota_resolucion' => $nota,
                'updated_at' => now(),
            ]);
        });
    }
}
