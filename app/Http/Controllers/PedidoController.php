<?php

namespace App\Http\Controllers;

use App\Exceptions\OperacionRechazada;
use App\Http\Middleware\AutorizarPermiso;
use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Support\AccesoFacturas;
use App\Support\AccesoMesas;
use App\Support\Caja\TurnoCaja;
use App\Support\Cocina\PedidosCocina;
use App\Support\Descuentos\PrecioComercial;
use App\Support\Descuentos\PreciosPromocionales;
use App\Support\Dinero;
use App\Support\EstadoFactura;
use App\Support\Idempotencia;
use App\Support\Notificar;
use App\Support\Ventas\EdicionPetaco;
use App\Support\Ventas\PedidoPos;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pedidos POS de las mesas: pantalla del pedido, agregar productos y modificar
 * ítems (cantidad, eliminación, bebidas de petacos). El cobro está en
 * CobroMesaController.
 *
 * La vista del pedido es siempre el pedido POS pendiente de la mesa (nunca un
 * alquiler asociado a la mesa ni una factura ya pagada).
 */
class PedidoController extends Controller
{
    /**
     * Mesas libres para el modal «Nueva orden» (se pide al abrir el modal). Mismas reglas que
     * tenía el layout: activas, sin pedidos sin pagar, y las administrativas solo con permiso.
     */
    public function mesasLibres()
    {
        $freeMesas = Mesa::activos()
            ->whereDoesntHave('facturas', fn ($q) => $q->whereNotIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA))
            ->when(! Gate::allows('mesas.administrativas'), fn ($q) => $q->where('es_admin', false))
            ->orderBy('nombre')->get();
        $hasActiveCaja = AperturaCaja::where('estado', 'abierta')->exists();

