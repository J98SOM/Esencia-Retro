<?php

namespace App\Support\Alquiler;

use App\Models\Factura;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Dinero;
use App\Support\EstadoFactura;
use Illuminate\Validation\ValidationException;

/**
 * Reglas de las facturas de alquiler (eventos), separadas del POS.
 *
 * - Siempre tipo "evento", con su propio consecutivo (Consecutivos 'evento').
 * - Se conservan los conceptos personalizados (ítems sin producto) y los precios
 *   que fija la administración, pero cantidad y precio se validan y el total se
 *   calcula en el servidor a partir de los ítems.
 * - Cada línea conserva su identificador (productosxfactura.id) al editar: ver
 *   EdicionAlquiler. Las líneas nuevas llegan sin id.
 * - Estado y pagos (etapa 05.1): el estado se deriva de los pagos registrados
 *   (CuentaAlquiler, PagosAlquiler). Elegir un método de pago ya no marca la
 *   factura como pagada ni crea un pago sin valor confirmado.
 * - Los ingresos de alquiler no entran en el arqueo de caja POS.
 */
final class FacturaAlquiler
{
    public const MAX_CANTIDAD = '100000';

    public const MAX_ITEMS = 200;

    /**
     * @return array{lineas: array<int, array{id:?int, producto_id:?int, descripcion:?string, cantidad:string, precio_unitario:string}>, total:int}
     */
    public static function lineas(mixed $items, array $archivadosPermitidos = []): array
    {
        if (! is_array($items) || $items === []) {
            throw ValidationException::withMessages(['items' => 'Agrega al menos un ítem con descripción, cantidad y precio válidos.']);
        }
        if (count($items) > self::MAX_ITEMS) {
            throw ValidationException::withMessages(['items' => 'Demasiados ítems en una sola factura.']);
        }

        $lineas = [];
        $total = 0;
        foreach (array_values($items) as $i => $item) {
            if (! is_array($item)) {
                throw ValidationException::withMessages(['items' => 'Ítem '.($i + 1).' inválido.']);
            }
            $n = $i + 1;
            $descripcion = trim((string) ($item['desc'] ?? $item['descripcion'] ?? ''));
            $cantidad = $item['cant'] ?? $item['cantidad'] ?? null;
            $precio = $item['precio'] ?? $item['precio_unitario'] ?? null;

            // Fila vacía del formulario
            if ($descripcion === '' && empty($item['producto_id']) && empty((float) $cantidad) && empty((float) $precio)) {
                continue;
            }

            $lineaId = null;
            $idEntrada = $item['id'] ?? null;
            if ($idEntrada !== null && $idEntrada !== '') {
                if (! is_numeric($idEntrada) || (int) $idEntrada != $idEntrada || (int) $idEntrada <= 0) {
                    throw ValidationException::withMessages(['items' => "Ítem {$n}: identificador de línea inválido."]);
                }
                $lineaId = (int) $idEntrada;
            }

            $productoId = null;
            $pid = $item['producto_id'] ?? null;
            if ($pid !== null && $pid !== '') {
                if (! is_numeric($pid) || (int) $pid != $pid || ! Producto::whereKey((int) $pid)->exists()) {
                    throw ValidationException::withMessages(['items' => "Ítem {$n}: el producto indicado no existe."]);
                }
                $productoId = (int) $pid;
                if (! in_array($productoId, array_map('intval', $archivadosPermitidos), true) && Producto::whereKey($productoId)->whereNotNull('archivado_at')->exists()) {
                    throw ValidationException::withMessages(['items' => "Ítem {$n}: el producto ya no está disponible (archivado)."]);
                }
            }
            if ($productoId === null && $descripcion === '') {
                throw ValidationException::withMessages(['items' => "Ítem {$n}: indica una descripción o un producto."]);
            }

            $cantidadTexto = self::decimal($cantidad, "Ítem {$n}: la cantidad");
            if (bccomp($cantidadTexto, '0', 2) <= 0 || bccomp($cantidadTexto, self::MAX_CANTIDAD, 2) > 0) {
                throw ValidationException::withMessages(['items' => "Ítem {$n}: la cantidad debe ser mayor que cero y como máximo ".self::MAX_CANTIDAD.'.']);
            }
            $precioCentavos = Dinero::aCentavos($precio, 'items');

            $total += Dinero::subtotalLinea(Dinero::aDecimal($precioCentavos), $cantidadTexto);
            $lineas[] = [
                'id' => $lineaId,
                'producto_id' => $productoId,
                'descripcion' => $descripcion !== '' ? mb_substr($descripcion, 0, 255) : null,
                'cantidad' => $cantidadTexto,
                'precio_unitario' => Dinero::aDecimal($precioCentavos),
            ];
        }

        if ($lineas === []) {
            throw ValidationException::withMessages(['items' => 'Agrega al menos un ítem con descripción, cantidad y precio válidos.']);
        }
        if ($total > Dinero::MAXIMO_CENTAVOS) {
            throw ValidationException::withMessages(['items' => 'El total de la factura excede el máximo permitido.']);
        }

        return ['lineas' => $lineas, 'total' => $total];
    }

