<?php

namespace App\Support\Alquiler;

use App\Models\Factura;
use App\Models\MetodoPago;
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
 *   calcula en el servidor a partir de los ítems (antes se guardaba el total
 *   enviado por el cliente).
 * - Estatus: "pendiente" se respeta (no se asume pagada). Si no se envía, se
 *   mantiene la regla previa del formulario (pagada al registrarse, porque el
 *   formulario exige el medio de pago) - decisión documentada para autorizar.
 * - Pago con un solo medio: si la factura está pagada, el valor es el total del
 *   servidor (antes quedaba NULL); si está pendiente, el valor queda NULL (medio
 *   previsto, aún no recibido). Varios métodos con valores explícitos se
 *   guardan tal cual (anticipos, abonos y saldos requieren confirmación de
 *   negocio antes de imponer reglas).
 * - Los ingresos de alquiler no entran en el arqueo de caja POS.
 */
final class FacturaAlquiler
{
    public const MAX_CANTIDAD = '100000';

    public const MAX_ITEMS = 200;

    /**
     * @return array{lineas: array<int, array{producto_id:?int, descripcion:?string, cantidad:string, precio_unitario:string}>, total:int}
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

    /** Normaliza el estatus: "pagada" o "pendiente". */
    public static function estatus(mixed $valor, ?string $actual = null): string
    {
        if ($valor === null || $valor === '') {
            return $actual ?? 'pagada';
        }
        $texto = strtolower(trim((string) $valor));
        if (EstadoFactura::esPagada($texto)) {
            return 'pagada';
        }
        if ($texto === 'pendiente') {
            return 'pendiente';
        }

        throw ValidationException::withMessages(['estatus' => 'Estatus inválido: usa "pagada" o "pendiente".']);
    }

    /**
     * Métodos de pago a registrar.
     *
     * @return array<int, array{metodo:string, valor:?string}>
     */
    public static function metodos(array $invoice, string $estatus, int $total): array
    {
        $pagada = EstadoFactura::esPagada($estatus);

        if (! empty($invoice['metodos'])) {
            if (! is_array($invoice['metodos']) || count($invoice['metodos']) > 10) {
                throw ValidationException::withMessages(['metodos' => 'Métodos de pago inválidos.']);
            }
            $metodos = [];
            foreach ($invoice['metodos'] as $mp) {
                $metodo = trim((string) ($mp['metodo'] ?? ''));
                if ($metodo === '') {
                    throw ValidationException::withMessages(['metodos' => 'Cada método de pago necesita un nombre.']);
                }
                $valor = $mp['valor'] ?? null;
                $metodos[] = [
                    'metodo' => mb_substr($metodo, 0, 50),
                    'valor' => ($valor === null || $valor === '') ? null : Dinero::aDecimal(Dinero::aCentavos($valor, 'metodos')),
                ];
            }

            return $metodos;
        }

        $medio = trim((string) ($invoice['medio_pago'] ?? ''));
        if ($medio === '') {
            return [];
        }

        return [['metodo' => mb_substr($medio, 0, 50), 'valor' => $pagada ? Dinero::aDecimal($total) : null]];
    }

    /** Crea los ítems (los observers descuentan inventario de los productos). */
    public static function crearItems(Factura $factura, array $lineas): void
    {
        foreach ($lineas as $linea) {
            ProductoXFactura::create($linea + ['factura_id' => $factura->id]);
        }
    }

    public static function crearMetodos(Factura $factura, array $metodos): void
    {
        foreach ($metodos as $metodo) {
            MetodoPago::create($metodo + ['factura_id' => $factura->id]);
        }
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
