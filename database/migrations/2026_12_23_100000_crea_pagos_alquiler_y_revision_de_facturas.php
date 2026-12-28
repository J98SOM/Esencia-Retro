<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 05.1: pagos individuales de alquileres y control de versión.
 *
 * 1. pagos_alquiler: cada anticipo o abono recibido de un alquiler (factura tipo
 *    "evento"), con su valor, método, fecha y hora real de recepción, usuario
 *    responsable y referencia opcional. El estado del alquiler (pendiente,
 *    parcialmente pagado, pagado) se deriva de estos registros. La clave
 *    foránea es RESTRICT: una factura con pagos no puede eliminarse (ni por
 *    cascada); las anulaciones formales llegan en la etapa 05.4.
 *
 * 2. facturas.revision: contador que aumenta con cada edición o pago de un
 *    alquiler. El formulario envía la revisión que estaba viendo y el servidor
 *    rechaza el guardado si cambió (formulario desactualizado).
 *
 * Solo agrega estructura: no modifica ni reinterpreta datos existentes. Las
 *    facturas históricas (marcadas pagadas con metodos_pago incompletos) se
 *    conservan tal cual y se identifican al leerlas (App\Support\Alquiler\CuentaAlquiler).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pagos_alquiler', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factura_id')->constrained('facturas')->restrictOnDelete();
            $table->decimal('valor', 14, 2);
            $table->string('metodo', 20);
            $table->dateTime('recibido_at');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('referencia', 255)->nullable();
            $table->timestamps();

            $table->index('recibido_at');
        });

        Schema::table('facturas', function (Blueprint $table) {
            $table->unsignedInteger('revision')->default(0)->after('cobrado_por');
        });
    }

    public function down(): void
    {
        // Solo si no hay pagos registrados: nunca se pierden pagos al revertir
        if (Schema::hasTable('pagos_alquiler') && \Illuminate\Support\Facades\DB::table('pagos_alquiler')->exists()) {
            throw new RuntimeException('pagos_alquiler contiene pagos registrados: no se revierte para no perder información.');
        }
        Schema::dropIfExists('pagos_alquiler');
        Schema::table('facturas', function (Blueprint $table) {
            $table->dropColumn('revision');
        });
    }
};
