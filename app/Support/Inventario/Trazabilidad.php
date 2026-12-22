<?php

namespace App\Support\Inventario;

/**
 * Estados de trazabilidad de inventario de un ítem de pedido
 * (productosxfactura) o de una bebida de petaco (petaco_productos).
 *
 * - completa: el libro de movimientos refleja todo lo descontado por la fila
 *   (incluye unidades agregadas sin descuento después de vincular un insumo).
 * - parcial: hay movimientos comprobados, pero una parte de las unidades no
 *   está cubierta por ellos (o no se puede saber cuántas lo están). Los
 *   movimientos se conservan y se devuelven al retirar la fila completa; las
 *   unidades de cantidad_sin_trazabilidad no se devuelven y se concilian.
 * - historica: sin ningún movimiento y el producto descuenta inventario hoy:
 *   vendida antes del libro; su descuento real es desconocido.
 * - sin_descuento: confirmado que no descontó inventario (operación registrada
 *   después del libro sin insumo activo o con factor 0, o concepto sin producto
 *   creado con el sistema actual). No genera conciliaciones.
 * - indeterminada: anterior al libro y no se puede saber si descontó (producto
 *   sin insumo hoy, que pudo tenerlo al venderse, o fila sin producto que puede
 *   ser un concepto personalizado o un producto eliminado). Se concilia.
 * - por_componentes: ítem principal de un petaco; nunca descuenta por sí mismo,
 *   la trazabilidad está en cada bebida.
 *
 * cantidad_sin_trazabilidad son las unidades de la fila cuya devolución no se
 * puede justificar con el libro: nunca se devuelven automáticamente y al
 * retirarlas se registra una conciliación (una sola vez: la cantidad se reduce
 * al retirarlas, dentro de la misma transacción y con la fila bloqueada).
 */
final class Trazabilidad
{
    public const COMPLETA = 'completa';
    public const PARCIAL = 'parcial';
    public const HISTORICA = 'historica';
    public const SIN_DESCUENTO = 'sin_descuento';
    public const INDETERMINADA = 'indeterminada';
    public const POR_COMPONENTES = 'por_componentes';

    public const ESTADOS = [self::COMPLETA, self::PARCIAL, self::HISTORICA, self::SIN_DESCUENTO, self::INDETERMINADA, self::POR_COMPONENTES];

    /** Estados cuyas unidades sin trazabilidad requieren conciliación al retirarse. */
    public const CON_UNIDADES_DESCONOCIDAS = [self::PARCIAL, self::HISTORICA, self::INDETERMINADA];

    /**
     * Estado de una fila después de un cambio de cantidad.
     *
     * @param  string|null  $estado  estado anterior (NULL en filas insertadas fuera del sistema)
     * @param  string  $sinTraza  unidades sin trazabilidad que quedan
     * @param  int  $neto  unidades de insumo descontadas netas según el libro
     */
    public static function trasCambio(?string $estado, string $sinTraza, int $neto): string
    {
        if ($estado === self::POR_COMPONENTES) {
            return $estado;
        }
        if (bccomp($sinTraza, '0', 2) > 0) {
            // Unidades desconocidas que conviven con movimientos comprobados
            if (in_array($estado, [self::HISTORICA, self::INDETERMINADA], true) && $neto > 0) {
                return self::PARCIAL;
            }

            return $estado ?? self::INDETERMINADA;
        }

        // Ya no quedan unidades desconocidas: lo que queda está en el libro
        return $neto > 0 ? self::COMPLETA : (($estado === self::COMPLETA) ? self::COMPLETA : self::SIN_DESCUENTO);
    }

    /** Motivo de la conciliación según el estado de la fila. */
    public static function motivoConciliacion(?string $estado, string $motivo): string
    {
        return $motivo.': '.match ($estado) {
            self::PARCIAL => 'trazabilidad parcial; no se puede determinar qué unidades cubren los movimientos registrados',
            self::INDETERMINADA => 'no se puede determinar si estas unidades descontaron inventario',
            default => 'unidades vendidas antes del registro de movimientos; su descuento real es desconocido',
        };
    }
}
