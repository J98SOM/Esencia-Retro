<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 05.3.1: descuentos programados (promociones) y su trazabilidad en ventas.
 *
 * 1. promociones: nombre, modalidad (semanal, fechas, mensual), porcentaje
 *    (DECIMAL 5,2: 0.01 a 99.99), alcance (todos, productos, categorias),
 *    activa, archivado_at y version (control de edición concurrente). Las
 *    promociones nunca se eliminan: se archivan (la historia de ventas las
 *    referencia).
 * 2. promocion_dias: cuándo aplica cada promoción. Una fila por día de la semana
 *    (1 = lunes ... 7 = domingo, ISO-8601), por número de día del mes (1-31) o
 *    por fecha calendario exacta (día, mes y año), según la modalidad.
 * 3. promocion_alcances: productos concretos (FK a productos) o categorías
 *    (texto de productos.categoria; los productos nuevos de la categoría
 *    participan solos). El alcance "todos" no necesita filas.
 * 4. productosxfactura: instantánea comercial de cada línea vendida (precio
 *    original, promoción con su nombre, porcentaje y descuento unitario).
 *    precio_unitario sigue siendo el precio efectivo de venta. Las líneas
 *    anteriores quedan con NULL (no se inventan históricos de descuentos).
 *
 * Solo agrega estructura. down() se niega a revertir si ya hay ventas con
 * promoción registrada, para no perder su trazabilidad.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promociones', function (Blueprint $table) {
            $table->id();
            $table->string('nombre', 120);
            $table->string('modalidad', 20);
            $table->decimal('porcentaje', 5, 2);
            $table->string('alcance', 20);
            $table->boolean('activa')->default(true);
            $table->timestamp('archivado_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['activa', 'archivado_at']);
        });

        Schema::create('promocion_dias', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promocion_id')->constrained('promociones')->cascadeOnDelete();
            $table->unsignedTinyInteger('dia_semana')->nullable();
            $table->unsignedTinyInteger('dia_mes')->nullable();
            $table->date('fecha')->nullable();

            $table->unique(['promocion_id', 'dia_semana']);
            $table->unique(['promocion_id', 'dia_mes']);
            $table->unique(['promocion_id', 'fecha']);
            $table->index('fecha');
        });

        Schema::create('promocion_alcances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('promocion_id')->constrained('promociones')->cascadeOnDelete();
            // Un producto sin historial puede eliminarse del catálogo: su alcance se va con él
            $table->foreignId('producto_id')->nullable()->constrained('productos')->cascadeOnDelete();
            $table->string('categoria', 255)->nullable();

            $table->unique(['promocion_id', 'producto_id']);
            $table->unique(['promocion_id', 'categoria']);
        });

        Schema::table('productosxfactura', function (Blueprint $table) {
            $table->decimal('precio_original', 14, 2)->nullable()->after('precio_unitario');
            $table->foreignId('promocion_id')->nullable()->after('precio_original')->constrained('promociones')->restrictOnDelete();
            $table->string('promocion_nombre', 120)->nullable()->after('promocion_id');
            $table->decimal('descuento_porcentaje', 5, 2)->nullable()->after('promocion_nombre');
            $table->decimal('descuento_unitario', 14, 2)->nullable()->after('descuento_porcentaje');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('productosxfactura', 'promocion_id')
            && DB::table('productosxfactura')->whereNotNull('promocion_id')->exists()) {
            throw new RuntimeException('Hay ventas registradas con promoción: no se revierte para no perder su trazabilidad.');
        }

        Schema::table('productosxfactura', function (Blueprint $table) {
            $table->dropForeign(['promocion_id']);
            $table->dropColumn(['precio_original', 'promocion_id', 'promocion_nombre', 'descuento_porcentaje', 'descuento_unitario']);
        });
        Schema::dropIfExists('promocion_alcances');
        Schema::dropIfExists('promocion_dias');
        Schema::dropIfExists('promociones');
    }
};
