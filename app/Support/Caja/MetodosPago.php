<?php

namespace App\Support\Caja;

/**
 * Métodos de pago de Caja POS: efectivo, tarjeta y QR (pago mixto permitido).
 *
 * clasificar() conserva la regla histórica con la que el arqueo agrupaba los
 * nombres libres guardados antes de esta etapa (p. ej. "visa" => tarjeta).
 */
final class MetodosPago
{
    public const EFECTIVO = 'efectivo';

    public const TARJETA = 'tarjeta';

    public const QR = 'qr';

    public const POS = [self::EFECTIVO, self::TARJETA, self::QR];

    public static function clasificar(?string $metodo): string
    {
        $m = strtolower(trim((string) $metodo));
        if (str_contains($m, 'tarjeta') || str_contains($m, 'pos') || str_contains($m, 'visa') || str_contains($m, 'mastercard')) {
            return self::TARJETA;
        }
        if (str_contains($m, 'efectivo')) {
            return self::EFECTIVO;
        }

        return self::QR;
    }
}
