<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Montos en pesos colombianos representados como enteros de centavos.
 *
 * Nunca se opera con float: los valores de entrada (formularios, JSON) y los
 * DECIMAL de la base se convierten desde su representación textual. Así no hay
 * errores de redondeo (p. ej. 0.1 + 0.2) en totales, pagos, cambio ni arqueos.
 * No se introducen impuestos, propinas, descuentos ni cargos.
 */
final class Dinero
{
    /** Límite de seguridad por monto: 100.000 millones de pesos. */
    public const MAXIMO_CENTAVOS = 10_000_000_000_000;

    /**
     * Convierte un monto de entrada (no negativo, hasta 2 decimales) a centavos.
     * Vacío o null equivale a 0. Lanza ValidationException si no es válido.
     */
    public static function aCentavos(mixed $valor, string $campo = 'monto'): int
    {
        if ($valor === null || $valor === '') {
            return 0;
        }

        if (is_int($valor)) {
            $texto = (string) $valor;
        } elseif (is_float($valor)) {
            if (! is_finite($valor)) {
                throw self::invalido($campo);
            }
            // Representación decimal exacta de lo que llegó (p. ej. 15000.5 => "15000.5")
            $texto = rtrim(rtrim(sprintf('%.6F', $valor), '0'), '.');
        } elseif (is_string($valor)) {
            $texto = trim($valor);
        } else {
            throw self::invalido($campo);
        }

        if (str_starts_with($texto, '-')) {
            throw ValidationException::withMessages([$campo => "El {$campo} no puede ser negativo."]);
        }
        if (! preg_match('/^(\d{1,13})(?:\.(\d{1,2}))?$/', $texto, $partes)) {
            throw self::invalido($campo);
        }

        $centavos = (int) $partes[1] * 100 + (int) str_pad($partes[2] ?? '0', 2, '0');
        if ($centavos > self::MAXIMO_CENTAVOS) {
            throw ValidationException::withMessages([$campo => "El {$campo} excede el máximo permitido."]);
        }

        return $centavos;
    }

    /** DECIMAL leído de la base ("15000.00") a centavos. */
    public static function desdeBaseDeDatos(mixed $valor): int
    {
        if ($valor === null || $valor === '') {
            return 0;
        }
        $texto = is_string($valor) ? trim($valor) : (string) $valor;
        $negativo = str_starts_with($texto, '-');
        $texto = ltrim($texto, '-');
        if (! preg_match('/^(\d+)(?:\.(\d+))?$/', $texto, $partes)) {
            return 0;
        }
        $decimales = substr(str_pad($partes[2] ?? '0', 2, '0'), 0, 2);
        $centavos = (int) $partes[1] * 100 + (int) $decimales;

        return $negativo ? -$centavos : $centavos;
    }

    /** Subtotal exacto de una línea: precio (DECIMAL) x cantidad (DECIMAL), en centavos. */
    public static function subtotalLinea(mixed $precioUnitario, mixed $cantidad): int
    {
        $precio = (string) ($precioUnitario ?? '0');
        $cant = (string) ($cantidad ?? '0');

        return self::desdeBaseDeDatos(bcmul($precio === '' ? '0' : $precio, $cant === '' ? '0' : $cant, 2));
    }

    /** Centavos a texto DECIMAL para la base: 1234550 => "12345.50". */
    public static function aDecimal(int $centavos): string
    {
        $signo = $centavos < 0 ? '-' : '';
        $absoluto = abs($centavos);

        return $signo.intdiv($absoluto, 100).'.'.str_pad((string) ($absoluto % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Formato de presentación en pesos: 7000000 => "$70.000". */
    public static function formato(int $centavos): string
    {
        $pesos = intdiv($centavos, 100);
        $resto = abs($centavos % 100);

        return ($centavos < 0 ? '-' : '').'$'.number_format(abs($pesos), 0, ',', '.').($resto ? ','.str_pad((string) $resto, 2, '0', STR_PAD_LEFT) : '');
    }

    private static function invalido(string $campo): ValidationException
    {
        return ValidationException::withMessages([$campo => "El {$campo} debe ser un número válido con máximo dos decimales."]);
    }
}
