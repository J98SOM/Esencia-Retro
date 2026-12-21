<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Consecutivos únicos por tipo de factura ("0001", "0002", ...).
 *
 * Debe llamarse dentro de la transacción que crea la factura: bloquea la fila
 * del tipo en secuencias_factura (SELECT ... FOR UPDATE) hasta el commit, de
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

        $fila = self::bloquear($tipo);
        if ($fila === null) {
            DB::table('secuencias_factura')->insertOrIgnore([
                'tipo' => $tipo, 'ultimo' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $fila = self::bloquear($tipo);
        }

        $existente = (int) DB::table('facturas')
            ->where('tipo', $tipo)
            ->whereRaw("numero_orden REGEXP '^[0-9]+$'")
            ->max(DB::raw('CAST(numero_orden AS UNSIGNED)'));

        $siguiente = max((int) $fila->ultimo, $existente) + 1;

        DB::table('secuencias_factura')->where('tipo', $tipo)->update([
            'ultimo' => $siguiente, 'updated_at' => now(),
        ]);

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

    private static function bloquear(string $tipo): ?object
    {
        return DB::table('secuencias_factura')->where('tipo', $tipo)->lockForUpdate()->first();
    }
}
