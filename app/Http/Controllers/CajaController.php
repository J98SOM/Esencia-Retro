<?php

namespace App\Http\Controllers;

use App\Exceptions\FacturaYaCobrada;
use App\Exceptions\OperacionRechazada;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\User;
use App\Support\AccesoFacturas;
use App\Support\Caja\Arqueo;
use App\Support\Caja\MetodosPago;
use App\Support\Caja\TurnoCaja;
use App\Support\Consecutivos;
use App\Support\Dinero;
use App\Support\EstadoFactura;
use App\Support\Idempotencia;
use App\Support\Notificar;
use App\Support\Ventas\CobroPos;
use App\Support\Ventas\PedidoPos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Caja POS: turno (apertura/cierre/arqueo) y ventas/cobros por API.
 *
 * La autorización se aplica en las rutas (middleware "permiso:caja.operar",
 * "permiso:caja.abrir_cerrar"; ver routes/web.php, routes/api.php y
 * App\Support\Permisos). Las reglas monetarias, de idempotencia, de turno y de
 * inventario están en App\Support\Ventas y App\Support\Caja.
 */
class CajaController extends Controller
{
    public function index(Request $request)
    {
        $cajaPreload = $request->session()->get('caja_preload');
        if ($cajaPreload) {
            $request->session()->forget('caja_preload');
        }

        $activeCaja = TurnoCaja::actual();
        $usuarios = User::orderBy('name')->get();

        // El arqueo del turno (ventas por método de pago y productos vendidos) es
        // información financiera: solo se calcula con "ventas.consultar".
        $arqueo = null;
        $productosVendidos = [];
        if ($activeCaja && Gate::allows('ventas.consultar')) {
            $arqueo = Arqueo::calcular($activeCaja);

            $productosVendidos = DB::table('productosxfactura')
                ->join('facturas', 'productosxfactura.factura_id', '=', 'facturas.id')
                ->leftJoin('productos', 'productosxfactura.producto_id', '=', 'productos.id')
                ->where('facturas.apertura_caja_id', $activeCaja->id)
                ->where('facturas.tipo', 'pos')
                ->whereIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA)
                ->select(
                    'productosxfactura.producto_id',
                    DB::raw('COALESCE(productos.nombre, productosxfactura.descripcion) as producto_nombre'),
                    DB::raw('SUM(productosxfactura.cantidad) as cantidad_total'),
                    DB::raw('SUM(productosxfactura.cantidad * productosxfactura.precio_unitario) as total_valor')
                )
                ->groupBy('productosxfactura.producto_id', 'producto_nombre')
                ->orderByDesc('cantidad_total')
                ->get();
        }

