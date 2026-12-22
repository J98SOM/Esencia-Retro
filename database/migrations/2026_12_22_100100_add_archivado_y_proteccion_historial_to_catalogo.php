<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 04.1: protección del historial del catálogo.
 *
 * - productos, mesas e inventarios: archivado_at. Una entidad con historial ya
 *   no se elimina: se archiva (deja de estar disponible para operaciones nuevas
 *   y sigue apareciendo en las facturas y movimientos anteriores).
 * - Claves foráneas que destruían historial pasan a RESTRICT:
 *     petaco_productos.producto_id   CASCADE  (borraba bebidas de petacos)
 *     productosxfactura.producto_id  SET NULL (desvinculaba facturas)
 *     facturas.mesa_id               SET NULL (desvinculaba pedidos de su mesa)
 *   Así la base de datos rechaza cualquier eliminación directa que la
 *   aplicación no haya convertido en archivado. Ningún dato existente cambia.
 */
return new class extends Migration
{
    /** [tabla, columna, tabla referida, regla original] */
    private const CLAVES = [
        ['petaco_productos', 'producto_id', 'productos', 'cascade'],
        ['productosxfactura', 'producto_id', 'productos', 'set null'],
        ['facturas', 'mesa_id', 'mesas', 'set null'],
    ];

    public function up(): void
    {
        foreach (['productos', 'mesas', 'inventarios'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->timestamp('archivado_at')->nullable()->index();
            });
        }

        foreach (self::CLAVES as [$tabla, $columna, $referida]) {
            $this->redefinir($tabla, $columna, $referida, 'restrict');
        }
    }

    public function down(): void
    {
        foreach (self::CLAVES as [$tabla, $columna, $referida, $regla]) {
            $this->redefinir($tabla, $columna, $referida, $regla);
        }

        foreach (['productos', 'mesas', 'inventarios'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table) {
                $table->dropIndex([ 'archivado_at' ]);
                $table->dropColumn('archivado_at');
            });
        }
    }

    private function redefinir(string $tabla, string $columna, string $referida, string $regla): void
    {
        $nombre = $this->nombreClave($tabla, $columna);

        Schema::table($tabla, function (Blueprint $table) use ($nombre, $columna, $referida, $regla, $tabla) {
            if ($nombre) {
                $table->dropForeign($nombre);
            }
            $table->foreign($columna, $nombre ?: "{$tabla}_{$columna}_foreign")
                ->references('id')->on($referida)->onDelete($regla);
        });
    }

    private function nombreClave(string $tabla, string $columna): ?string
    {
        if (DB::getDriverName() !== 'mysql') {
            return "{$tabla}_{$columna}_foreign";
        }

        return DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $tabla)
            ->where('COLUMN_NAME', $columna)
            ->whereNotNull('REFERENCED_TABLE_NAME')
            ->value('CONSTRAINT_NAME');
    }
};
