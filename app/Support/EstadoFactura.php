<?php

namespace App\Support;

/**
 * Interpretación única del estado de pago de una factura.
 *
 * Una factura está pagada si su estatus, sin distinguir mayúsculas ni espacios
 * alrededor, es "pagado" o "pagada". Cualquier otro valor (incluido NULL o
 * vacío) se considera pendiente. Las consultas SQL y las comprobaciones en PHP
 * deben usar esta misma regla para que todas las pantallas coincidan.
 */
final class EstadoFactura
{
    public const PAGADA = ['pagado', 'pagada'];

    /** Expresión SQL normalizada para la columna "estatus" (sin prefijo de tabla). */
    public const SQL = "LOWER(TRIM(COALESCE(estatus, '')))";

    /** Igual que SQL, para consultas con joins sobre la tabla facturas. */
    public const SQL_FACTURAS = "LOWER(TRIM(COALESCE(facturas.estatus, '')))";

    public static function esPagada(?string $estatus): bool
    {
        return in_array(strtolower(trim((string) $estatus)), self::PAGADA, true);
    }
}
