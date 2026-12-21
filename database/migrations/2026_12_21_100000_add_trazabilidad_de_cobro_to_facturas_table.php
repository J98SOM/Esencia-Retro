<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trazabilidad de cobro (etapa 04). Columnas nuevas y opcionales: las facturas
 * históricas quedan con NULL (no se inventan turnos, fechas de cobro ni
 * responsables para el pasado).
 *
 * - apertura_caja_id: turno de caja en el que realmente se recibió el dinero.
 * - pagada_at: fecha y hora real del cobro (distinta de created_at/updated_at).
 * - creado_por: trabajador que abrió el pedido o registró la venta.
 * - cobrado_por: trabajador que realizó el cobro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facturas', function (Blueprint $table) {
            $table->foreignId('apertura_caja_id')->nullable()->after('mesa_id')
                ->constrained('aperturas_caja')->nullOnDelete();
            $table->dateTime('pagada_at')->nullable()->after('cambio');
            $table->foreignId('creado_por')->nullable()->after('pagada_at')
                ->constrained('users')->nullOnDelete();
            $table->foreignId('cobrado_por')->nullable()->after('creado_por')
                ->constrained('users')->nullOnDelete();

            $table->index('pagada_at');
        });
    }

    public function down(): void
    {
        Schema::table('facturas', function (Blueprint $table) {
            $table->dropForeign(['apertura_caja_id']);
            $table->dropForeign(['creado_por']);
            $table->dropForeign(['cobrado_por']);
            $table->dropIndex(['pagada_at']);
            $table->dropColumn(['apertura_caja_id', 'pagada_at', 'creado_por', 'cobrado_por']);
        });
    }
};