    /** Si el cliente envía un total, debe coincidir con el calculado. */
    public static function verificarTotal(mixed $totalCliente, int $totalServidor): void
    {
        if ($totalCliente === null || $totalCliente === '') {
            return;
        }
        // Tolerancia de 1 centavo: el navegador calcula con coma flotante
        if (! is_numeric($totalCliente) || abs((int) round(((float) $totalCliente) * 100) - $totalServidor) > 1) {
            throw ValidationException::withMessages([
                'total' => 'El total enviado no coincide con los ítems (total calculado: '.Dinero::formato($totalServidor).'). Revisa cantidades y precios.',
            ]);
        }
    }

        /**
     * El estado de un alquiler depende de los pagos registrados (CuentaAlquiler),
     * no de una selección del usuario: "pendiente" o vacío se aceptan (sin
     * efecto); "pagada" se rechaza para que nadie crea haber registrado un cobro.
     */
    public static function validarEstatus(mixed $valor): void
    {
        if ($valor === null || $valor === '' || strtolower(trim((string) $valor)) === 'pendiente') {
            return;
        }
        $texto = strtolower(trim((string) $valor));
        if (EstadoFactura::esPagada($texto)) {
            throw ValidationException::withMessages(['estatus' => 'El estado del alquiler se calcula con los pagos registrados. '
                .'Registra el anticipo o el abono con su método y valor; no se puede marcar como pagado manualmente.']);
        }

        throw ValidationException::withMessages(['estatus' => 'Estatus inválido.']);
    }

    /** Los pagos ya no se envían con la factura (metodos/medio con valor): se registran individualmente. */
    public static function rechazarMetodosConValor(array $invoice): void
    {
        if (array_key_exists('metodos', $invoice) && ! empty($invoice['metodos'])) {
            throw ValidationException::withMessages(['metodos' => 'Los pagos se registran individualmente (anticipo al crear o abonos '
                .'desde el alquiler guardado), con método, valor y referencia. No se reemplazan ni se editan con la factura.']);
        }
    }

    /** Crea los ítems (los observers descuentan inventario de los productos). */
    public static function crearItems(Factura $factura, array $lineas): void
    {
        foreach ($lineas as $linea) {
            unset($linea['id']);
            ProductoXFactura::create($linea + ['factura_id' => $factura->id]);
        }
    }

    /** Fecha del documento: Y-m-d válida. */
    public static function fecha(mixed $valor, ?string $actual = null): string
    {
        if ($valor === null || $valor === '') {
            return $actual ?? now()->toDateString();
        }
        $texto = trim((string) $valor);
        $fecha = \DateTime::createFromFormat('!Y-m-d', $texto);
        if (! $fecha || $fecha->format('Y-m-d') !== $texto) {
            throw ValidationException::withMessages(['fecha' => 'La fecha debe tener el formato AAAA-MM-DD.']);
        }

        return $texto;
    }
    private static function decimal(mixed $valor, string $campo): string
    {
        if (is_int($valor)) {
            return $valor.'.00';
        }
        $texto = is_float($valor) ? rtrim(rtrim(number_format($valor, 6, '.', ''), '0'), '.') : trim((string) $valor);
        if (! preg_match('/^\d{1,9}(\.\d{1,2})?$/', $texto)) {
            throw ValidationException::withMessages(['items' => "{$campo} debe ser un número positivo con máximo 2 decimales."]);
        }

        return bcadd($texto, '0', 2);
    }
}
