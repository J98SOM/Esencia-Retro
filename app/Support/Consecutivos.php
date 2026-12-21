<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Consecutivos únicos por tipo de factura ("0001", "0002", ...).
 *
 * Debe llamarse dentro de la transacción que crea la factura: bloquea la fila
 * del tipo en secuencias_factura (UPDATE de la fila existente) hasta el commit, de
 * modo que dos creaciones simultáneas se ordenan y nunca comparten número. Si
 * la transacción se revierte, el número no se consume.
 *
 * Por compatibilidad también considera el máximo numérico ya existente en
 * facturas (registros creados antes de la secuencia). Nunca renumera.
 */
final class Consecutivos
{
    public static function siguiente(string $tipo): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Los consecutivos solo se asignan dentro de una transacción.');
        }

        $existente = (int) DB::table('facturas')
            ->where('tipo', $tipo)
            ->whereRaw("numero_orden REGEXP '^[0-9]+$'")
            ->max(DB::raw('CAST(numero_orden AS UNSIGNED)'));

        // La migración crea las filas de "pos" y "evento". Solo si faltara (tipo
        // nuevo o fila borrada) se crea aquí; ese caso raro puede interbloquear
        // con otra creación simultánea y lo resuelve el reintento de la transacción.
        if (! DB::table('secuencias_factura')->where('tipo', $tipo)->exists()) {
            DB::table('secuencias_factura')->insertOrIgnore([
                'tipo' => $tipo, 'ultimo' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        // Bloqueo exclusivo de una sola fila existente hasta el commit: las
        // asignaciones simultáneas hacen cola. GREATEST con el máximo existente
        // conserva la compatibilidad con facturas anteriores (nunca renumera).
        $afectadas = DB::update(
            'UPDATE secuencias_factura SET ultimo = LAST_INSERT_ID(GREATEST(ultimo, ?) + 1), updated_at = ? WHERE tipo = ?',
            [$existente, now(), $tipo]
        );
        if ($afectadas !== 1) {
            throw new LogicException("No se pudo reservar el consecutivo de tipo {$tipo}.");
        }
        $siguiente = (int) DB::selectOne('SELECT LAST_INSERT_ID() AS ultimo')->ultimo;

        return self::formatear($siguiente);
    }

    /** Próximo número estimado, solo para mostrar en pantalla (no lo reserva). */
    public static function vistaPrevia(string $tipo): string
    {
        $ultimo = (int) DB::table('secuencias_factura')->where('tipo', $tipo)->value('ultimo');
        $existente = (int) DB::table('facturas')->where('tipo', $tipo)
            ->whereRaw("numero_orden REGEXP '^[0-9]+$'")
            ->max(DB::raw('CAST(numero_orden AS UNSIGNED)'));

        return self::formatear(max($ultimo, $existente) + 1);
    }

    /** Formato conservado del sistema: al menos 4 dígitos con ceros a la izquierda. */
    public static function formatear(int $numero): string
    {
        return str_pad((string) $numero, 4, '0', STR_PAD_LEFT);
    }
}
