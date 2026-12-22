<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Consecutivos únicos por tipo de factura ("0001", "0002", ...).
 *
 * Debe llamarse dentro de la transacción que crea la factura: bloquea la fila
 * del tipo en secuencias_factura (INSERT ... ON DUPLICATE KEY UPDATE) hasta el commit, de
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

        // La migración crea las filas de "pos" y "evento". Si faltara la del tipo
        // (fila borrada o tipo nuevo), se crea FUERA de esta transacción y queda
        // confirmada antes de bloquearla (ver asegurarFila).
        self::asegurarFila($tipo);

        // Una sola sentencia atómica reserva el número y deja la fila del tipo con
        // bloqueo EXCLUSIVO hasta el commit: las asignaciones simultáneas hacen
        // cola y nunca comparten número. GREATEST con el máximo existente conserva
        // la compatibilidad con facturas anteriores (nunca renumera). Si la fila
        // desapareciera entre asegurarFila y esta sentencia, la sentencia la crea.
        $ahora = now();
        $afectadas = DB::affectingStatement(
            'INSERT INTO secuencias_factura (tipo, ultimo, created_at, updated_at) VALUES (?, ? + 1, ?, ?)
             ON DUPLICATE KEY UPDATE ultimo = GREATEST(ultimo, ?) + 1, updated_at = ?',
            [$tipo, $existente, $ahora, $ahora, $existente, $ahora]
        );
        if ($afectadas !== 1 && $afectadas !== 2) { // 1: fila creada, 2: fila actualizada
            throw new LogicException("No se pudo reservar el consecutivo de tipo {$tipo}.");
        }
        // La fila está bloqueada por esta transacción: se lee su propio valor
        $siguiente = (int) DB::table('secuencias_factura')->where('tipo', $tipo)->value('ultimo');

        return self::formatear($siguiente);
    }

    /**
     * Crea la fila del tipo si falta, en una conexión propia en modo autocommit.
     *
     * Antes se creaba dentro de la transacción de negocio (INSERT IGNORE + UPDATE).
     * Si esa transacción se revertía (p. ej. producto archivado o sin existencias)
     * la fila desaparecía, y las transacciones que esperaban por ella quedaban con
     * bloqueos de hueco y se interbloqueaban al intentar crearla (1213); los
     * reintentos inmediatos podían agotarse y la venta respondía 500 (sin datos
     * confirmados). Creada y confirmada aparte, la fila no depende de ninguna
     * venta: las transacciones solo bloquean una fila existente. Crearla dos veces
     * es inofensivo (INSERT IGNORE con 0; el número real lo fija GREATEST).
     */
    private static function asegurarFila(string $tipo): void
    {
        if (DB::table('secuencias_factura')->where('tipo', $tipo)->exists()) {
            return;
        }

        $principal = DB::connection();
        $config = config('database.connections.'.$principal->getName());
        // Conexión NO persistente: una persistente podría reutilizar la misma sesión
        // de MySQL que la transacción en curso.
        unset($config['options'][\PDO::ATTR_PERSISTENT]);
        $nombre = 'secuencias_autonoma';
        $autonoma = DB::connectUsing($nombre, $config, true);
        try {
            $idPrincipal = (int) $principal->selectOne('SELECT CONNECTION_ID() AS id')->id;
            if ((int) $autonoma->selectOne('SELECT CONNECTION_ID() AS id')->id === $idPrincipal) {
                throw new LogicException('La secuencia debe crearse en una sesión de base de datos independiente.');
            }
            $autonoma->table('secuencias_factura')->insertOrIgnore([
                'tipo' => $tipo, 'ultimo' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } finally {
            DB::purge($nombre);
        }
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
