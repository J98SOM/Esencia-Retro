<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de operaciones idempotentes de venta y cobro (etapa 04).
 *
 * La clave (operacion, clave) es única: el reintento de una misma operación
 * (doble clic, reenvío, reconexión o peticiones simultáneas) encuentra el
 * registro existente y recibe la misma respuesta, sin crear otra factura, otro
 * pago ni otro descuento de inventario. La huella detecta el uso de una misma
 * clave para una operación distinta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operaciones_idempotentes', function (Blueprint $table) {
            $table->id();
            $table->string('operacion', 40);
            $table->string('clave', 100);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->char('huella', 64);
            $table->foreignId('factura_id')->nullable()->constrained('facturas')->nullOnDelete();
            $table->unsignedSmallInteger('estado_http')->nullable();
            $table->json('respuesta')->nullable();
            $table->timestamps();

            $table->unique(['operacion', 'clave']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operaciones_idempotentes');
    }
};
