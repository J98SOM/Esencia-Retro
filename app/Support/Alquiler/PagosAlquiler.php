<?php

namespace App\Support\Alquiler;

use App\Exceptions\OperacionRechazada;
use App\Models\Factura;
use App\Models\PagoAlquiler;
use App\Support\Caja\MetodosPago;
use App\Support\Dinero;
use Illuminate\Validation\ValidationException;

/**
 * Registro de anticipos y abonos de alquileres.
 *
 * - Cada pago es un registro individual (factura, valor, método, fecha y hora
 *   real del servidor, usuario y referencia opcional). Un pago mixto son varias
 *   partes (una por método) registradas en la misma operación.
 * - Validación en el servidor: método admitido, valor positivo con máximo dos
 *   decimales y dentro del rango, suma no superior al saldo pendiente, factura
 *   no pagada ni histórica.
 * - Concurrencia: la factura se bloquea (FOR UPDATE) antes de leer el saldo, de
 *   modo que dos abonos simultáneos se serializan y el segundo ve el saldo ya
 *   reducido. La idempotencia (App\Support\Idempotencia) evita duplicados por
 *   doble clic, reintentos o reconexión.
 * - Los ingresos de alquiler NO entran en la caja POS ni en sus cierres.
 */
final class PagosAlquiler
{
    // Mismas claves que Caja POS (MetodosPago). La validación es más estricta que
    // MetodosPago::clasificar (que agrupa nombres libres históricos): no se unifican.
    public const METODOS = [MetodosPago::EFECTIVO => 'Efectivo', MetodosPago::TARJETA => 'Tarjeta', MetodosPago::QR => 'QR / Transferencia'];

    /** Alias aceptados en la entrada. */
    private const ALIAS = ['transferencia' => MetodosPago::QR, 'nequi' => MetodosPago::QR, 'daviplata' => MetodosPago::QR];

    public const MAX_PARTES = 3;

    /**
     * Normaliza las partes de un pago: [{metodo, valor, referencia?}].
     *
     * @return array<int, array{metodo:string, valor:int, referencia:?string}>
     */
    public static function partes(mixed $entrada, ?string $referenciaGeneral = null): array
    {
        if (! is_array($entrada) || $entrada === []) {
            throw ValidationException::withMessages(['pagos' => 'Indica al menos un pago con método y valor.']);
        }
        if (count($entrada) > self::MAX_PARTES) {
            throw ValidationException::withMessages(['pagos' => 'Un pago admite como máximo '.self::MAX_PARTES.' métodos.']);
        }

        $partes = [];
        foreach (array_values($entrada) as $i => $parte) {
            $n = $i + 1;
            if (! is_array($parte)) {
                throw ValidationException::withMessages(['pagos' => "Pago {$n} inválido."]);
            }
            $metodo = strtolower(trim((string) ($parte['metodo'] ?? '')));
            $metodo = self::ALIAS[$metodo] ?? $metodo;
            if (! array_key_exists($metodo, self::METODOS)) {
                throw ValidationException::withMessages(['pagos' => "Pago {$n}: método inválido (efectivo, tarjeta o QR/transferencia)."]);
            }
            $valor = Dinero::aCentavos($parte['valor'] ?? null, 'valor');
            if ($valor <= 0) {
                throw ValidationException::withMessages(['pagos' => "Pago {$n}: el valor debe ser mayor que cero."]);
            }
            $referencia = trim((string) ($parte['referencia'] ?? $referenciaGeneral ?? ''));
            $partes[] = [
                'metodo' => $metodo,
                'valor' => $valor,
                'referencia' => $referencia !== '' ? mb_substr($referencia, 0, 255) : null,
            ];
        }

        if (array_sum(array_column($partes, 'valor')) > Dinero::MAXIMO_CENTAVOS) {
            throw ValidationException::withMessages(['pagos' => 'El valor del pago excede el máximo permitido.']);
        }

        return $partes;
    }

    /**
     * Registra las partes sobre una factura YA BLOQUEADA (FOR UPDATE) dentro de
     * la transacción de la operación. Devuelve el estado resultante.
     */
    public static function aplicar(Factura $factura, array $partes, ?int $usuarioId): CuentaAlquiler
    {
        if ($factura->tipo !== 'evento') {
            throw new OperacionRechazada('Solo se registran pagos de alquileres.', 404);
        }

        $cuenta = CuentaAlquiler::para($factura);
        if (! $cuenta->aceptaPagos()) {
            throw OperacionRechazada::conflicto(match ($cuenta->estado) {
                CuentaAlquiler::PAGADO => 'El alquiler ya está pagado por completo: no se registró ningún pago.',
                CuentaAlquiler::HISTORICO_PAGADO => 'El alquiler figura como pagado en el registro histórico: no admite nuevos cobros.',
                default => $cuenta->aviso ?? 'El alquiler no admite pagos.',
            });
        }

        $suma = array_sum(array_column($partes, 'valor'));
        if ($suma > $cuenta->saldo()) {
            throw ValidationException::withMessages([
                'pagos' => 'El pago ('.Dinero::formato($suma).') supera el saldo pendiente ('.Dinero::formato($cuenta->saldo()).'). No se registró ningún pago.',
            ]);
        }

        $ahora = now();
        foreach ($partes as $parte) {
            PagoAlquiler::create([
                'factura_id' => $factura->id,
                'valor' => Dinero::aDecimal($parte['valor']),
                'metodo' => $parte['metodo'],
                'recibido_at' => $ahora,
                'user_id' => $usuarioId,
                'referencia' => $parte['referencia'],
            ]);
        }

        $factura->forceFill(['revision' => (int) $factura->revision + 1])->save();

        return CuentaAlquiler::sincronizar($factura);
    }
}
