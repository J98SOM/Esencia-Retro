<?php

namespace App\Http\Controllers;

use App\Exceptions\OperacionRechazada;
use App\Models\Factura;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\Alquiler\CuentaAlquiler;
use App\Support\Alquiler\DocumentoAlquiler;
use App\Support\Alquiler\EdicionAlquiler;
use App\Support\Alquiler\FacturaAlquiler;
use App\Support\Alquiler\PagosAlquiler;
use App\Support\Consecutivos;
use App\Support\Dinero;
use App\Support\Idempotencia;
use App\Support\Notificar;
use App\Support\Roles;
use App\Support\Ventas\EliminarFactura;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Facturas de alquiler (eventos), separadas del POS.
 *
 * - Todas las consultas se restringen a facturas tipo "evento" (alquiler()):
 *   un id de factura POS responde 404 en cualquier ruta de alquileres.
 * - Total calculado en el servidor; consecutivo propio.
 * - Estado derivado de los pagos registrados (CuentaAlquiler); anticipos y
 *   abonos con registro individual e idempotencia (PagosAlquiler).
 * - Edición por línea con identificadores persistentes (EdicionAlquiler) y
 *   control de revisión: un formulario desactualizado se rechaza (409).
 * - Documento (pantalla de impresión y PDF) generado con los datos guardados
 *   (DocumentoAlquiler), sin Vite ni recursos externos.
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

    /** Factura de alquiler por id (404 si no existe o no es tipo evento). */
    private function alquiler(mixed $id, bool $bloquear = false): Factura
    {
        if (! is_numeric($id) || (int) $id != $id) {
            abort(404);
        }
        $consulta = Factura::where('tipo', 'evento')->whereKey((int) $id);

        return ($bloquear ? $consulta->lockForUpdate() : $consulta)->firstOr(fn () => abort(404, 'Alquiler no encontrado.'));
    }

    private function datosCliente(array $invoice, ?Factura $actual = null): array
    {
        $texto = fn ($valor, $anterior, int $max = 255) => $valor === null ? $anterior : mb_substr(trim((string) $valor), 0, $max);
        $cliente = is_array($invoice['cliente'] ?? null) ? $invoice['cliente'] : [];

        return [
            'fecha' => FacturaAlquiler::fecha($invoice['fecha'] ?? null, $actual?->fecha),
            'persona' => $texto($cliente['nombre'] ?? null, $actual?->persona),
            'nit' => $texto($cliente['nit'] ?? null, $actual?->nit),
            'direccion' => $texto($cliente['direccion'] ?? null, $actual?->direccion),
            'telefono' => $texto($cliente['telefono'] ?? null, $actual?->telefono),
            'ciudad' => $texto($cliente['ciudad'] ?? null, $actual?->ciudad),
            'orden_compra' => $texto($invoice['orden_compra'] ?? null, $actual?->orden_compra),
            'observaciones' => $texto($invoice['observaciones'] ?? null, $actual?->observaciones, 5000),
        ];
    }

    /** Pagos del anticipo enviados con la factura nueva (pagos[] o anticipo{}). */
    private function anticipoDe(array $invoice): ?array
    {
        if (! empty($invoice['pagos'])) {
            return PagosAlquiler::partes($invoice['pagos']);
        }
        $anticipo = $invoice['anticipo'] ?? null;
        if (is_array($anticipo) && isset($anticipo['valor']) && $anticipo['valor'] !== '' && (string) $anticipo['valor'] !== '0') {
            return PagosAlquiler::partes([$anticipo]);
        }

        return null;
    }

    // ---- Formulario -------------------------------------------------------

    /** Formulario de alquiler: nuevo, o edición/consulta de uno guardado. */
    public function formulario(Request $request, $id = null)
    {
        $id ??= $request->query('factura_id');
        $factura = $id !== null && $id !== '' ? $this->alquiler($id) : null;
        $factura?->load(['productos.producto', 'metodosPago', 'pagosAlquiler.usuario']);

        $items = [];
        foreach ($factura?->productos ?? [] as $it) {
            $items[] = [
                'id' => $it->id,
                'desc' => $it->descripcion ?? ($it->producto?->nombre ?? ''),
                'cant' => $it->cantidad,
                'precio' => $it->precio_unitario,
                'producto_id' => $it->producto_id,
                'producto_nombre' => $it->producto?->nombre,
            ];
        }

        return view('admin_alquiler.index', [
            'nextInvoiceNo' => Consecutivos::vistaPrevia('evento'), // vista previa; el número real se asigna al guardar
            'factura' => $factura,
            'items' => $items,
            'cuenta' => $factura ? CuentaAlquiler::para($factura) : null,
            'metodosPago' => PagosAlquiler::METODOS,
            'products' => Producto::activos()->select('id', 'nombre', 'precio')->get(),
            'idempotencyKey' => 'alq-'.\Illuminate\Support\Str::uuid(),
        ]);
    }

    // ---- Crear -------------------------------------------------------------

    /**
     * Crea un alquiler (pendiente) con anticipo opcional. Con clave de
     * idempotencia (el formulario siempre la envía; obligatoria si hay
     * anticipo), un doble clic o reintento no crea dos facturas ni dos pagos.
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

        FacturaAlquiler::validarEstatus($invoice['estatus'] ?? null);
        FacturaAlquiler::rechazarMetodosConValor($invoice);
        $items = FacturaAlquiler::lineas($invoice['items'] ?? []);
        FacturaAlquiler::verificarTotal($invoice['total'] ?? null, $items['total']);
        $datosCliente = $this->datosCliente($invoice);
        $anticipo = $this->anticipoDe($invoice);
        $usuarioId = $request->user()?->id;

        $clave = $request->header('Idempotency-Key') ?? $request->input('idempotency_key') ?? ($invoice['idempotency_key'] ?? null);
        if ($anticipo !== null || $clave !== null) {
            $clave = Idempotencia::claveDe($request, $invoice);
        }

        $crear = function () use ($datosCliente, $items, $anticipo, $usuarioId) {
            $factura = Factura::create($datosCliente + [
                'tipo' => 'evento',
                'numero_orden' => Consecutivos::siguiente('evento'),
                'mesa_id' => null,
                'estatus' => 'pendiente',
                'monto_total' => Dinero::aDecimal($items['total']),
                'cambio' => 0,
                'creado_por' => $usuarioId,
                'revision' => 0,
            ]);
            FacturaAlquiler::crearItems($factura, $items['lineas']);
            $cuenta = $anticipo !== null
                ? PagosAlquiler::aplicar(Factura::whereKey($factura->id)->lockForUpdate()->first(), $anticipo, $usuarioId)
                : CuentaAlquiler::sincronizar($factura);
            $factura->refresh();

            return [
                'message' => 'Factura creada',
                'factura_id' => $factura->id,
                'numero_orden' => $factura->numero_orden,
                'total' => $factura->monto_total,
                'revision' => (int) $factura->revision,
                'cuenta' => $cuenta->resumen(),
                'redirect' => route('admin.alquiler.edit', $factura->id),
            ];
        };

        if ($clave !== null) {
            $resultado = Idempotencia::ejecutar('alquiler.crear', $clave, [$datosCliente, $items, $anticipo], $crear);
            $datos = $resultado['datos'] + ['repetida' => $resultado['repetida']];
        } else {
            $datos = DB::transaction($crear, 3) + ['repetida' => false];
        }

        if (! $datos['repetida']) {
            Notificar::evento('factura.creada', [
                'entity_type' => 'factura',
                'entity_id' => $datos['factura_id'],
                'mesa_id' => null,
                'tipo' => 'evento',
                'estatus' => $datos['cuenta']['estado'] === CuentaAlquiler::PAGADO ? 'pagada' : 'pendiente',
                'numero_orden' => $datos['numero_orden'],
                'source' => 'alquiler',
            ]);
        }

        return response()->json($datos, $datos['repetida'] ? 200 : 201);
    }

    // ---- Editar ------------------------------------------------------------

    /**
     * Actualiza un alquiler: datos del cliente siempre; ítems por línea
     * (EdicionAlquiler). Exige la revisión que el formulario estaba viendo.
     * Nunca toca los pagos registrados.
     */
    public function update(Request $request, $id = null)
    {
        if ($request->user()?->rol?->name === Roles::COCINA) {
            abort(403, 'Acción no autorizada.');
        }

        $invoice = $this->invoiceDe($request);
        if ($id !== null && ! empty($invoice['factura_id']) && (string) $invoice['factura_id'] !== (string) $id) {
            throw ValidationException::withMessages(['factura_id' => 'El identificador del cuerpo no coincide con el de la dirección.']);
        }
        $facturaId = $id ?? ($invoice['factura_id'] ?? null);
        if (empty($facturaId)) {
            return response()->json(['message' => 'Invoice or factura_id missing'], 422);
        }
        $this->alquiler($facturaId); // 404 si no es un alquiler

        FacturaAlquiler::validarEstatus($invoice['estatus'] ?? null);
        FacturaAlquiler::rechazarMetodosConValor($invoice);
        if (! empty($invoice['pagos']) || ! empty($invoice['anticipo'])) {
            throw ValidationException::withMessages(['pagos' => 'Los abonos se registran desde el panel de pagos del alquiler, no al editar la factura.']);
        }
        $revision = $invoice['revision'] ?? $request->input('revision');
        if ($revision === null || $revision === '' || ! is_numeric($revision) || (int) $revision != $revision) {
            throw ValidationException::withMessages(['revision' => 'Falta la revisión del formulario. Recarga la página antes de editar.']);
        }

        $conItems = array_key_exists('items', $invoice);
        // Productos archivados: solo se conservan los que ya estaban en esta factura
        $yaIncluidos = ProductoXFactura::where('factura_id', $facturaId)->whereNotNull('producto_id')->pluck('producto_id')->all();
        $items = $conItems ? FacturaAlquiler::lineas($invoice['items'], $yaIncluidos) : null;

        $datos = DB::transaction(function () use ($invoice, $items, $facturaId, $revision) {
            $factura = $this->alquiler($facturaId, true);

            if ((int) $factura->revision !== (int) $revision) {
                throw OperacionRechazada::conflicto('Otro usuario modificó este alquiler (o registró un pago) mientras lo editabas. '
                    .'No se guardó ningún cambio: recarga la página para ver la versión actual.');
            }

            $cuenta = CuentaAlquiler::para($factura);
            $resumenEdicion = null;
            if ($items) {
                FacturaAlquiler::verificarTotal($invoice['total'] ?? null, $items['total']);
                $resumenEdicion = EdicionAlquiler::aplicar($factura, $items['lineas'], $cuenta);
            }

            // Total desde las líneas guardadas (nunca desde el cliente)
            $total = 0;
            foreach (ProductoXFactura::where('factura_id', $factura->id)->get(['cantidad', 'precio_unitario']) as $linea) {
                $total += Dinero::subtotalLinea($linea->precio_unitario, $linea->cantidad);
            }

            $factura->update($this->datosCliente($invoice, $factura) + [
                'monto_total' => Dinero::aDecimal($total),
                'revision' => (int) $factura->revision + 1,
            ]);
            $cuenta = CuentaAlquiler::sincronizar($factura);

            return ['factura' => $factura->fresh(), 'cuenta' => $cuenta, 'edicion' => $resumenEdicion];
        }, 3);

        $factura = $datos['factura'];
        Notificar::evento('factura.actualizada', [
            'entity_type' => 'factura',
            'entity_id' => $factura->id,
            'mesa_id' => null,
            'tipo' => 'evento',
            'estatus' => $factura->estatus,
            'numero_orden' => $factura->numero_orden,
            'source' => 'alquiler',
        ]);

        return response()->json([
            'message' => 'Factura actualizada',
            'factura_id' => $factura->id,
            'revision' => (int) $factura->revision,
            'total' => $factura->monto_total,
            'cuenta' => $datos['cuenta']->resumen(),
            'lineas' => $datos['edicion'],
            'redirect' => route('admin.alquiler.edit', $factura->id),
        ]);
    }

    // ---- Pagos -------------------------------------------------------------

    /** Registra un anticipo o abono (una o varias partes, una por método). */
    public function registrarPago(Request $request, $id)
    {
        $this->alquiler($id);
        $entrada = $request->input('pagos');
        if ($entrada === null && $request->filled('valor')) {
            $entrada = [['metodo' => $request->input('metodo'), 'valor' => $request->input('valor'), 'referencia' => $request->input('referencia')]];
        }
        $partes = PagosAlquiler::partes($entrada, $request->input('referencia'));
        $clave = Idempotencia::claveDe($request);
        $usuarioId = $request->user()?->id;

        $resultado = Idempotencia::ejecutar('alquiler.pago', $clave, [(int) $id, $partes], function () use ($id, $partes, $usuarioId) {
            $factura = $this->alquiler($id, true);
            $cuenta = PagosAlquiler::aplicar($factura, $partes, $usuarioId);

            return [
                'message' => 'Pago registrado',
                'factura_id' => $factura->id,
                'revision' => (int) $factura->fresh()->revision,
                'cuenta' => $cuenta->resumen(),
            ];
        });

        $datos = $resultado['datos'];
        if ($resultado['repetida']) {
            $datos['message'] = 'Este pago ya se había registrado; no se duplicó.';
        }

        return response()->json($datos + ['repetida' => $resultado['repetida']], $resultado['repetida'] ? 200 : 201);
    }

    // ---- Consulta y documentos ----------------------------------------------

    /** Listado JSON paginado de alquileres (API). */
    public function index()
    {
        $facturas = Factura::where('tipo', 'evento')->with(['productos', 'metodosPago'])->orderBy('fecha', 'desc')->paginate(20);

        return response()->json($facturas);
    }

    /** Eliminación por API: solo facturas de alquiler; ítems uno a uno para devolver inventario. */
    public function destroy($id)
    {
        $deleted = EliminarFactura::ejecutar($id, 'evento');

        return response()->json(['deleted' => $deleted], $deleted ? 200 : 404);
    }

    /** Detalle JSON de un alquiler (API): datos, ítems, pagos y estado. */
    public function show($id)
    {
        $factura = $this->alquiler($id);
        $factura->load(['productos', 'metodosPago', 'pagosAlquiler']);

        return response()->json($factura->toArray() + ['cuenta' => CuentaAlquiler::para($factura)->resumen()]);
    }

    /** Factura guardada lista para imprimir (mismo contenido que el PDF). */
    public function imprimir(Request $request, $id)
    {
        return view('alquiler.print', ['doc' => DocumentoAlquiler::datos($this->alquiler($id)), 'modo' => 'html', 'autoimprimir' => $request->boolean('autoprint')]);
    }

    /** PDF de la factura guardada (DomPDF, estilos en línea y logo embebido). */
    public function pdf($id)
    {
        $doc = DocumentoAlquiler::datos($this->alquiler($id));
        $pdf = Pdf::loadView('alquiler.print', ['doc' => $doc, 'modo' => 'pdf', 'autoimprimir' => false]);
        $pdf->setPaper('A4', 'portrait');

        return $pdf->download('alquiler-'.preg_replace('/[^A-Za-z0-9_-]/', '', (string) $doc['numero']).'.pdf');
    }
}