        return response()->view('layouts.partials.mesas-libres', compact('freeMesas', 'hasActiveCaja'))
            ->header('Cache-Control', 'no-store, private');
    }

    public function show($id)
    {
        if (! TurnoCaja::actual()) {
            return redirect()->route('admin.mesas')->with('error', 'La caja se encuentra cerrada. Debes abrir caja para gestionar pedidos.');
        }
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) {
            return $denegado;
        }

        return view('pedido.index', $this->datosPedido($mesa));
    }

    /**
     * Fase 06: secciones del pedido para la actualización en tiempo real (antes se descargaba
     * la página completa). Mismos permisos y comprobaciones que la pantalla; con la caja
     * cerrada responde 409 y la pantalla conserva lo que muestra.
     */
    public function secciones($id)
    {
        if (! TurnoCaja::actual()) {
            return response('', 409)->header('Cache-Control', 'no-store, private');
        }
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) {
            return $denegado;
        }

        return response($this->renderSecciones($mesa->id))->header('Cache-Control', 'no-store, private');
    }

    /*
     * Agregar productos al pedido de una mesa. Una sola transacción:
     *   turno abierto (compartido) -> mesa (exclusivo) -> pedido pendiente o nuevo
     *   (consecutivo bloqueado) -> ítems con precio del servidor -> inventario.
     * Dos trabajadores sobre la misma mesa se ordenan por el bloqueo de la mesa:
     * nunca se crean dos pedidos pendientes para ella. Con idempotency_key, el
     * reintento de la misma adición no duplica productos ni inventario.
     */
    public function agregar(Request $request, $id)
    {
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar($request, $mesa)) {
            return $denegado;
        }

        $cantidades = $request->input('products', []);
        if (! is_array($cantidades)) {
            throw ValidationException::withMessages(['products' => 'Formato de productos inválido.']);
        }
        if ($request->filled('producto_id')) {
            $cantidades[$request->input('producto_id')] = $request->input('cantidad', 1);
        }
        $componentes = $request->input('petaco_components', []);
        $lineas = PedidoPos::validarLineas($cantidades, is_array($componentes) ? $componentes : []);
        // Precios que mostró la pantalla (opcional): solo sirven para detectar que el
        // precio o la promoción cambiaron; el precio registrado lo calcula el servidor.
        $preciosEsperados = PedidoPos::preciosEsperados($request->input('precios_esperados'));

        $usuario = $request->user();
        $agregar = function () use ($mesa, $lineas, $usuario, $preciosEsperados) {
            TurnoCaja::paraOperar(route('admin.mesas'));
            $mesaBloqueada = Mesa::whereKey($mesa->id)->lockForUpdate()->firstOrFail();
            $factura = PedidoPos::pendienteDeMesa($mesaBloqueada) ?? PedidoPos::abrir($mesaBloqueada, $usuario);
            $agregados = PedidoPos::agregar($factura, $mesaBloqueada, $lineas, $preciosEsperados);

            return ['factura_id' => $factura->id, 'agregados' => $agregados];
        };

        if ($request->filled('idempotency_key')) {
            $huella = [$mesa->id, array_map(fn ($l) => [$l['producto']->id, $l['cantidad'], $l['componentes']], $lineas)];
            $resultado = Idempotencia::ejecutar('pedido_agregar', Idempotencia::claveDe($request), $huella, $agregar);
            $datos = $resultado['datos'];
            $repetida = $resultado['repetida'];
        } else {
            $datos = DB::transaction($agregar, 3);
            $repetida = false;
        }

        if (! $repetida) {
            $mesaNombre = $mesa->nombre ?: 'Mesa '.$id;
            Notificar::pedido((int) $id, 'Se agregó '.implode(', ', $datos['agregados'] ?? []).' en '.$mesaNombre, 'creado');
        }

        $mensaje = $repetida ? 'Esta adición ya se había registrado; no se duplicó.' : 'Pedido actualizado.';
        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['success' => true, 'repetida' => $repetida, 'html' => $this->renderSecciones($id), 'message' => $mensaje]);
        }

        return redirect()->route('admin.pedido', ['id' => $id])->with('success', $mensaje);
    }

    public function eliminarItem(Request $request, $mesaId, $itemId)
    {
        return $this->modificar($request, $mesaId, $itemId, function (ProductoXFactura $item) {
            $nombre = $this->nombreItem($item);
            // Un petaco en preparación o entregado no se elimina (anulación formal: etapa 05.4)
            EdicionPetaco::exigirComposicionEditable($item, 'eliminar');
            $item->delete(); // el observer devuelve exactamente lo descontado

            return ['mensaje' => 'Producto eliminado.', 'evento' => "Se quitó {$nombre} de :mesa"];
        }, 'eliminado');
    }

    public function actualizarItem(Request $request, $mesaId, $itemId)
    {
        $cantidad = $request->input('cantidad', 1);
        if (! (is_int($cantidad) || (is_string($cantidad) && preg_match('/^-?\d{1,9}$/', trim($cantidad))))) {
            throw ValidationException::withMessages(['cantidad' => 'La cantidad debe ser un número entero.']);
        }
        $cantidad = (int) $cantidad;
        if ($cantidad > PedidoPos::MAX_CANTIDAD) {
            throw ValidationException::withMessages(['cantidad' => 'La cantidad máxima por producto es '.PedidoPos::MAX_CANTIDAD.'.']);
        }

        // Precio informado para las unidades nuevas (opcional, solo para detectar cambios)
        $precioEsperado = $request->filled('precio_esperado') ? Dinero::aCentavos($request->input('precio_esperado'), 'precio esperado') : null;

        return $this->modificar($request, $mesaId, $itemId, function (ProductoXFactura $item, Factura $factura, Mesa $mesa) use ($cantidad, $precioEsperado) {
            $nombre = $this->nombreItem($item);
            if ($cantidad < (int) round((float) $item->getRawOriginal('cantidad'))) {
                // Un petaco en preparación o entregado no se disminuye ni se elimina
                EdicionPetaco::exigirComposicionEditable($item, $cantidad <= 0 ? 'eliminar' : 'disminuir la cantidad de petacos');
            }
            if ($cantidad <= 0) {
                $item->delete();

                return ['mensaje' => 'Producto eliminado.', 'evento' => "Se quitó {$nombre} de :mesa"];
            }

            $actual = (int) round((float) $item->getRawOriginal('cantidad'));
            if ($cantidad > $actual) {
                // Aumento: si la línea ya está en preparación o entregada, las unidades
                // nuevas forman un ítem PENDIENTE aparte (no se marcan como preparadas)
                $estabaPendiente = PedidoPos::estadoPreparacion($item) === PedidosCocina::PENDIENTE;
                $destino = PedidoPos::aumentar($item, $factura, $mesa, $cantidad - $actual, $precioEsperado);
                if ((int) $destino->id !== (int) $item->id) {
                    $nuevas = $cantidad - $actual;

                    return ['mensaje' => $estabaPendiente
                        ? "Se agregaron {$nuevas} unidades nuevas en una línea pendiente aparte, a "
                            .PrecioComercial::desdeLinea($destino)->descripcion().' c/u (precio vigente); las unidades ya registradas conservan su precio.'
                        : "Se agregaron {$nuevas} unidades nuevas pendientes; las ya preparadas o entregadas no cambian.",
                        'evento' => "Se agregaron {$nuevas}x {$nombre} en :mesa"];
                }

                return ['mensaje' => 'Cantidad actualizada.', 'evento' => "{$nombre} cambiado a {$cantidad}x en :mesa"];
            }
            $item->cantidad = $cantidad; // el observer devuelve la diferencia
            if ($mesa->es_admin) {
                $item->precio_unitario = 0;
            }
            $item->save();

            return ['mensaje' => 'Cantidad actualizada.', 'evento' => "{$nombre} cambiado a {$cantidad}x en :mesa"];
        }, 'actualizado');
    }

    /*
     * Bebidas de un petaco ya pedido (y, opcionalmente, la cantidad de petacos).
     * Edición incremental por identificadores persistentes de cada bebida
     * (App\Support\Ventas\EdicionPetaco): solo se mueve inventario por las
     * diferencias; exige la versión de la composición que se estaba viendo.
     */
    public function actualizarPetaco(Request $request, $mesaId, $itemId)
    {
        $filas = EdicionPetaco::validarFormato($request->input('components', []));
        $version = $request->input('version'); // se valida después de los permisos (EdicionPetaco::aplicar)
        $version = is_string($version) ? $version : null;
        $cantidad = $request->input('cantidad');
        if ($cantidad !== null && $cantidad !== '') {
            if (! (is_int($cantidad) || (is_string($cantidad) && preg_match('/^\d{1,9}$/', trim($cantidad)))) || (int) $cantidad < 1 || (int) $cantidad > PedidoPos::MAX_CANTIDAD) {
                throw ValidationException::withMessages(['cantidad' => 'La cantidad de petacos debe estar entre 1 y '.PedidoPos::MAX_CANTIDAD.'. Para quitar el petaco usa el botón de eliminar.']);
            }
            $cantidad = (int) $cantidad;
        } else {
            $cantidad = null;
        }

        return $this->modificar($request, $mesaId, $itemId, function (ProductoXFactura $item, Factura $factura, Mesa $mesa) use ($filas, $version, $cantidad) {
            $tieneBebidas = PetacoProducto::where('productosxfactura_id', $item->id)->exists();
            if (! $tieneBebidas && (! $item->producto || ! $item->producto->esPetaco())) {
                throw new OperacionRechazada('Solo los petacos tienen bebidas configurables.');
            }
            $r = EdicionPetaco::aplicar($item, $factura, $mesa, $filas, $version, $cantidad);

            $cambios = $r['retiradas'] + $r['ajustadas'] + $r['creadas'] + ($r['petacos'] !== $r['petacos_antes'] ? 1 : 0);
            if ($cambios === 0) {
                return ['mensaje' => 'El petaco no tenía cambios; no se modificó nada.', 'evento' => null];
            }
            $mensaje = 'Petaco actualizado.';
            if ($r['item_nuevo']) {
                $mensaje .= ' Los petacos adicionales quedaron como un pedido nuevo pendiente; los ya preparados no cambian.';
            }

            return ['mensaje' => $mensaje, 'evento' => "Se actualizó {$item->descripcion} en :mesa"];
        }, 'actualizado');
    }

    /*
     * Modificaciones del pedido de una mesa (retirar ítem, cambiar cantidad,
     * cambiar bebidas de un petaco). Cada una es atómica:
     *   turno abierto (compartido) -> mesa -> factura -> ítem -> inventario.
     * Dos trabajadores sobre el mismo pedido se ordenan por el bloqueo de la
     * mesa; si el ítem ya no existe o la factura se cobró mientras tanto, se
     * rechaza sin cambios. Las facturas pagadas no se modifican (ningún rol).
     */
    private function modificar(Request $request, $mesaId, $itemId, Closure $cambio, string $tipoEvento)
    {
        $mesa = Mesa::findOrFail($mesaId);
        $item = ProductoXFactura::findOrFail($itemId);
        if ($denegado = AccesoMesas::verificar($request, $mesa)) {
            return $denegado;
        }
        if ((int) optional($item->factura)->mesa_id !== (int) $mesa->id) {
            abort(404); // el ítem debe pertenecer a la mesa de la URL
        }
        if (! AccesoFacturas::puedeModificar($item->factura)) {
            return AutorizarPermiso::denegar($request, AccesoFacturas::MENSAJE_PAGADA);
        }

        $resultado = DB::transaction(function () use ($mesa, $itemId, $cambio) {
            TurnoCaja::paraOperar(route('admin.mesas'));
            $mesaBloqueada = Mesa::whereKey($mesa->id)->lockForUpdate()->firstOrFail();
            $item = ProductoXFactura::whereKey($itemId)->lockForUpdate()->first();
            if (! $item) {
                throw OperacionRechazada::conflicto('El producto ya no está en el pedido (otro trabajador lo modificó). Recarga la pantalla.');
            }
            $factura = Factura::whereKey($item->factura_id)->lockForUpdate()->firstOrFail();
            if ((int) $factura->mesa_id !== (int) $mesaBloqueada->id) {
                throw PedidoPos::pedidoCambiado();
            }
            if (! AccesoFacturas::puedeModificar($factura)) {
                throw OperacionRechazada::conflicto(AccesoFacturas::MENSAJE_PAGADA);
            }

            $mensaje = $cambio($item, $factura, $mesaBloqueada);

            // Un pedido sin productos se cancela (su inventario ya se devolvió)
            if (! ProductoXFactura::where('factura_id', $factura->id)->exists()) {
                $factura->delete();
            } else {
                PedidoPos::recalcularTotal($factura, $mesaBloqueada);
            }

            return $mensaje;
        }, 3);

        // Sin cambios reales (p. ej. un petaco guardado igual): sin notificación
        if ($resultado['evento'] !== null) {
            $mesaNombre = $mesa->nombre ?: 'Mesa '.$mesaId;
            Notificar::pedido((int) $mesaId, str_replace(':mesa', $mesaNombre, $resultado['evento']), $tipoEvento);
        }

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json(['success' => true, 'html' => $this->renderSecciones($mesaId), 'message' => $resultado['mensaje']]);
        }

        return redirect()->route('admin.pedido', ['id' => $mesaId])->with('success', $resultado['mensaje']);
    }

    private function datosPedido(Mesa $mesa, bool $conMenu = true): array
    {
        $factura = PedidoPos::pendienteDeMesa($mesa, false);
        $factura?->load(['productos' => fn ($q) => $q->orderBy('id'), 'productos.producto', 'productos.estatusTracking', 'productos.petacoItems.producto']);
        $items = $factura ? $factura->productos : [];
        $total = $factura ? PedidoPos::totalCentavos($factura, $mesa) / 100 : 0;
        // Precio que recibirían HOY unidades adicionales de cada línea (se informa antes de confirmar)
        $preciosNuevas = $factura ? PedidoPos::preciosParaUnidadesNuevas($items, $mesa) : [];

        return [
            'mesa' => $mesa,
            'mesaId' => $mesa->id,
            'factura' => $factura,
            'items' => $items,
            'total' => $total,
            'preciosNuevas' => $preciosNuevas,
            'resumenDescuentos' => $factura && ! $mesa->es_admin ? PreciosPromocionales::resumen($items) : null,
            // Clave de idempotencia de la próxima adición (se renueva en cada render)
            'claveAgregar' => (string) Str::uuid(),
            // Menú del modal «Agregar productos» (pedido.partials.modal-menu). Antes lo cargaba el
            // layout en todas las páginas; solo se usa aquí. Precio de hoy informativo: el servidor
            // lo vuelve a calcular al registrar cada unidad.
        ] + ($conMenu ? [
            'menuProductos' => $menu = Producto::activos()->orderBy('nombre')->get(),
            'preciosMenu' => PreciosPromocionales::resolver($menu),
        ] : []);
    }

    /**
     * Fase 06: las respuestas de agregar o modificar productos devuelven solo las secciones que
     * actualiza la pantalla (pedido.secciones), no la página completa con el layout y el menú.
     */
    private function renderSecciones($mesaId): string
    {
        return view('pedido.secciones', $this->datosPedido(Mesa::findOrFail($mesaId), false))->render();
    }

    private function nombreItem(ProductoXFactura $item)
    {
        return $item->producto ? $item->producto->nombre : ($item->descripcion ?? 'Producto');
    }
}
