<?php

namespace App\Http\Controllers;

use App\Models\Factura;
use App\Models\MetodoPago;
use App\Models\ProductoXFactura;
use App\Support\Alquiler\FacturaAlquiler;
use App\Support\Consecutivos;
use App\Support\EstadoFactura;
use App\Support\Notificar;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Facturas de alquiler (eventos). Reglas en App\Support\Alquiler\FacturaAlquiler:
 * siempre tipo "evento" con su consecutivo, total calculado en el servidor,
 * estatus explícito y transacción única (ítems, inventario y pagos).
 */
class AlquilerController extends Controller
{
    /** Extrae el objeto invoice (cadena JSON, arreglo o cuerpo JSON). */
    private function invoiceDe(Request $request): array
    {
        $entrada = $request->input('invoice');
        if (is_array($entrada)) {
            return $entrada;
        }
        if (is_string($entrada) && $entrada !== '') {
            $decodificado = json_decode($entrada, true);
            if (is_array($decodificado)) {
                return is_array($decodificado['invoice'] ?? null) ? $decodificado['invoice'] : $decodificado;
            }

            return [];
        }
        if ($request->isJson()) {
            $cuerpo = $request->json()->all();

            return is_array($cuerpo['invoice'] ?? null) ? $cuerpo['invoice'] : (is_array($cuerpo) ? $cuerpo : []);
        }

        return [];
    }

    private function datosCliente(array $invoice, ?Factura $actual = null): array
    {
        $texto = fn ($valor, $anterior, int $max = 255) => $valor === null ? $anterior : mb_substr(trim((string) $valor), 0, $max);
        $cliente = is_array($invoice['cliente'] ?? null) ? $invoice['cliente'] : [];

        return [
            'fecha' => $invoice['fecha'] ?? ($actual?->fecha ?? now()->toDateString()),
            'persona' => $texto($cliente['nombre'] ?? null, $actual?->persona),
            'nit' => $texto($cliente['nit'] ?? null, $actual?->nit),
            'direccion' => $texto($cliente['direccion'] ?? null, $actual?->direccion),
            'telefono' => $texto($cliente['telefono'] ?? null, $actual?->telefono),
            'ciudad' => $texto($cliente['ciudad'] ?? null, $actual?->ciudad),
            'orden_compra' => $texto($invoice['orden_compra'] ?? null, $actual?->orden_compra),
            'observaciones' => $texto($invoice['observaciones'] ?? null, $actual?->observaciones, 5000),
        ];
    }

    /**
     * Crea una factura de alquiler. Antes aceptaba cualquier "tipo" (incluso
     * "pos"), guardaba el total enviado por el cliente y el valor del pago en NULL.
     */
    public function store(Request $request)
    {
        $invoice = $this->invoiceDe($request);
        if ($invoice === []) {
            return response()->json(['message' => 'Invoice payload missing'], 422);
        }

        // Con factura_id es una edición, no una factura nueva
        if (! empty($invoice['factura_id'])) {
            return $this->update($request);
        }

        if (isset($invoice['tipo']) && $invoice['tipo'] !== 'evento') {
            throw ValidationException::withMessages(['tipo' => 'Desde alquileres solo se crean facturas de alquiler (evento). Las ventas POS se registran en Caja.']);
        }

        $items = FacturaAlquiler::lineas($invoice['items'] ?? []);
        FacturaAlquiler::verificarTotal($invoice['total'] ?? null, $items['total']);
        $estatus = FacturaAlquiler::estatus($invoice['estatus'] ?? null);
        $metodos = FacturaAlquiler::metodos($invoice, $estatus, $items['total']);
        $usuario = $request->user();

        $factura = DB::transaction(function () use ($invoice, $items, $estatus, $metodos, $usuario) {
            $factura = Factura::create($this->datosCliente($invoice) + [
                'tipo' => 'evento',
                'numero_orden' => Consecutivos::siguiente('evento'),
                'mesa_id' => null,
                'estatus' => $estatus,
                'monto_total' => \App\Support\Dinero::aDecimal($items['total']),
                'cambio' => 0,
                'creado_por' => $usuario?->id,
                'pagada_at' => EstadoFactura::esPagada($estatus) ? now() : null,
                'cobrado_por' => EstadoFactura::esPagada($estatus) ? $usuario?->id : null,
            ]);
            FacturaAlquiler::crearItems($factura, $items['lineas']);
            FacturaAlquiler::crearMetodos($factura, $metodos);

            return $factura;
        }, 3);

        Notificar::evento('factura.creada', [
            'entity_type' => 'factura',
            'entity_id' => $factura->id,
            'mesa_id' => null,
            'tipo' => 'evento',
            'estatus' => $factura->estatus,
            'numero_orden' => $factura->numero_orden,
            'source' => 'alquiler',
        ]);

        return response()->json([
            'message' => 'Factura creada',
            'factura_id' => $factura->id,
            'numero_orden' => $factura->numero_orden,
            'total' => $factura->monto_total,
            'redirect' => route('admin.alquiler.list'),
        ], 201);
    }

