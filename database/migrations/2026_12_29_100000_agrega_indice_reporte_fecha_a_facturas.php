<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 05.4: índice para filtrar facturas por fecha de referencia en reportes,
 * dashboard y exportación (ReporteVentas::filtrarPorFecha):
 * pagada_at (cobro) + created_at (creación) + fecha (pedido sin hora) + tipo.
 *
 * tipo va al final a propósito: con tipo primero, MySQL elegía el índice para
 * consultas que solo filtran tipo = 'pos' (pedidos pendientes de cocina) y
 * recorría todas las facturas por el índice, más lento que sin él (79 → 122 ms
 * con 40.000 facturas). Así solo lo usan los filtros por fecha.
 *
 * Solo agrega un índice: no cambia columnas, datos ni índices existentes.
 * Si ya existe (ejecución repetida), no hace nada.
 */
return new class extends Migration
{
    private const INDICE = 'facturas_reporte_fecha_index';

    public function up(): void
    {
        if (Schema::hasIndex('facturas', self::INDICE)) {
            return;
        }

        Schema::table('facturas', function (Blueprint $table) {
            $table->index(['pagada_at', 'created_at', 'fecha', 'tipo'], self::INDICE);
        });
    }

    public function down(): void
    {
        if (Schema::hasIndex('facturas', self::INDICE)) {
            Schema::table('facturas', function (Blueprint $table) {
                $table->dropIndex(self::INDICE);
            });
        }
    }
};
