<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Arqueo detallado y garantía de una sola caja abierta (etapa 04).
 *
 * - abierta_unica: columna generada (1 si la caja está abierta, NULL si no) con
 *   índice único. MySQL admite varios NULL en un índice único, así que puede
 *   haber muchas cajas cerradas pero nunca dos abiertas, ni siquiera con
 *   aperturas simultáneas desde conexiones distintas.
 * - Desglose del arqueo congelado al cierre. Los cierres históricos quedan con
 *   NULL: su desglose real no se puede reconstruir sin inventar datos.
 *
 * Si la base ya tiene más de una caja abierta, la migración se detiene sin
 * cambiar nada: un administrador debe decidir cuál cerrar.
 */
return new class extends Migration
{
    public function up(): void
    {
        $abiertas = DB::table('aperturas_caja')->where('estado', 'abierta')->count();
        if ($abiertas > 1) {
            throw new RuntimeException(
                "Hay {$abiertas} cajas abiertas. Cierre manualmente las sobrantes antes de migrar "
                .'(la migración no elige cuál conservar).'
            );
        }

        Schema::table('aperturas_caja', function (Blueprint $table) {
            $table->foreignId('abierta_por')->nullable()->after('trabajador')
                ->constrained('users')->nullOnDelete();
            $table->foreignId('cerrada_por')->nullable()->after('abierta_por')
                ->constrained('users')->nullOnDelete();

            $table->decimal('efectivo_recibido', 14, 2)->nullable()->after('ventas_qr');
            $table->decimal('cambio_entregado', 14, 2)->nullable()->after('efectivo_recibido');
            $table->decimal('efectivo_esperado', 14, 2)->nullable()->after('cambio_entregado');
            $table->decimal('diferencia', 14, 2)->nullable()->after('efectivo_esperado');

            $table->unsignedTinyInteger('abierta_unica')->nullable()
                ->storedAs("CASE WHEN estado = 'abierta' THEN 1 ELSE NULL END");
            $table->unique('abierta_unica', 'aperturas_caja_una_abierta_unique');
        });
    }

    public function down(): void
    {
        Schema::table('aperturas_caja', function (Blueprint $table) {
            $table->dropUnique('aperturas_caja_una_abierta_unique');
            $table->dropColumn('abierta_unica');
            $table->dropForeign(['abierta_por']);
            $table->dropForeign(['cerrada_por']);
            $table->dropColumn([
                'abierta_por', 'cerrada_por', 'efectivo_recibido', 'cambio_entregado',
                'efectivo_esperado', 'diferencia',
            ]);
        });
    }
};
