<?php

namespace App\Http\Controllers;

use App\Exceptions\FacturaYaCobrada;
use App\Exceptions\OperacionRechazada;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\Inventario;
use App\Models\Producto;
use App\Support\AccesoFacturas;
use App\Support\AccesoMesas;
use App\Support\Caja\Arqueo;
use App\Support\Caja\MetodosPago;
use App\Support\Caja\TurnoCaja;
use App\Support\Catalogo\ValidacionProducto;
use App\Support\Consecutivos;
use App\Support\Descuentos\PreciosPromocionales;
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
use Illuminate\Support\Str;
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
    /** Precargas pendientes por sesión (cada una ligada a una pestaña por su token). */
    public const SESION_PRECARGAS = 'caja_precargas';

    public function index(Request $request)
    {
        $activeCaja = TurnoCaja::actual();
        [$cajaPreload, $avisoPrecarga] = $this->tomarPrecarga($request);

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
            'avisoPrecarga' => $avisoPrecarga,
            'activeCaja' => $activeCaja,
            'arqueo' => $arqueo,
            'productosVendidos' => $productosVendidos,
            'catalogo' => $activeCaja ? $this->catalogoVendible() : [],
            'pedidosPorCobrar' => $activeCaja ? $this->pedidosPorCobrar() : collect(),
        ]);
    }

    /**
     * Prepara una venta directa en Caja POS desde otra pantalla (POST
     * /alquiler/caja/preload, nombre "alquiler.caja.preload" por compatibilidad).
     *
     * - Solo guarda producto y cantidad (nunca precios: los fija el servidor al
     *   vender) bajo un token propio; Caja lo recibe en la URL y lo consume una
     *   vez. Dos pestañas nunca comparten ni pisan su precarga.
     * - Si la mesa ya tiene un pedido pendiente, no se crea otra venta: se indica
     *   cobrar ESE pedido (con su factura explícita) desde la pantalla de cobro.
     */
    public function precargar(Request $request)
    {
        $datos = $request->validate([
            'mesa_id' => 'nullable|integer|exists:mesas,id',
            'products' => 'nullable|array|max:'.PedidoPos::MAX_LINEAS,
            'products.*.id' => 'required|integer|min:1',
            'products.*.qty' => 'required|integer|min:1|max:'.PedidoPos::MAX_CANTIDAD,
        ]);
        $mesa = null;
        if (! empty($datos['mesa_id'])) {
            $mesa = Mesa::find($datos['mesa_id']);
            if (! $mesa) {
                return response()->json(['success' => false, 'message' => 'Mesa no encontrada'], 404);
            }
            if ($denegado = AccesoMesas::verificar($request, $mesa)) {
                return $denegado;
            }
            if ($mesa->archivado_at !== null) {
                throw OperacionRechazada::conflicto("La mesa {$mesa->nombre} está archivada y no admite pedidos nuevos.");
            }
            if ($pendiente = PedidoPos::pendienteDeMesa($mesa, false)) {
                return response()->json([
                    'success' => false,
                    'codigo' => 'mesa_con_pedido',
                    'message' => "La mesa {$mesa->nombre} ya tiene un pedido pendiente (orden #{$pendiente->numero_orden}). "
                        .'Agrega los productos a ese pedido o cóbralo desde su pantalla de cobro; no se creó otra venta.',
                    'cobro_url' => route('admin.checkout', ['id' => $mesa->id]),
                ], 409);
            }
        }

        $items = [];
        foreach ($datos['products'] ?? [] as $producto) {
            $id = (int) $producto['id'];
            if (isset($items[$id])) {
                throw ValidationException::withMessages(['products' => 'Producto repetido en la precarga: agrúpalo en una sola línea.']);
            }
            $items[$id] = ['producto_id' => $id, 'cantidad' => (int) $producto['qty']];
        }

        $token = Str::random(40);
        $precargas = $this->precargasDeSesion($request);
        $precargas[$token] = ['mesa_id' => $mesa?->id, 'items' => array_values($items), 'creada' => now()->timestamp];
        // Solo las más recientes: una precarga abandonada no se acumula en la sesión
        $request->session()->put(self::SESION_PRECARGAS, array_slice($precargas, -10, null, true));

        return response()->json(['success' => true, 'redirect' => route('admin.caja', ['precarga' => $token])]);
    }

    /**
     * Consume la precarga indicada en la URL (si existe y es de esta sesión).
     *
     * @return array{0: array|null, 1: string|null}
     */
    private function tomarPrecarga(Request $request): array
    {
        $request->session()->forget('caja_preload'); // formato anterior (compartido entre pestañas)
        $token = (string) $request->query('precarga', '');
        if ($token === '') {
            return [null, null];
        }

        $precargas = $this->precargasDeSesion($request);
        $precarga = preg_match('/^[A-Za-z0-9]{40}$/', $token) ? ($precargas[$token] ?? null) : null;
        unset($precargas[$token]);
        $request->session()->put(self::SESION_PRECARGAS, $precargas);

        if (! is_array($precarga) || (time() - (int) ($precarga['creada'] ?? 0)) > 3600) {
            return [null, 'La precarga de productos ya se usó o expiró. Agrega los productos de nuevo.'];
        }

        $mesa = ! empty($precarga['mesa_id']) ? Mesa::find($precarga['mesa_id']) : null;
        if ($mesa && AccesoMesas::verificar($request, $mesa) !== null) {
            return [null, 'No tienes acceso a la mesa de la precarga.'];
        }

        return [[
            'mesa_id' => $mesa?->id,
            'mesa_nombre' => $mesa?->nombre,
            'items' => array_values(array_map(fn ($item) => [
                'producto_id' => (int) $item['producto_id'],
                'cantidad' => (int) $item['cantidad'],
            ], (array) ($precarga['items'] ?? []))),
        ], null];
    }

    private function precargasDeSesion(Request $request): array
    {
        $precargas = $request->session()->get(self::SESION_PRECARGAS, []);

        return is_array($precargas) ? $precargas : [];
    }

    /**
     * Productos vendibles en Caja POS: solo activos y con precio válido. El precio
     * es informativo (el servidor lo vuelve a leer al vender) y "disponible" es
     * la cantidad que alcanza el inventario actual (null = sin control).
     */
    private function catalogoVendible(): array
    {
        $productos = Producto::activos()->orderBy('nombre')->get(['id', 'nombre', 'precio', 'categoria']);
        // Precio comercial de hoy para todo el catálogo en una sola resolución (sin N+1)
        $precios = PreciosPromocionales::resolver($productos);

        $disponibles = [];
        $insumos = Inventario::whereIn('producto_id', $productos->pluck('id'))
            ->whereNull('archivado_at')->where('descuento_inventario', '>', 0)
            ->get(['producto_id', 'stock_inicial', 'descuento_inventario']);
        foreach ($insumos as $insumo) {
            $alcanza = intdiv(max(0, (int) $insumo->stock_inicial), (int) $insumo->descuento_inventario);
            $disponibles[$insumo->producto_id] = min($disponibles[$insumo->producto_id] ?? PHP_INT_MAX, $alcanza);
        }

        return $productos
            ->filter(fn (Producto $p) => ValidacionProducto::precioVendible($p->getRawOriginal('precio')))
            ->map(fn (Producto $p) => [
                'id' => $p->id,
                'nombre' => $p->nombre,
                // precio = precio final vigente (con promoción); el servidor lo recalcula al vender
                'precio' => Dinero::aDecimal($precios[$p->id]->finalCentavos()),
                'es_petaco' => $p->esPetaco(),
                'disponible' => $disponibles[$p->id] ?? null,
            ] + ($precios[$p->id]->tienePromocion() ? [
                'precio_original' => Dinero::aDecimal($precios[$p->id]->originalCentavos),
                'porcentaje' => $precios[$p->id]->porcentajeTexto(),
                'promocion' => $precios[$p->id]->promocionNombre,
            ] : []))->values()->all();
    }

    /** Pedidos de mesa pendientes que el usuario puede cobrar (se cobran con su factura explícita). */
    private function pedidosPorCobrar()
    {
        return AccesoFacturas::pedidosDeCocina()
            ->where('tipo', 'pos')
            ->whereNotNull('mesa_id')
            ->with('mesa:id,nombre,es_admin')
            ->orderBy('id')
            ->limit(100)
            ->get(['id', 'numero_orden', 'mesa_id', 'monto_total', 'created_at']);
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
        // Mesa administrativa con contraseña: la API exige el mismo desbloqueo que la web
        if ($mesa && ($denegado = AccesoMesas::verificar($request, $mesa))) {
            return $denegado;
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
        if ($factura && ! empty($invoice['items'])) {
            throw ValidationException::withMessages([
                'items' => 'Para cobrar un pedido existente no se envían ítems: se cobran los registrados en el pedido. Para modificarlo, hazlo desde la mesa.',
            ]);
        }
        $totalEnviado = array_key_exists('total', $invoice) && $invoice['total'] !== null && $invoice['total'] !== ''
            ? Dinero::aCentavos($invoice['total'], 'total') : null;
        // Turno y contenido que el cajero estaba viendo (opcionales en la API; la
        // pantalla de Caja POS siempre los envía): un formulario antiguo nunca
        // registra la venta en otro turno ni cobra un pedido que cambió.
        $turnoEsperado = $this->turnoEsperado($invoice);
        $huellaPedido = $this->huellaPedido($invoice, (bool) $factura);

        $usuario = $request->user();
        // Huella de lo ENVIADO (no del catálogo actual): un reintento idéntico se
        // reconoce aunque después cambie el precio o se archive un producto.
        $huella = [
            $facturaId ? (int) $facturaId : null, $mesa?->id, $pagos, $totalEnviado, $cliente,
            $factura ? [] : $this->itemsEnviados($invoice['items'] ?? null),
            $turnoEsperado, $huellaPedido,
        ];

        // Reintento de una venta ya confirmada (respuesta perdida, doble clic tardío,
        // recarga): se devuelve esa venta antes de validar contra el estado actual.
        if ($previa = Idempotencia::previa('venta_caja', $clave, $huella)) {
            return $this->respuestaVenta($previa, true);
        }

        $lineas = $factura ? [] : $this->lineasDeVenta($invoice['items'] ?? null);
        // Precio unitario que el cajero vio por producto (opcional): si el precio o la
        // promoción cambiaron desde que preparó la venta, se rechaza (precio_cambiado).
        $preciosEsperados = $factura ? [] : $this->preciosEsperados($invoice['items'] ?? null);

        // 3. Operación atómica e idempotente
        $resultado = Idempotencia::ejecutar('venta_caja', $clave, $huella, function () use ($factura, $mesa, $lineas, $pagos, $cliente, $totalEnviado, $usuario, $turnoEsperado, $huellaPedido, $preciosEsperados) {
            $turno = TurnoCaja::paraOperar();
            if ($turnoEsperado !== null && (int) $turno->id !== $turnoEsperado) {
                throw OperacionRechazada::conflicto(
                    "El turno de caja cambió desde que abriste esta pantalla (turno #{$turnoEsperado}; ahora está abierto el turno #{$turno->id}). "
                    .'No se registró la venta: recarga la pantalla y verifica antes de cobrar.'
                )->conCodigo('turno_cambiado');
            }
            $mesaBloqueada = $mesa ? Mesa::whereKey($mesa->id)->lockForUpdate()->firstOrFail() : null;

            if ($factura) {
                $objetivo = Factura::whereKey($factura->id)->lockForUpdate()->firstOrFail();
                if (! AccesoFacturas::puedeCobrar($objetivo)) {
                    throw new FacturaYaCobrada;
                }
                if ($huellaPedido !== null && ! hash_equals(PedidoPos::huella($objetivo), $huellaPedido)) {
                    throw PedidoPos::pedidoCambiado('No se registró el cobro.');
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
                PedidoPos::agregar($objetivo, $mesaBloqueada, $lineas, $preciosEsperados);
            }

            $totalServidor = PedidoPos::totalCentavos($objetivo, $mesaBloqueada);
            if ($totalEnviado !== null && $totalEnviado !== $totalServidor) {
                throw OperacionRechazada::conflicto(
                    'El total enviado ('.Dinero::formato($totalEnviado).') no coincide con el calculado por el servidor ('
                    .Dinero::formato($totalServidor).'): '.($factura ? 'el pedido cambió' : 'cambió el precio de algún producto')
                    .'. No se registró la venta; revisa el nuevo total antes de cobrar.'
                )->conCodigo($factura ? 'pedido_cambiado' : 'precio_cambiado');
            }

            $cobro = CobroPos::cobrar($objetivo, $mesaBloqueada, $turno, $usuario, $this->pagosResueltos($pagos, $totalServidor), 'pagada');

            return [
                'factura_id' => $objetivo->id,
                'numero_orden' => $objetivo->numero_orden,
                'mesa_id' => $objetivo->mesa_id,
                'turno_id' => $turno->id,
                'total' => Dinero::aDecimal($cobro['total']),
                'cambio' => Dinero::aDecimal($cobro['cambio']),
            ];
        });

        $datos = $resultado['datos'];
        if (! $resultado['repetida']) {
            $this->registrarEventoPagada($datos);
            Notificar::pedido($datos['mesa_id'] ?? null, null, 'cobrado');
        }

        return $this->respuestaVenta($datos, $resultado['repetida']);
    }

    private function respuestaVenta(array $datos, bool $repetida)
    {
        return response()->json([
            'message' => $repetida ? 'Venta ya registrada (reintento): no se duplicó.' : 'Venta guardada',
            'repetida' => $repetida,
            'factura_id' => $datos['factura_id'],
            'numero_orden' => $datos['numero_orden'],
            'turno_id' => $datos['turno_id'] ?? null,
            'total' => $datos['total'],
            'cambio' => $datos['cambio'],
            // El recibo se consulta siempre desde la factura confirmada (reimprimible)
            'recibo_url' => route('admin.pos.receipt', ['id' => $datos['factura_id']]),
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
        if ($factura->mesa_id && ($mesa = Mesa::find($factura->mesa_id)) && ($denegado = AccesoMesas::verificar($request, $mesa))) {
            return $denegado;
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

    private function turnoEsperado(array $invoice): ?int
    {
        $valor = $invoice['turno_id'] ?? null;
        if ($valor === null || $valor === '') {
            return null;
        }
        if (! (is_int($valor) || (is_string($valor) && preg_match('/^\d{1,9}$/', $valor))) || (int) $valor < 1) {
            throw ValidationException::withMessages(['turno_id' => 'Turno de caja inválido. Recarga la pantalla de caja.']);
        }

        return (int) $valor;
    }

    private function huellaPedido(array $invoice, bool $cobroDePedido): ?string
    {
        $valor = $invoice['huella_pedido'] ?? null;
        if ($valor === null || $valor === '') {
            return null;
        }
        if (! $cobroDePedido || ! is_string($valor) || ! preg_match('/^[a-f0-9]{64}$/', $valor)) {
            throw ValidationException::withMessages(['huella_pedido' => 'Referencia del pedido inválida. Recarga la pantalla.']);
        }

        return $valor;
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

    /**
     * Forma normalizada de los ítems tal como llegaron (para la huella de
     * idempotencia): no consulta el catálogo ni valida; eso lo hace lineasDeVenta().
     */
    private function itemsEnviados(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }
        $escalar = fn ($valor) => is_scalar($valor) ? (string) $valor : null;

        return array_values(array_map(fn ($item) => is_array($item) ? [
            $escalar($item['producto_id'] ?? null),
            $escalar($item['cantidad'] ?? ($item['cant'] ?? null)),
            array_values(array_map(fn ($c) => is_array($c) ? [$escalar($c['producto_id'] ?? null), $escalar($c['cantidad'] ?? null)] : null,
                is_array($item['componentes'] ?? null) ? $item['componentes'] : [])),
        ] + (isset($item['precio_esperado']) ? [3 => $escalar($item['precio_esperado'])] : []) : null, $items));
    }

    /** Precios unitarios mostrados al cajero [producto_id => centavos] (solo para detectar cambios). */
    private function preciosEsperados(mixed $items): array
    {
        $precios = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && isset($item['precio_esperado']) && $item['precio_esperado'] !== '' && isset($item['producto_id'])) {
                $precios[(string) $item['producto_id']] = $item['precio_esperado'];
            }
        }

        return PedidoPos::preciosEsperados($precios);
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
