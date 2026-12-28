<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 04.1: trazabilidad de devoluciones y ajustes manuales de inventario.
 *
 * 1. productosxfactura / petaco_productos.cantidad_sin_trazabilidad: unidades
 *    del ítem (o de la bebida del petaco, en total) vendidas ANTES del libro de
 *    movimientos. Su descuento real es desconocido, así que nunca se devuelven
 *    automáticamente: al retirarlas se registra una conciliación pendiente.
 *    Las operaciones nuevas quedan en 0 aunque no hayan descontado nada (sin
 *    insumo o factor 0): en ese caso no hay nada que devolver.
 *    Se marcan como históricas las filas existentes sin ningún movimiento.
 *
 * 2. movimientos_inventario: tipo, stock anterior, stock resultante y detalle
 *    (motivo escrito por el usuario) para ventas, devoluciones, entradas,
 *    salidas y correcciones manuales.
 *
 * 3. Saldo inicial: un movimiento por insumo existente con el stock que tenía
 *    al iniciarse el libro (stock actual menos los movimientos ya registrados),
 *    de modo que desde aquí el stock = suma de movimientos y cualquier cambio
 *    no registrado es detectable. No se modifica el stock de ningún insumo.
 *
 * 4. conciliaciones_inventario: retiros de unidades sin trazabilidad que el
 *    administrador debe revisar con un conteo físico (ver
 *    `php artisan inventario:conciliaciones`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productosxfactura', function (Blueprint $table) {
            $table->decimal('cantidad_sin_trazabilidad', 12, 2)->default(0)->after('cantidad');
        });
        Schema::table('petaco_productos', function (Blueprint $table) {
            $table->decimal('cantidad_sin_trazabilidad', 12, 2)->default(0)->after('cantidad');
        });

        // Filas anteriores al libro de movimientos (ninguna referencia en él)
        DB::statement('UPDATE productosxfactura p SET p.cantidad_sin_trazabilidad = p.cantidad
            WHERE NOT EXISTS (SELECT 1 FROM movimientos_inventario m WHERE m.productosxfactura_id = p.id AND m.petaco_producto_id IS NULL)');
        DB::statement('UPDATE petaco_productos b JOIN productosxfactura p ON p.id = b.productosxfactura_id
            SET b.cantidad_sin_trazabilidad = b.cantidad * p.cantidad
            WHERE NOT EXISTS (SELECT 1 FROM movimientos_inventario m WHERE m.petaco_producto_id = b.id)');

        Schema::table('movimientos_inventario', function (Blueprint $table) {
            $table->string('tipo', 20)->nullable()->after('cantidad');
            $table->integer('stock_anterior')->nullable()->after('tipo');
            $table->integer('stock_resultante')->nullable()->after('stock_anterior');
            $table->string('detalle', 255)->nullable()->after('motivo');
        });
        DB::table('movimientos_inventario')->where('cantidad', '<', 0)->update(['tipo' => 'venta']);
        DB::table('movimientos_inventario')->where('cantidad', '>', 0)->update(['tipo' => 'devolucion']);

        $ahora = now();
        foreach (DB::table('inventarios')->orderBy('id')->get(['id', 'producto_id', 'stock_inicial']) as $insumo) {
            $registrado = (int) DB::table('movimientos_inventario')->where('inventario_id', $insumo->id)->sum('cantidad');
            $saldo = (int) $insumo->stock_inicial - $registrado;
            DB::table('movimientos_inventario')->insert([
                'inventario_id' => $insumo->id,
                'producto_id' => $insumo->producto_id,
                'cantidad' => $saldo,
                'tipo' => 'saldo_inicial',
                'stock_anterior' => null,
                'stock_resultante' => $saldo,
                'motivo' => 'Saldo al iniciar el libro de movimientos',
                'detalle' => 'Stock existente antes del registro de movimientos (etapa 04.1); no es una entrada nueva.',
                'created_at' => $ahora,
            ]);
        }

        Schema::create('conciliaciones_inventario', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('producto_id')->nullable()->index();
            $table->unsignedBigInteger('factura_id')->nullable()->index();
            $table->unsignedBigInteger('productosxfactura_id')->nullable();
            $table->unsignedBigInteger('petaco_producto_id')->nullable();
            $table->decimal('cantidad', 12, 2);
            $table->string('motivo', 120);
            $table->string('estado', 20)->default('pendiente')->index();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resuelta_por')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('resuelta_at')->nullable();
            $table->text('nota_resolucion')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conciliaciones_inventario');
        DB::table('movimientos_inventario')->where('tipo', 'saldo_inicial')->delete();
        Schema::table('movimientos_inventario', function (Blueprint $table) {
            $table->dropColumn(['tipo', 'stock_anterior', 'stock_resultante', 'detalle']);
        });
        Schema::table('petaco_productos', function (Blueprint $table) {
            $table->dropColumn('cantidad_sin_trazabilidad');
        });
        Schema::table('productosxfactura', function (Blueprint $table) {
            $table->dropColumn('cantidad_sin_trazabilidad');
        });
    }
};