    /**
     * Generate and return a PDF for the given factura id.
     */
    public function pdf($id)
    {
        $factura = Factura::with(['productos', 'metodosPago'])->find($id);
        if (! $factura) {
            abort(404);
        }

        $invoice = [
            'no' => $factura->numero_orden,
            'fecha' => $factura->fecha,
            'orden_compra' => $factura->orden_compra,
            'medio_pago' => optional($factura->metodosPago->first())->metodo ?? null,
            'cliente' => [
                'nombre' => $factura->persona,
                'nit' => $factura->nit,
                'direccion' => $factura->direccion,
                'telefono' => $factura->telefono,
                'ciudad' => $factura->ciudad,
            ],
            'items' => [],
            'observaciones' => $factura->observaciones,
            'total' => $factura->monto_total,
            'company' => [
                'name' => 'ESENCIA RETRO',
                'nit' => '1,007,450,540',
                'tel' => '3162218491 - 3209180085',
                'city' => 'Bogotá',
                'email' => 'esenciaretro10@gmail.com',
                'address' => '',
            ],
        ];

        foreach ($factura->productos as $it) {
            $invoice['items'][] = [
                'desc' => $it->descripcion ?? ($it->producto?->nombre ?? ''),
                'cant' => $it->cantidad,
                'precio' => $it->precio_unitario,
            ];
        }

        $pdf = Pdf::loadView('alquiler.print', ['invoice' => $invoice]);
        $pdf->setPaper('A4', 'portrait');

        return $pdf->download('factura-'.$invoice['no'].'.pdf');
    }


    /**
     * Actualiza una factura de alquiler (solo tipo evento). Si se envían ítems,
     * se reemplazan (devolviendo y descontando inventario) y el total se
     * recalcula; si no se envían, se conservan ítems y total.
     */
    public function update(Request $request, $id = null)
    {
        if ($request->user()?->rol?->name === 'cocina') {
            abort(403, 'Acción no autorizada.');
        }

        $invoice = $this->invoiceDe($request);
        if (empty($invoice['factura_id']) && $id) {
            $invoice['factura_id'] = $id;
        }
        if (empty($invoice['factura_id'])) {
            return response()->json(['message' => 'Invoice or factura_id missing'], 422);
        }

        // Solo facturas de alquiler: antes aceptaba cualquier id, incluidos pedidos
        // POS pagados, lo que permitía reescribir ítems, total y estatus de una venta
        // ya cobrada (y de un turno cerrado) desde el formulario de alquiler.
        if (! Factura::where('tipo', 'evento')->whereKey($invoice['factura_id'])->exists()) {
            return response()->json(['message' => 'Factura no encontrada'], 404);
        }

        $conItems = array_key_exists('items', $invoice);
        // Productos archivados: solo se conservan los que ya estaban en esta factura
        $yaIncluidos = \App\Models\ProductoXFactura::where('factura_id', $invoice['factura_id'])->whereNotNull('producto_id')->pluck('producto_id')->all();
        $items = $conItems ? FacturaAlquiler::lineas($invoice['items'], $yaIncluidos) : null;
        $usuario = $request->user();

        $factura = DB::transaction(function () use ($invoice, $items, $usuario) {
            $factura = Factura::where('tipo', 'evento')->whereKey($invoice['factura_id'])->lockForUpdate()->firstOrFail();

            $total = $items ? $items['total'] : \App\Support\Dinero::desdeBaseDeDatos($factura->getRawOriginal('monto_total'));
            if ($items) {
                FacturaAlquiler::verificarTotal($invoice['total'] ?? null, $total);
            }
            $estatus = FacturaAlquiler::estatus($invoice['estatus'] ?? null, EstadoFactura::esPagada($factura->estatus) ? 'pagada' : 'pendiente');
            $pasaAPagada = EstadoFactura::esPagada($estatus) && ! EstadoFactura::esPagada($factura->estatus);

            $factura->update($this->datosCliente($invoice, $factura) + [
                'estatus' => $estatus,
                'monto_total' => \App\Support\Dinero::aDecimal($total),
                'pagada_at' => EstadoFactura::esPagada($estatus) ? ($factura->pagada_at ?? now()) : null,
                'cobrado_por' => $pasaAPagada ? $usuario?->id : (EstadoFactura::esPagada($estatus) ? $factura->cobrado_por : null),
            ]);

            if ($items) {
                // Uno a uno: los observers devuelven el inventario de los ítems anteriores
                foreach (ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get() as $anterior) {
                    $anterior->delete();
                }
                FacturaAlquiler::crearItems($factura, $items['lineas']);
            }

            if (! empty($invoice['metodos']) || ! empty($invoice['medio_pago'])) {
                MetodoPago::where('factura_id', $factura->id)->delete();
                FacturaAlquiler::crearMetodos($factura, FacturaAlquiler::metodos($invoice, $estatus, $total));
            }

            return $factura;
        }, 3);

        Notificar::evento('factura.actualizada', [
            'entity_type' => 'factura',
            'entity_id' => $factura->id,
            'mesa_id' => null,
            'tipo' => 'evento',
            'estatus' => $factura->estatus,
            'numero_orden' => $factura->numero_orden,
            'source' => 'alquiler',
        ]);

        return response()->json(['message' => 'Factura actualizada', 'factura_id' => $factura->id, 'redirect' => route('admin.alquiler.list')]);
    }
}
