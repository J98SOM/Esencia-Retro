<?php

namespace App\Support\Catalogo;

use App\Exceptions\OperacionRechazada;
use App\Models\Inventario;
use App\Models\Mesa;
use App\Models\Producto;
use App\Support\EstadoFactura;
use Illuminate\Support\Facades\DB;

/**
 * Eliminación segura del catálogo (productos, mesas e insumos), igual en web y API.
 *
 * - Sin historial: se elimina.
 * - Con historial: se ARCHIVA (archivado_at). Deja de estar disponible para
 *   operaciones nuevas y se conserva para facturas, petacos, movimientos y
 *   reportes anteriores (nombre, precio y referencias intactos).
 * - Mesas con un pedido pendiente: no se eliminan ni se archivan (409).
 * - Insumos: cualquier movimiento registrado (ventas, devoluciones, ajustes,
 *   saldo inicial) los hace necesarios para devolver existencias y auditar:
 *   se archivan.
 *
 * Cada operación bloquea la fila (FOR UPDATE). Las ventas leen el producto y
 * la mesa con bloqueo, así que archivar y vender no se cruzan: o la venta
 * termina antes, o ve el registro archivado y se rechaza.
 */
final class Catalogo
{
    public const ELIMINADO = 'eliminado';

    public const ARCHIVADO = 'archivado';

    /** @return string self::ELIMINADO|self::ARCHIVADO */
    public static function eliminarProducto(int $id): string
    {
        return DB::transaction(function () use ($id) {
            $producto = Producto::whereKey($id)->lockForUpdate()->firstOrFail();

            $conHistorial = DB::table('productosxfactura')->where('producto_id', $id)->exists()
                || DB::table('petaco_productos')->where('producto_id', $id)->exists()
                || DB::table('movimientos_inventario')->where('producto_id', $id)->exists();

            if ($conHistorial) {
                if (! $producto->estaArchivado()) {
                    $producto->forceFill(['archivado_at' => now()])->save();
                }

                return self::ARCHIVADO;
            }

            $producto->delete();

            return self::ELIMINADO;
        }, 3);
    }

    /** @return string self::ELIMINADO|self::ARCHIVADO */
    public static function eliminarMesa(int $id): string
    {
        return DB::transaction(function () use ($id) {
            $mesa = Mesa::whereKey($id)->lockForUpdate()->firstOrFail();

            $pendiente = DB::table('facturas')->where('mesa_id', $id)
                ->whereNotIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA)
                ->orderByDesc('id')->first(['id', 'numero_orden', 'tipo']);
            if ($pendiente) {
                throw OperacionRechazada::conflicto('La mesa tiene un pedido pendiente (orden '.($pendiente->numero_orden ?? '#'.$pendiente->id)
                    .'). Cóbralo o cancélalo antes de eliminarla.');
            }

            if (DB::table('facturas')->where('mesa_id', $id)->exists()) {
                if (! $mesa->estaArchivado()) {
                    $mesa->forceFill(['archivado_at' => now()])->save();
                }

                return self::ARCHIVADO;
            }

            $mesa->delete();

            return self::ELIMINADO;
        }, 3);
    }

    /** @return string self::ELIMINADO|self::ARCHIVADO */
    public static function eliminarInsumo(int $id): string
    {
        return DB::transaction(function () use ($id) {
            $insumo = Inventario::whereKey($id)->lockForUpdate()->firstOrFail();

            if (DB::table('movimientos_inventario')->where('inventario_id', $id)->exists()) {
                if (! $insumo->estaArchivado()) {
                    $insumo->forceFill(['archivado_at' => now()])->save();
                }

                return self::ARCHIVADO;
            }

            $insumo->delete();

            return self::ELIMINADO;
        }, 3);
    }

    /** Restaura un registro archivado (vuelve a estar disponible). */
    public static function restaurar(string $modelo, int $id): void
    {
        DB::transaction(function () use ($modelo, $id) {
            $registro = $modelo::whereKey($id)->lockForUpdate()->firstOrFail();
            $registro->forceFill(['archivado_at' => null])->save();
        });
    }

    public static function mensaje(string $resultado, string $entidad, bool $femenino = false): string
    {
        $o = $femenino ? 'a' : 'o';

        return $resultado === self::ARCHIVADO
            ? ucfirst($entidad).' archivad'.$o.': tiene historial, así que se conserva para las facturas y movimientos anteriores y ya no está disponible para operaciones nuevas.'
            : ucfirst($entidad).' eliminad'.$o.' correctamente.';
    }
}