        return view('alquiler.caja', [
            'nextInvoiceNo' => Consecutivos::vistaPrevia('pos'),
            'cajaPreload' => $cajaPreload,
            'activeCaja' => $activeCaja,
            'usuarios' => $usuarios,
            'arqueo' => $arqueo,
            'productosVendidos' => $productosVendidos,
        ]);
    }

    /** Abrir la caja (solo administración; nunca dos cajas abiertas). */
    public function apertura(Request $request)
    {
        $request->validate([
            'trabajador' => 'required|string|max:255',
            'monto_inicial' => 'required',
            'notas' => 'nullable|string|max:2000',
        ]);

        try {
            TurnoCaja::abrir($request->user(), $request->input('trabajador'), $request->input('monto_inicial'), $request->input('notas'));
        } catch (OperacionRechazada $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        return redirect()->back()->with('success', 'Caja abierta correctamente.');
    }

    /** Cerrar la caja congelando el arqueo (espera a las ventas en curso). */
    public function cierre(Request $request)
    {
        $request->validate([
            'turno_id' => 'required|integer|min:1',
            'monto_final' => 'required',
            'notas' => 'nullable|string|max:2000',
        ], [
            'turno_id.required' => 'No se identificó el turno a cerrar. Recarga la pantalla de caja.',
        ]);

        try {
            $cierre = TurnoCaja::cerrar($request->user(), $request->input('monto_final'), $request->input('notas'), (int) $request->input('turno_id'));
        } catch (OperacionRechazada $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }

        $mensaje = 'Caja cerrada correctamente. Efectivo esperado: '.Dinero::formato($cierre['arqueo']['efectivo_esperado'])
            .'; diferencia: '.Dinero::formato($cierre['arqueo']['diferencia']).'.';

        return redirect()->back()->with('success', $mensaje);
    }

    /**
     * Registrar una venta POS o cobrar un pedido pendiente (API).
     *
     * - Con factura_id: cobra ESA factura POS pendiente con sus ítems y precios
     *   registrados (no se reemplazan ítems ni se vuelve a tocar el inventario).
     * - Sin factura_id: venta directa nueva (con o sin mesa) con precios del
     *   servidor. Si la mesa indicada ya tiene un pedido pendiente, se exige
     *   factura_id para no cobrar por accidente otro pedido.
     * - Siempre con clave de idempotencia (cabecera Idempotency-Key o campo
     *   invoice.idempotency_key).
     */
    public function store(Request $request)
    {
        $invoice = $this->leerInvoice($request);
        if ($invoice === []) {
            return response()->json(['message' => 'Invoice payload missing'], 422);
        }

        // 1. Autorización y estado (antes de validar el resto del formato)
        $tipo = $invoice['tipo'] ?? 'pos';
        $facturaId = $invoice['factura_id'] ?? null;
        $mesaId = $invoice['mesa_id'] ?? null;
        if ($tipo !== 'pos') {
            return $this->sinPermiso();
        }

        $factura = $facturaId ? Factura::find($facturaId) : null;
        if ($facturaId && ! $factura) {
            return response()->json(['message' => 'Factura no encontrada'], 404);
        }
        $mesa = null;
        if ($mesaId || $factura?->mesa_id) {
            $mesa = Mesa::find($mesaId ?: $factura->mesa_id);
            if (! $mesa) {
                return response()->json(['message' => 'Mesa no encontrada'], 404);
            }
        }
        if (($factura && ($factura->tipo !== 'pos' || ! AccesoFacturas::esVisible($factura)))
            || ($mesa && $mesa->es_admin && ! Gate::allows('mesas.administrativas'))) {
            return $this->sinPermiso();
        }
        if ($factura && $mesaId && (int) $factura->mesa_id !== (int) $mesaId) {
            return response()->json(['message' => 'La factura indicada no pertenece a la mesa indicada.'], 409);
        }
        if ($factura && ! AccesoFacturas::puedeCobrar($factura) && ! $request->hasHeader('Idempotency-Key') && empty($invoice['idempotency_key'])) {
            return AccesoFacturas::respuestaYaCobrada($request);
        }

        // 2. Formato de la operación
        $clave = Idempotencia::claveDe($request, $invoice);
        $pagos = $this->pagos($invoice);
        $cliente = $this->datosCliente($invoice);
        $lineas = [];
        if ($factura) {
            if (! empty($invoice['items'])) {
                throw ValidationException::withMessages([
                    'items' => 'Para cobrar un pedido existente no se envían ítems: se cobran los registrados en el pedido. Para modificarlo, hazlo desde la mesa.',
                ]);
            }
        } else {
            $lineas = $this->lineasDeVenta($invoice['items'] ?? null);
        }
        $totalEnviado = array_key_exists('total', $invoice) && $invoice['total'] !== null && $invoice['total'] !== ''
            ? Dinero::aCentavos($invoice['total'], 'total') : null;

        $usuario = $request->user();
        $huella = [
            $facturaId ? (int) $facturaId : null, $mesa?->id, $pagos, $totalEnviado, $cliente,
            array_map(fn ($l) => [$l['producto']->id, $l['cantidad'], $l['componentes']], $lineas),
        ];

        // 3. Operación atómica e idempotente
        $resultado = Idempotencia::ejecutar('venta_caja', $clave, $huella, function () use ($factura, $mesa, $lineas, $pagos, $cliente, $totalEnviado, $usuario) {
            $turno = TurnoCaja::paraOperar();
            $mesaBloqueada = $mesa ? Mesa::whereKey($mesa->id)->lockForUpdate()->firstOrFail() : null;

            if ($factura) {
                $objetivo = Factura::whereKey($factura->id)->lockForUpdate()->firstOrFail();
                if (! AccesoFacturas::puedeCobrar($objetivo)) {
                    throw new FacturaYaCobrada;
                }
                if ($cliente !== []) {
                    $objetivo->forceFill($cliente);
                }
            } else {
                if ($mesaBloqueada && ($pendiente = PedidoPos::pendienteDeMesa($mesaBloqueada))) {
                    throw OperacionRechazada::conflicto(
                        "La mesa tiene un pedido pendiente (orden #{$pendiente->numero_orden}). Indica su factura_id para cobrarlo."
                    );
                }
                $objetivo = PedidoPos::abrir($mesaBloqueada, $usuario, $cliente + ['persona' => 'Caja']);
                PedidoPos::agregar($objetivo, $mesaBloqueada, $lineas);
            }

            $totalServidor = PedidoPos::totalCentavos($objetivo, $mesaBloqueada);
            if ($totalEnviado !== null && $totalEnviado !== $totalServidor) {
                throw OperacionRechazada::conflicto(
                    'El total enviado ('.Dinero::formato($totalEnviado).') no coincide con el calculado por el servidor ('
                    .Dinero::formato($totalServidor).').'
                );
            }

            $cobro = CobroPos::cobrar($objetivo, $mesaBloqueada, $turno, $usuario, $this->pagosResueltos($pagos, $totalServidor), 'pagada');

            return [
                'factura_id' => $objetivo->id,
                'numero_orden' => $objetivo->numero_orden,
                'mesa_id' => $objetivo->mesa_id,
                'total' => Dinero::aDecimal($cobro['total']),
                'cambio' => Dinero::aDecimal($cobro['cambio']),
            ];
        });

        $datos = $resultado['datos'];
        if (! $resultado['repetida']) {
            $this->registrarEventoPagada($datos);
            Notificar::pedido($datos['mesa_id'] ?? null);
        }

        return response()->json([
            'message' => $resultado['repetida'] ? 'Venta ya registrada (reintento): no se duplicó.' : 'Venta guardada',
            'repetida' => $resultado['repetida'],
            'factura_id' => $datos['factura_id'],
            'numero_orden' => $datos['numero_orden'],
            'total' => $datos['total'],
            'cambio' => $datos['cambio'],
            'redirect' => route('admin.alquiler.list'),
        ]);
    }

    /**
     * Actualizar datos del cliente de una venta POS pendiente.
     *
     * Ya no reemplaza ítems, totales ni métodos de pago: los ítems se modifican
     * desde el pedido de la mesa (con inventario y precios del servidor) y los
     * pagos solo se registran al cobrar.
     */
    public function update(Request $request, $id = null)
    {
        $invoice = $this->leerInvoice($request, true);
        if ((empty($invoice) || empty($invoice['factura_id'])) && $id) {
            $invoice['factura_id'] = $id;
        }
        if (empty($invoice) || empty($invoice['factura_id'])) {
            return response()->json(['message' => 'Invoice or factura_id missing'], 422);
        }

        $factura = Factura::find($invoice['factura_id']);
        if (! $factura) {
            return response()->json(['message' => 'Factura no encontrada'], 404);
        }
        if ($factura->tipo !== 'pos' || ! AccesoFacturas::esVisible($factura)) {
            return response()->json(['message' => 'No tienes permisos para modificar esta factura.'], 403);
        }
        if (! AccesoFacturas::puedeCobrar($factura)) {
            return AccesoFacturas::respuestaYaCobrada($request);
        }
        if ($factura->mesa_id && Mesa::whereKey($factura->mesa_id)->where('es_admin', true)->exists() && ! Gate::allows('mesas.administrativas')) {
            return response()->json(['message' => 'No tienes permisos para modificar esta factura.'], 403);
        }

        $noPermitidos = array_values(array_intersect(array_keys($invoice), ['items', 'metodos', 'medio_pago', 'total', 'cambio', 'estatus', 'monto_total']));
        if ($noPermitidos !== []) {
            throw ValidationException::withMessages([
                'invoice' => 'Esta operación solo actualiza los datos del cliente. Los productos se modifican desde la mesa y los pagos se registran al cobrar ('
                    .implode(', ', $noPermitidos).').',
            ]);
        }

        $cliente = $this->datosCliente($invoice);
        DB::transaction(function () use ($factura, $cliente) {
            $bloqueada = Factura::whereKey($factura->id)->lockForUpdate()->firstOrFail();
            if (! AccesoFacturas::puedeCobrar($bloqueada)) {
                throw new FacturaYaCobrada;
            }
            $bloqueada->forceFill($cliente)->save();
        }, 3);

        return response()->json(['message' => 'Venta actualizada', 'factura_id' => $factura->id]);
    }

    // ---------------------------------------------------------------------

    private function leerInvoice(Request $request, bool $aceptarEnvoltura = false): array
    {
        $entrada = $request->input('invoice');
        if (is_array($entrada)) {
            return $entrada;
        }
        if (is_string($entrada) && $entrada !== '') {
            $decodificado = json_decode($entrada, true);

            return is_array($decodificado) ? $decodificado : [];
        }
        if ($request->isJson()) {
            $payload = $request->json()->all();
            if ($aceptarEnvoltura && is_array($payload['invoice'] ?? null)) {
                return $payload['invoice'];
            }

            return is_array($payload) ? $payload : [];
        }

        return [];
    }

    private function sinPermiso()
    {
        return response()->json(['message' => 'No tienes permisos para operar esta factura.'], 403);
    }

    /**
     * Pagos declarados: monto_efectivo/monto_tarjeta/monto_qr, o una lista
     * "metodos" [{metodo, valor}], o un único "medio_pago" (pago exacto por ese
     * método: su valor es el total calculado por el servidor).
     *
     * @return array{efectivo:int, tarjeta:int, qr:int}|array{exacto:string}
     */
    private function pagos(array $invoice): array
    {
        if (isset($invoice['monto_efectivo']) || isset($invoice['monto_tarjeta']) || isset($invoice['monto_qr'])) {
            return CobroPos::pagosDesdeMontos($invoice['monto_efectivo'] ?? 0, $invoice['monto_tarjeta'] ?? 0, $invoice['monto_qr'] ?? 0);
        }

        if (! empty($invoice['metodos'])) {
            if (! is_array($invoice['metodos']) || count($invoice['metodos']) > 10) {
                throw ValidationException::withMessages(['metodos' => 'Métodos de pago inválidos.']);
            }
            $pagos = [MetodosPago::EFECTIVO => 0, MetodosPago::TARJETA => 0, MetodosPago::QR => 0];
            foreach ($invoice['metodos'] as $metodo) {
                $nombre = strtolower(trim((string) ($metodo['metodo'] ?? '')));
                if (! in_array($nombre, MetodosPago::POS, true)) {
                    throw ValidationException::withMessages(['metodos' => 'Método de pago no admitido: usa efectivo, tarjeta o qr.']);
                }
                $pagos[$nombre] += Dinero::aCentavos($metodo['valor'] ?? null, "valor en {$nombre}");
            }

            return $pagos;
        }

        $unico = strtolower(trim((string) ($invoice['medio_pago'] ?? '')));
        if (in_array($unico, MetodosPago::POS, true)) {
            return ['exacto' => $unico];
        }

        throw ValidationException::withMessages(['metodos' => 'Indica el pago: efectivo, tarjeta o qr (con sus montos) o un medio_pago único.']);
    }

    /** Resuelve el pago exacto por un único medio contra el total del servidor. */
    private function pagosResueltos(array $pagos, int $totalServidor): array
    {
        if (! isset($pagos['exacto'])) {
            return $pagos;
        }
        $resuelto = [MetodosPago::EFECTIVO => 0, MetodosPago::TARJETA => 0, MetodosPago::QR => 0];
        $resuelto[$pagos['exacto']] = $totalServidor;

        return $resuelto;
    }

    private function datosCliente(array $invoice): array
    {
        $validos = Validator::make($invoice, [
            'cliente' => 'nullable|array',
            'cliente.nombre' => 'nullable|string|max:255',
            'cliente.nit' => 'nullable|string|max:255',
            'cliente.direccion' => 'nullable|string|max:255',
            'cliente.telefono' => 'nullable|string|max:255',
            'cliente.ciudad' => 'nullable|string|max:255',
            'orden_compra' => 'nullable|string|max:255',
            'observaciones' => 'nullable|string|max:2000',
        ])->validate();

        return array_filter([
            'persona' => $validos['cliente']['nombre'] ?? null,
            'nit' => $validos['cliente']['nit'] ?? null,
            'direccion' => $validos['cliente']['direccion'] ?? null,
            'telefono' => $validos['cliente']['telefono'] ?? null,
            'ciudad' => $validos['cliente']['ciudad'] ?? null,
            'orden_compra' => $validos['orden_compra'] ?? null,
            'observaciones' => $validos['observaciones'] ?? null,
        ], fn ($valor) => $valor !== null && $valor !== '');
    }

    /** Ítems de una venta directa: producto existente y cantidad entera; el precio lo pone el servidor. */
    private function lineasDeVenta(mixed $items): array
    {
        if (! is_array($items) || $items === []) {
            throw ValidationException::withMessages(['items' => 'La venta necesita al menos un producto.']);
        }

        $cantidades = [];
        $componentes = [];
        foreach ($items as $item) {
            $productoId = is_array($item) ? ($item['producto_id'] ?? null) : null;
            if ($productoId === null || $productoId === '') {
                throw ValidationException::withMessages(['items' => 'Cada ítem de Caja POS debe ser un producto registrado (los conceptos libres solo existen en alquileres).']);
            }
            $clave = (string) $productoId;
            if (array_key_exists($clave, $cantidades)) {
                throw ValidationException::withMessages(['items' => 'Producto repetido en la venta: agrúpalo en una sola línea.']);
            }
            $cantidad = $item['cantidad'] ?? ($item['cant'] ?? null);
            $cantidades[$clave] = is_string($cantidad) || is_int($cantidad) ? $cantidad : 'x';
            if (! empty($item['componentes'])) {
                $componentes[$clave] = $item['componentes'];
            }
        }

        return PedidoPos::validarLineas($cantidades, $componentes);
    }

    /** Notifica una venta ya confirmada; un fallo aquí nunca invalida la venta. */
    private function registrarEventoPagada(array $datos): void
    {
        Notificar::evento('factura.pagada', [
            'entity_type' => 'factura',
            'entity_id' => $datos['factura_id'],
            'mesa_id' => $datos['mesa_id'] ?? null,
            'tipo' => 'pos',
            'estatus' => 'pagada',
            'numero_orden' => $datos['numero_orden'] ?? null,
            'source' => 'caja',
        ]);
    }
}
