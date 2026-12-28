<?php

namespace App\Support\Caja;

use App\Exceptions\OperacionRechazada;
use App\Models\AperturaCaja;
use App\Models\User;
use App\Support\Dinero;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Turno de caja: apertura, cierre y verificación de caja abierta.
 *
 * Orden de bloqueos de toda operación de venta/cobro (evita interbloqueos):
 *   1. turno abierto (lectura compartida)   2. mesa   3. secuencia
 *   4. factura                               5. inventario (por id ascendente)
 *
 * - Cada venta/cobro toma un bloqueo COMPARTIDO sobre la fila del turno abierto.
 *   Varias ventas pueden avanzar a la vez.
 * - El cierre toma un bloqueo EXCLUSIVO sobre la misma fila: espera a que
 *   terminen las ventas en curso y, mientras cierra, ninguna venta nueva puede
 *   imputarse a ese turno. Las que lleguen después ven la caja cerrada.
 * - Nunca hay dos cajas abiertas: lo garantiza el índice único de la columna
 *   generada abierta_unica, también entre conexiones simultáneas.
 */
final class TurnoCaja
{
    public const MENSAJE_CERRADA = 'La caja se encuentra cerrada. El administrador debe abrir caja para registrar ventas o cobros.';

    public static function actual(): ?AperturaCaja
    {
        return AperturaCaja::where('estado', 'abierta')->first();
    }

    /**
     * Turno abierto, bloqueado en modo compartido hasta el fin de la transacción.
     * Lanza 409 si la caja está cerrada.
     */
    public static function paraOperar(?string $redireccion = null): AperturaCaja
    {
        $turno = AperturaCaja::where('estado', 'abierta')->sharedLock()->first();
        if (! $turno) {
            throw OperacionRechazada::conflicto(self::MENSAJE_CERRADA, $redireccion)->conCodigo('caja_cerrada');
        }

        return $turno;
    }

    public static function abrir(User $usuario, string $trabajador, mixed $montoInicial, ?string $notas): AperturaCaja
    {
        $inicial = Dinero::aCentavos($montoInicial, 'monto inicial');

        try {
            return DB::transaction(function () use ($usuario, $trabajador, $inicial, $notas) {
                if (AperturaCaja::where('estado', 'abierta')->lockForUpdate()->exists()) {
                    throw OperacionRechazada::conflicto('Ya existe una caja abierta.');
                }

                return AperturaCaja::create([
                    'trabajador' => $trabajador,
                    'abierta_por' => $usuario->id,
                    // Compatibilidad: referencia histórica, ya no define el turno de una venta
                    'last_factura_id' => (int) (DB::table('facturas')->max('id') ?: 0),
                    'monto_inicial' => Dinero::aDecimal($inicial),
                    'fecha_apertura' => now(),
                    'estado' => 'abierta',
                    'notas' => $notas,
                ]);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Otra apertura simultánea ganó la carrera (índice único abierta_unica)
            throw OperacionRechazada::conflicto('Ya existe una caja abierta.');
        }
    }

    /**
     * Cierra el turno $turnoEsperado (el que el administrador estaba viendo)
     * congelando el arqueo. Espera a las ventas en curso (bloqueo exclusivo) y
     * calcula sobre los cobros ya confirmados. Si ese turno ya se cerró, o el
     * abierto es otro, se rechaza sin tocar la caja abierta.
     *
     * @return array{turno: AperturaCaja, arqueo: array}
     */
    public static function cerrar(User $usuario, mixed $montoContado, ?string $notas, int $turnoEsperado): array
    {
        $contado = Dinero::aCentavos($montoContado, 'monto final');

        return DB::transaction(function () use ($usuario, $contado, $notas, $turnoEsperado) {
            $turno = AperturaCaja::where('estado', 'abierta')->lockForUpdate()->first();
            if (! $turno || $turno->id !== $turnoEsperado) {
                $esperado = AperturaCaja::find($turnoEsperado);
                $detalle = $esperado && $esperado->estado === 'cerrada'
                    ? "El turno #{$turnoEsperado} ya fue cerrado".($esperado->fecha_cierre ? ' el '.$esperado->fecha_cierre->format('d/m/Y H:i') : '').'.'
                    : "El turno #{$turnoEsperado} no es el turno abierto.";
                throw OperacionRechazada::conflicto($detalle.($turno ? " Ahora está abierto el turno #{$turno->id}; no se modificó." : ' No hay ninguna caja abierta.').' Recarga la pantalla de caja.');
            }

            $arqueo = Arqueo::calcular($turno, $contado);

            $turno->update([
                'monto_final' => Dinero::aDecimal($contado),
                'ventas_efectivo' => Dinero::aDecimal($arqueo['ventas_netas_efectivo']),
                'ventas_tarjeta' => Dinero::aDecimal($arqueo['ventas_tarjeta']),
                'ventas_qr' => Dinero::aDecimal($arqueo['ventas_qr']),
                'efectivo_recibido' => Dinero::aDecimal($arqueo['efectivo_recibido']),
                'cambio_entregado' => Dinero::aDecimal($arqueo['cambio_entregado']),
                'efectivo_esperado' => Dinero::aDecimal($arqueo['efectivo_esperado']),
                'diferencia' => Dinero::aDecimal($arqueo['diferencia']),
                'cerrada_por' => $usuario->id,
                'fecha_cierre' => now(),
                'estado' => 'cerrada',
                'notas' => $turno->notas.($notas ? "\nNotas de Cierre: ".$notas : ''),
            ]);

            return ['turno' => $turno, 'arqueo' => $arqueo];
        }, 3);
    }
}
