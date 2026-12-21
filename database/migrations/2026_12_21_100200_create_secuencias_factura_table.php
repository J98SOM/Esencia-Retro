<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Secuencia de consecutivos por tipo de factura (etapa 04).
 *
 * Cada asignación bloquea la fila del tipo (SELECT ... FOR UPDATE) dentro de la
 * transacción que crea la factura, de modo que dos peticiones simultáneas nunca
 * obtienen el mismo número. Se inicializa con el máximo numérico actual de cada
 * tipo; las facturas existentes no se renumeran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('secuencias_factura', function (Blueprint $table) {
            $table->string('tipo', 30)->primary();
            $table->unsignedBigInteger('ultimo')->default(0);
            $table->timestamps();
        });

        $tipos = DB::table('facturas')->select('tipo')->distinct()->pluck('tipo')
            ->merge(['pos', 'evento'])->filter()->unique();

        foreach ($tipos as $tipo) {
            $maximo = (int) DB::table('facturas')
                ->where('tipo', $tipo)
                ->whereRaw("numero_orden REGEXP '^[0-9]+$'")
                ->max(DB::raw('CAST(numero_orden AS UNSIGNED)'));

            DB::table('secuencias_factura')->insert([
                'tipo' => $tipo, 'ultimo' => $maximo, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('secuencias_factura');
    }
};
