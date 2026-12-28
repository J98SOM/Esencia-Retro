<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Libro de movimientos de inventario (etapa 04).
 *
 * Cada descuento (cantidad negativa) y cada devolución (positiva) de un insumo
 * por un ítem de pedido o un componente de petaco queda registrado. Las
 * devoluciones se calculan desde este libro, de modo que nunca se devuelve más
 * de lo que realmente se descontó (aunque cambien después el factor de
 * descuento o el insumo asociado al producto).
 *
 * Las referencias a ítems y componentes no llevan clave foránea a propósito:
 * el ítem puede eliminarse y su historial de movimientos debe conservarse. Los
 * pedidos anteriores a esta tabla no tienen movimientos (no se inventan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movimientos_inventario', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('inventario_id')->index();
            $table->unsignedBigInteger('producto_id')->nullable();
            $table->unsignedBigInteger('factura_id')->nullable()->index();
            $table->unsignedBigInteger('productosxfactura_id')->nullable()->index();
            $table->unsignedBigInteger('petaco_producto_id')->nullable()->index();
            $table->integer('cantidad');
            $table->string('motivo', 60);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_inventario');
    }
};
