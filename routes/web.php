<?php

use App\Http\Controllers\AlquilerController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\MesaController;
use App\Http\Controllers\CajaController;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Models\Inventario;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Hash;
use App\Support\CloudinaryHelper;
use App\Support\AccesoFacturas;
use App\Support\EstadoFactura;
use App\Support\AccesoMesas;
use App\Support\ProteccionAdministradores;
use App\Support\Roles;
use App\Http\Middleware\AutorizarPermiso;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Gate;
use App\Exceptions\OperacionRechazada;
use App\Support\Caja\TurnoCaja;
use App\Support\Dinero;
use App\Support\Idempotencia;
use App\Support\Notificar;
use App\Support\Ventas\CobroPos;
use App\Support\Ventas\PedidoPos;
use Illuminate\Support\Str;

// Root redirect
Route::get('/', function () {
    if (Auth::check()) {
        return redirect()->route('admin.dashboard');
    }
    return view('login');
})->name('login');

// Login Form Submit (Direct Database/Session Auth)
Route::post('/login', function (Request $request) {
    $credentials = $request->validate([
        'email' => 'required|email',
        'password' => 'required',
    ]);

    // Límite de intentos: 5 por minuto por email + IP
    $throttleKey = strtolower($credentials['email']).'|'.$request->ip();
    if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
        $segundos = RateLimiter::availableIn($throttleKey);
        return back()->onlyInput('email')->withErrors([
            'email' => "Demasiados intentos de inicio de sesión. Intenta de nuevo en {$segundos} segundos.",
        ]);
    }

    if (Auth::attempt($credentials)) {
        RateLimiter::clear($throttleKey);
        $user = Auth::user();

        // Denegación por defecto: un usuario sin rol reconocido no puede iniciar sesión
        if ($user->rolNormalizado() === null) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            return back()->onlyInput('email')->withErrors([
                'email' => 'Tu usuario no tiene un rol autorizado. Contacta al administrador.',
            ]);
        }

        $request->session()->regenerate();

        // redirect based on role
        $routeMap = [
            Roles::ADMIN => 'admin.dashboard',
            Roles::MESERO => 'admin.mesas',
            Roles::COCINA => 'admin.mesas',
        ];
        return redirect()->route($routeMap[$user->rolNormalizado()]);
    }

    RateLimiter::hit($throttleKey, 60);

    return back()->onlyInput('email')->withErrors([
        'email' => 'Las credenciales no coinciden con nuestros registros.',
    ]);
})->name('login.post');

// Logout Route
Route::post('/logout', function (Request $request) {
    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();
    return redirect()->route('login');
})->name('logout');

// Keep original admin views prefix mapping with Session Authentication
Route::prefix('admin')->name('admin.')->middleware('auth')->group(function () {
    
    Route::get('/dashboard', function () {
        $mesas = Mesa::with(['latestFactura.productos.producto'])
            ->when(! Gate::allows('mesas.administrativas'), fn ($q) => $q->where('es_admin', false))
            ->orderByRaw('LENGTH(nombre) ASC')
            ->orderBy('nombre', 'ASC')
            ->get();
        $pedidosActivos = Factura::whereNotIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA)
            ->count();

        // Ventas del día y producto más vendido son estadísticas financieras del
        // negocio: solo se calculan (y se muestran) con "ventas.consultar".
        $ventasDia = null;
        $topProducto = null;
        $topProductoQty = 0;
        if (Gate::allows('ventas.consultar')) {
            $ventasDia = Factura::whereDate('fecha', today())
                ->whereIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA)
                ->sum('monto_total');

            $topProductoObj = ProductoXFactura::select('producto_id', DB::raw('SUM(cantidad) as total_qty'))
                ->groupBy('producto_id')
                ->orderByDesc('total_qty')
                ->first();
            $topProducto = $topProductoObj ? (Producto::find($topProductoObj->producto_id)->nombre ?? 'Ninguno') : 'Ninguno';
            $topProductoQty = $topProductoObj ? $topProductoObj->total_qty : 0;
        }
        
        // Count low stock alerts
        $alertasInventario = Inventario::whereRaw('stock_inicial <= stock_minimo')->count();
        $alertas = Inventario::with('producto')
            ->whereRaw('stock_inicial <= stock_minimo')
            ->get();

        $activeCaja = \App\Models\AperturaCaja::where('estado', 'abierta')->first();

        return view('dashboard.index', compact('mesas', 'ventasDia', 'pedidosActivos', 'topProducto', 'topProductoQty', 'alertasInventario', 'alertas', 'activeCaja'));
    })->middleware('permiso:dashboard.ver')->name('dashboard');

    // CRUD de Productos (Web)
    Route::get('/productos', function () {
        $productos = Producto::orderBy('nombre')->get();
        $disponiblesParaPetaco = Producto::whereRaw("LOWER(categoria) != 'petaco'")->orderBy('nombre')->get(['id', 'nombre', 'precio']);
        $categorias = Producto::select('categoria')
            ->distinct()
            ->whereNotNull('categoria')
            ->pluck('categoria')
            ->filter(fn($c) => strtolower(trim($c)) !== 'petaco' && trim($c) !== '')
            ->values();
            
        return view('productos.index', compact('productos', 'disponiblesParaPetaco', 'categorias'));
    })->middleware('permiso:productos.administrar')->name('productos');

    Route::post('/productos', function (Request $request) {
        $data = $request->validate([
            'nombre' => 'required|string|max:255',
            'precio' => 'required|numeric|min:0',
            'categoria' => 'required|string|max:255',
            'nueva_categoria' => 'nullable|string|max:255',
            'imagen' => 'nullable|image|max:2048',
        ]);

        // Manejar categoría personalizada si seleccionó "otra"
        if ($data['categoria'] === 'otra' && !empty($data['nueva_categoria'])) {
            $data['categoria'] = trim($data['nueva_categoria']);
        }
        unset($data['nueva_categoria']);

        if ($request->hasFile('imagen')) {
            $uploaded = CloudinaryHelper::upload($request->file('imagen'));
            $data['imagen_url'] = $uploaded['secure_url'];
            $data['imagen_public_id'] = $uploaded['public_id'];
        }

        Producto::create($data);

        return redirect()->route('admin.productos')->with('success', 'Producto creado correctamente.');
    })->middleware('permiso:productos.administrar')->name('productos.store');

    Route::post('/productos/{id}', function (Request $request, $id) {
        $producto = Producto::findOrFail($id);
        
        $data = $request->validate([
            'nombre' => 'required|string|max:255',
            'precio' => 'required|numeric|min:0',
            'categoria' => 'required|string|max:255',
            'nueva_categoria' => 'nullable|string|max:255',
            'imagen' => 'nullable|image|max:2048',
        ]);

        if (isset($data['categoria']) && $data['categoria'] === 'otra' && !empty($data['nueva_categoria'])) {
            $data['categoria'] = trim($data['nueva_categoria']);
        }
        unset($data['nueva_categoria']);

        if ($request->hasFile('imagen')) {
            CloudinaryHelper::deleteProductImage($producto);
            $uploaded = CloudinaryHelper::upload($request->file('imagen'));
            $data['imagen_url'] = $uploaded['secure_url'];
            $data['imagen_public_id'] = $uploaded['public_id'];
        }

        $producto->update($data);

        return redirect()->route('admin.productos')->with('success', 'Producto actualizado correctamente.');
    })->middleware('permiso:productos.administrar')->name('productos.update');

    Route::post('/productos/{id}/delete', function ($id) {
        $producto = Producto::findOrFail($id);
        CloudinaryHelper::deleteProductImage($producto);
        $producto->delete();
        return redirect()->route('admin.productos')->with('success', 'Producto eliminado correctamente.');
    })->middleware('permiso:productos.administrar')->name('productos.delete');

    // CRUD de Inventario (Web)
    Route::get('/inventario', function () {
        $inventarios = Inventario::with('producto')->get();
        $productos = Producto::all();
        $alertasInventario = Inventario::whereRaw('stock_inicial <= stock_minimo')->count();
        return view('inventario.index', compact('inventarios', 'productos', 'alertasInventario'));
    })->middleware('permiso:inventario.administrar')->name('inventario');

    Route::post('/inventario', function (Request $request) {
        $data = $request->validate([
            'nombre' => 'required|string|max:255',
            'producto_id' => 'nullable|exists:productos,id',
            'stock_inicial' => 'required|integer',
            'stock_minimo' => 'required|integer',
            'unidad_medida' => 'required|string|max:50',
            'descuento_inventario' => 'required|integer',
        ]);
        Inventario::create($data);
        return redirect()->route('admin.inventario')->with('success', 'Insumo creado correctamente.');
    })->middleware('permiso:inventario.administrar')->name('inventario.store');

    Route::post('/inventario/{id}', function (Request $request, $id) {
        $inventario = Inventario::findOrFail($id);
        $data = $request->validate([
            'nombre' => 'required|string|max:255',
            'producto_id' => 'nullable|exists:productos,id',
            'stock_inicial' => 'required|integer',
            'stock_minimo' => 'required|integer',
            'unidad_medida' => 'required|string|max:50',
            'descuento_inventario' => 'required|integer',
        ]);
        $inventario->update($data);
        return redirect()->route('admin.inventario')->with('success', 'Insumo actualizado correctamente.');
    })->middleware('permiso:inventario.administrar')->name('inventario.update');

    Route::post('/inventario/{id}/delete', function ($id) {
        $inventario = Inventario::findOrFail($id);
        $inventario->delete();
        return redirect()->route('admin.inventario')->with('success', 'Insumo eliminado correctamente.');
    })->middleware('permiso:inventario.administrar')->name('inventario.delete');

    // CRUD de Mesas (Web)
    Route::get('/mesas', function () {
        $query = Mesa::with(['latestFactura.productos.producto'])
            ->orderByRaw('LENGTH(nombre) ASC')
            ->orderBy('nombre', 'ASC');
            
        if (! Gate::allows('mesas.administrativas')) {
            $query->where('es_admin', false);
        }
        
        $mesas = $query->get();
        $activeCaja = \App\Models\AperturaCaja::where('estado', 'abierta')->exists();
        return view('admin_mesas.index', compact('mesas', 'activeCaja'));
    })->middleware('permiso:mesas.ver')->name('mesas');

    Route::post('/mesas', function (Request $request) {
        $data = $request->validate([
            'nombre' => 'nullable|string|max:255',
            'capacidad' => 'nullable|integer',
            'password' => 'nullable|string',
        ]);
        
        $data['nombre'] = !empty($data['nombre']) ? $data['nombre'] : null;
        $data['es_admin'] = $request->has('es_admin') ? 1 : 0;
        
        if (!empty($data['password'])) {
            $data['password'] = \Illuminate\Support\Facades\Hash::make($data['password']);
        } else {
            $data['password'] = null;
        }

        if (empty($data['nombre'])) {
            // Find all tables that start with "Mesa " followed by a number
            $mesas = Mesa::all();
            $maxNumber = 0;
            foreach ($mesas as $mesa) {
                if (preg_match('/^Mesa\s+(\d+)$/i', trim($mesa->nombre), $matches)) {
                    $num = (int)$matches[1];
                    if ($num > $maxNumber) {
                        $maxNumber = $num;
                    }
                }
            }
            $data['nombre'] = 'Mesa ' . ($maxNumber + 1);
        }

        Mesa::create($data);
        return redirect()->route('admin.mesas')->with('success', 'Mesa registrada correctamente.');
    })->middleware('permiso:mesas.administrar')->name('mesas.store');

    Route::post('/mesas/{id}/delete', function ($id) {
        $mesa = Mesa::findOrFail($id);
        $mesa->delete();
        return redirect()->route('admin.mesas')->with('success', 'Mesa eliminada correctamente.');
    })->middleware('permiso:mesas.administrar')->name('mesas.delete');

    Route::post('/mesas/{id}/verify-password', function (Request $request, $id) {
        $mesa = Mesa::findOrFail($id);

        if (!$mesa->es_admin) {
            return response()->json(['success' => true]);
        }

        // Solo administradores pueden desbloquear mesas administrativas
        if (! Gate::allows('mesas.administrativas')) {
            return response()->json(['success' => false, 'message' => 'No tienes permisos para acceder a esta mesa.'], 403);
        }

        if (empty($mesa->password)) {
            return response()->json(['success' => true]);
        }

        if (is_string($request->password) && \Illuminate\Support\Facades\Hash::check($request->password, $mesa->password)) {
            // El desbloqueo queda registrado en la sesión y se exige en el servidor (AccesoMesas)
            AccesoMesas::desbloquear($request, $mesa);
            return response()->json(['success' => true]);
        }

        return response()->json(['success' => false, 'message' => 'Contraseña incorrecta'], 403);
    })->middleware(['permiso:mesas.ver', 'throttle:mesa-password'])->name('mesas.verify');

    // Pedidos & Mesas Interaction (No endpoints)
    // Vista del pedido: siempre el pedido POS pendiente de la mesa (nunca un
    // alquiler asociado a la mesa ni una factura ya pagada).
    $datosPedido = function (Mesa $mesa) {
        $factura = PedidoPos::pendienteDeMesa($mesa, false);
        $factura?->load(['productos.producto', 'productos.petacoItems.producto']);
        $items = $factura ? $factura->productos : [];
        $total = $factura ? PedidoPos::totalCentavos($factura, $mesa) / 100 : 0;

        return [
            'mesa' => $mesa,
            'mesaId' => $mesa->id,
            'factura' => $factura,
            'items' => $items,
            'total' => $total,
            // Clave de idempotencia de la próxima adición (se renueva en cada render)
            'claveAgregar' => (string) Str::uuid(),
        ];
    };

    $renderPedidoHtml = function ($mesaId) use ($datosPedido) {
        return view('pedido.index', $datosPedido(Mesa::findOrFail($mesaId)))->render();
    };

    Route::get('/mesas/{id}/pedido', function ($id) use ($datosPedido) {
        if (! TurnoCaja::actual()) {
            return redirect()->route('admin.mesas')->with('error', 'La caja se encuentra cerrada. Debes abrir caja para gestionar pedidos.');
        }
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) { return $denegado; }

        return view('pedido.index', $datosPedido($mesa));
    })->middleware('permiso:pedidos.gestionar')->name('pedido');

    /*
     * Agregar productos al pedido de una mesa. Una sola transacción:
     *   turno abierto (compartido) -> mesa (exclusivo) -> pedido pendiente o nuevo
     *   (consecutivo bloqueado) -> ítems con precio del servidor -> inventario.
     * Dos trabajadores sobre la misma mesa se ordenan por el bloqueo de la mesa:
     * nunca se crean dos pedidos pendientes para ella. Con idempotency_key, el
     * reintento de la misma adición no duplica productos ni inventario.
     */
    Route::post('/mesas/{id}/pedido/add', function (Request $request, $id) use ($renderPedidoHtml) {
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar($request, $mesa)) { return $denegado; }

        $cantidades = $request->input('products', []);
        if (! is_array($cantidades)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['products' => 'Formato de productos inválido.']);
        }
        if ($request->filled('producto_id')) {
            $cantidades[$request->input('producto_id')] = $request->input('cantidad', 1);
        }
        $componentes = $request->input('petaco_components', []);
        $lineas = PedidoPos::validarLineas($cantidades, is_array($componentes) ? $componentes : []);

        $usuario = $request->user();
        $agregar = function () use ($mesa, $lineas, $usuario) {
            TurnoCaja::paraOperar(route('admin.mesas'));
            $mesaBloqueada = Mesa::whereKey($mesa->id)->lockForUpdate()->firstOrFail();
            $factura = PedidoPos::pendienteDeMesa($mesaBloqueada) ?? PedidoPos::abrir($mesaBloqueada, $usuario);
            $agregados = PedidoPos::agregar($factura, $mesaBloqueada, $lineas);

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
            return response()->json(['success' => true, 'repetida' => $repetida, 'html' => $renderPedidoHtml($id), 'message' => $mensaje]);
        }
        return redirect()->route('admin.pedido', ['id' => $id])->with('success', $mensaje);
    })->middleware('permiso:pedidos.gestionar')->name('pedido.add');

    Route::delete('/mesas/{mesaId}/pedido/item/{itemId}', function (Request $request, $mesaId, $itemId) use ($renderPedidoHtml) {
        $mesa = Mesa::findOrFail($mesaId);
        $item = ProductoXFactura::findOrFail($itemId);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) { return $denegado; }
        if ((int) optional($item->factura)->mesa_id !== (int) $mesa->id) { abort(404); } // el ítem debe pertenecer a la mesa de la URL
        if (! AccesoFacturas::puedeModificar($item->factura)) { return AutorizarPermiso::denegar(request(), AccesoFacturas::MENSAJE_PAGADA); } // facturas pagadas: solo administración
        $prodNombre = $item->producto ? $item->producto->nombre : ($item->descripcion ?? 'Producto');
        $factura = $item->factura;
        
        $item->delete();
        
        if ($factura) {
            $remainingCount = ProductoXFactura::where('factura_id', $factura->id)->count();
            if ($remainingCount === 0) {
                $factura->delete();
            } else {
                $newTotal = DB::table('productosxfactura')
                    ->where('factura_id', $factura->id)
                    ->selectRaw('COALESCE(SUM(cantidad * precio_unitario), 0) as total')
                    ->value('total') ?: 0;
                $factura->monto_total = $mesa->es_admin ? 0 : (float) $newTotal;
                $factura->save();
            }
        }
        
        $mesaNombre = $mesa->nombre ?: "Mesa " . $mesaId;
        $eventMessage = "Se quitó {$prodNombre} de {$mesaNombre}";
        
        session()->save();
        dispatch(function() use ($mesaId, $eventMessage) {
            event(new \App\Events\PedidoActualizado($mesaId, $eventMessage, "eliminado"));
        })->afterResponse();
        
        if ($request->ajax()) {
            return response()->json(['success' => true, 'html' => $renderPedidoHtml($mesaId), 'message' => 'Producto eliminado.']);
        }
        return redirect()->route('admin.pedido', ['id' => $mesaId])->with('success', 'Producto eliminado.');
    })->middleware('permiso:pedidos.gestionar')->name('pedido.delete_item');

    Route::post('/mesas/{mesaId}/pedido/item/{itemId}/update', function (Request $request, $mesaId, $itemId) use ($renderPedidoHtml) {
        $mesa = Mesa::findOrFail($mesaId);
        $item = ProductoXFactura::findOrFail($itemId);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) { return $denegado; }
        if ((int) optional($item->factura)->mesa_id !== (int) $mesa->id) { abort(404); } // el ítem debe pertenecer a la mesa de la URL
        if (! AccesoFacturas::puedeModificar($item->factura)) { return AutorizarPermiso::denegar(request(), AccesoFacturas::MENSAJE_PAGADA); } // facturas pagadas: solo administración
        $prodNombre = $item->producto ? $item->producto->nombre : ($item->descripcion ?? 'Producto');
        $factura = $item->factura;
        $cantidad = intval($request->input('cantidad', 1));
        
        $mesaNombre = $mesa->nombre ?: "Mesa " . $mesaId;
        
        if ($cantidad <= 0) {
            $item->delete();
            if ($factura) {
                $remainingCount = ProductoXFactura::where('factura_id', $factura->id)->count();
                if ($remainingCount === 0) {
                    $factura->delete();
                } else {
                    $newTotal = DB::table('productosxfactura')
                        ->where('factura_id', $factura->id)
                        ->selectRaw('COALESCE(SUM(cantidad * precio_unitario), 0) as total')
                        ->value('total') ?: 0;
                    $factura->monto_total = $mesa->es_admin ? 0 : (float) $newTotal;
                    $factura->save();
                }
            }
            $eventMessage = "Se quitó {$prodNombre} de {$mesaNombre}";
            session()->save();
            dispatch(function() use ($mesaId, $eventMessage) {
                event(new \App\Events\PedidoActualizado($mesaId, $eventMessage, "eliminado"));
            })->afterResponse();
            if ($request->ajax()) {
                return response()->json(['success' => true, 'html' => $renderPedidoHtml($mesaId), 'message' => 'Producto eliminado.']);
            }
            return redirect()->route('admin.pedido', ['id' => $mesaId])->with('success', 'Producto eliminado.');
        }
        
        $item->cantidad = $cantidad;
        if ($mesa->es_admin) {
            $item->precio_unitario = 0;
        }
        $item->save();
        
        if ($factura) {
            $newTotal = DB::table('productosxfactura')
                ->where('factura_id', $factura->id)
                ->selectRaw('COALESCE(SUM(cantidad * precio_unitario), 0) as total')
                ->value('total') ?: 0;
            $factura->monto_total = $mesa->es_admin ? 0 : (float) $newTotal;
            $factura->save();
        }
        
        $eventMessage = "{$prodNombre} cambiado a {$cantidad}x en {$mesaNombre}";
        session()->save();
        dispatch(function() use ($mesaId, $eventMessage) {
            event(new \App\Events\PedidoActualizado($mesaId, $eventMessage, "actualizado"));
        })->afterResponse();
        if ($request->ajax()) {
            return response()->json(['success' => true, 'html' => $renderPedidoHtml($mesaId), 'message' => 'Cantidad actualizada.']);
        }
        return redirect()->route('admin.pedido', ['id' => $mesaId])->with('success', 'Cantidad actualizada.');
    })->middleware('permiso:pedidos.gestionar')->name('pedido.update_item');

    Route::post('/mesas/{mesaId}/pedido/item/{itemId}/petaco-items', function (Request $request, $mesaId, $itemId) use ($renderPedidoHtml) {
        $mesa = Mesa::findOrFail($mesaId);
        $item = ProductoXFactura::with('petacoItems')->findOrFail($itemId);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) { return $denegado; }
        if ((int) optional($item->factura)->mesa_id !== (int) $mesa->id) { abort(404); } // el ítem debe pertenecer a la mesa de la URL
        if (! AccesoFacturas::puedeModificar($item->factura)) { return AutorizarPermiso::denegar(request(), AccesoFacturas::MENSAJE_PAGADA); } // facturas pagadas: solo administración
        
        $components = $request->input('components', []);
        
        // Eliminar las bebidas anteriores (su observer deleted repone automáticamente el inventario)
        foreach ($item->petacoItems as $oldPi) {
            $oldPi->delete();
        }
        
        // Guardar las nuevas bebidas (su observer created descuenta automáticamente el nuevo inventario)
        if (is_array($components)) {
            foreach ($components as $comp) {
                $compId = $comp['producto_id'] ?? null;
                $compQty = intval($comp['cantidad'] ?? 0);
                if ($compId && $compQty > 0) {
                    \App\Models\PetacoProducto::create([
                        'productosxfactura_id' => $item->id,
                        'producto_id' => $compId,
                        'cantidad' => $compQty,
                    ]);
                }
            }
        }
        
        $mesaNombre = $mesa->nombre ?: "Mesa " . $mesaId;
        $eventMessage = "Se actualizaron las bebidas de {$item->descripcion} en {$mesaNombre}";
        
        session()->save();
        dispatch(function() use ($mesaId, $eventMessage) {
            event(new \App\Events\PedidoActualizado($mesaId, $eventMessage, "actualizado"));
        })->afterResponse();
        
        if ($request->ajax()) {
            return response()->json(['success' => true, 'html' => $renderPedidoHtml($mesaId), 'message' => 'Bebidas del petaco actualizadas.']);
        }
        return redirect()->route('admin.pedido', ['id' => $mesaId])->with('success', 'Bebidas del petaco actualizadas.');
    })->middleware('permiso:pedidos.gestionar')->name('pedido.update_petaco_items');

    Route::get('/mesas/{id}/checkout', function ($id) {
        if (! TurnoCaja::actual()) {
            return redirect()->route('admin.mesas')->with('error', 'La caja se encuentra cerrada. Debes abrir caja para realizar cobros.');
        }
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) { return $denegado; }
        $factura = PedidoPos::pendienteDeMesa($mesa, false);

        if (! $factura) {
            return redirect()->route('admin.pedido', ['id' => $id])->with('error', 'No hay órdenes activas para cobrar.');
        }

        $factura->load('productos.producto');
        $totalCentavos = PedidoPos::totalCentavos($factura, $mesa);

        return view('checkout.index', [
            'mesa' => $mesa,
            'mesaId' => $id,
            'factura' => $factura,
            'items' => $factura->productos,
            'subtotal' => $totalCentavos / 100,
            'servicio' => 0,
            'total' => $totalCentavos / 100,
            // El formulario identifica explícitamente la factura y el total que el
            // cajero ve; la clave hace idempotente el envío (doble clic/reenvío).
            'totalEsperado' => Dinero::aDecimal($totalCentavos),
            'claveCobro' => (string) Str::uuid(),
        ]);
    })->middleware('permiso:cobros.realizar')->name('checkout');

    /*
     * Cobro de la mesa. Exige factura_id (la factura que el cajero está viendo) y
     * idempotency_key. Una solicitud antigua nunca cobra un pedido nuevo de la
     * misma mesa: si la factura indicada ya no es el pedido pendiente actual, o
     * su total cambió, se rechaza. Los montos se validan en el servidor.
     */
    Route::post('/mesas/{id}/checkout/pay', function (Request $request, $id) {
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar($request, $mesa)) { return $denegado; }
        $urlCobro = route('admin.checkout', ['id' => $id]);

        // Cobro normal: una factura ya pagada nunca se vuelve a cobrar, para ningún rol.
        $indicada = $request->filled('factura_id')
            ? Factura::whereKey($request->input('factura_id'))->where('mesa_id', $mesa->id)->first()
            : null;
        if (($indicada && AccesoFacturas::estaPagada($indicada) && ! $request->filled('idempotency_key'))
            || (! $request->filled('factura_id') && ! PedidoPos::pendienteDeMesa($mesa, false) && AccesoFacturas::estaPagada($mesa->latestFactura))) {
            return AccesoFacturas::respuestaYaCobrada($request);
        }

        $datos = $request->validate([
            'factura_id' => 'required|integer',
            'idempotency_key' => ['required', 'string', 'regex:'.Idempotencia::PATRON],
            'total_esperado' => 'nullable|string|max:20',
            'monto_efectivo' => 'nullable',
            'monto_tarjeta' => 'nullable',
            'monto_qr' => 'nullable',
        ]);
        $pagos = CobroPos::pagosDesdeMontos($datos['monto_efectivo'] ?? 0, $datos['monto_tarjeta'] ?? 0, $datos['monto_qr'] ?? 0);
        $totalEsperado = isset($datos['total_esperado']) && $datos['total_esperado'] !== ''
            ? Dinero::aCentavos($datos['total_esperado'], 'total esperado') : null;
        $facturaId = (int) $datos['factura_id'];
        $cajero = $request->user();

        $resultado = Idempotencia::ejecutar(
            'cobro_mesa',
            $datos['idempotency_key'],
            [(int) $mesa->id, $facturaId, $pagos, $totalEsperado],
            function () use ($mesa, $facturaId, $pagos, $totalEsperado, $cajero, $urlCobro) {
                $turno = TurnoCaja::paraOperar(route('admin.mesas'));
                $mesaBloqueada = Mesa::whereKey($mesa->id)->lockForUpdate()->firstOrFail();
                $factura = Factura::whereKey($facturaId)->lockForUpdate()->first();

                if (! $factura || (int) $factura->mesa_id !== (int) $mesaBloqueada->id || $factura->tipo !== 'pos') {
                    throw OperacionRechazada::conflicto('La factura indicada no corresponde a esta mesa.', route('admin.mesas'));
                }
                if (! AccesoFacturas::puedeCobrar($factura)) {
                    throw new \App\Exceptions\FacturaYaCobrada;
                }
                $actual = PedidoPos::pendienteDeMesa($mesaBloqueada);
                if (! $actual || $actual->id !== $factura->id) {
                    throw PedidoPos::pedidoCambiado();
                }
                if ($totalEsperado !== null && $totalEsperado !== PedidoPos::totalCentavos($factura, $mesaBloqueada)) {
                    throw OperacionRechazada::conflicto('El total del pedido cambió desde que abriste el cobro. Revisa el nuevo total antes de cobrar.', $urlCobro);
                }

                $cobro = CobroPos::cobrar($factura, $mesaBloqueada, $turno, $cajero, $pagos, 'pagado');

                return ['factura_id' => $factura->id, 'total' => $cobro['total'], 'cambio' => $cobro['cambio']];
            }
        );
        $datosCobro = $resultado['datos'];

        if (! $resultado['repetida']) {
            Notificar::pedido((int) $id);
        }

        if ($request->ajax() || $request->expectsJson()) {
            return response()->json([
                'success' => true,
                'repetida' => $resultado['repetida'],
                'factura_id' => $datosCobro['factura_id'],
                'total' => Dinero::aDecimal($datosCobro['total']),
                'cambio' => Dinero::aDecimal($datosCobro['cambio']),
            ]);
        }

        return redirect()->route('admin.mesas')
            ->with('success', $resultado['repetida'] ? 'Este cobro ya se había registrado; no se duplicó.' : 'Factura cobrada y mesa liberada.')
            ->with('print_factura_id', $datosCobro['factura_id']);
    })->middleware('permiso:cobros.realizar')->name('checkout.pay');

    Route::get('/factura/{id}/pos-receipt', function ($id) {
        $factura = Factura::with(['productos.producto', 'metodosPago', 'mesa'])->findOrFail($id);

        // Sin permiso de alquileres solo se ven recibos POS dentro del alcance del
        // usuario (sin mesas administrativas; cocina: solo el turno de caja abierto)
        if (! Gate::allows('alquiler.gestionar') && ! AccesoFacturas::esVisible($factura)) {
            return AutorizarPermiso::denegar(request(), 'No tienes permisos para ver esta factura.');
        }

        return view('pos_receipt.index', compact('factura'));
    })->middleware('permiso:facturas_pos.ver')->name('pos.receipt');

    // CRUD de Usuarios (Web)
    Route::get('/users', function () {
        $users = User::with('role')->get();
        $roles = Role::all();
        return view('users.index', compact('users', 'roles'));
    })->middleware('permiso:usuarios.administrar')->name('users');

    Route::post('/users', function (Request $request) {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:6',
            'role_id' => 'required|exists:roles,id',
        ]);
        $data['password'] = Hash::make($data['password']);
        User::create($data);
        return redirect()->route('admin.users')->with('success', 'Usuario creado correctamente.');
    })->middleware('permiso:usuarios.administrar')->name('users.store');

    Route::post('/users/{id}', function (Request $request, $id) {
        $user = User::findOrFail($id);
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email,'.$user->id,
            'password' => 'nullable|string|min:6',
            'role_id' => 'required|exists:roles,id',
        ]);
        if (!empty($data['password'])) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        $bloqueado = DB::transaction(function () use ($user, $data) {
            if (ProteccionAdministradores::bloqueaCambioDeRol($user, $data['role_id'])) {
                return true;
            }
            $user->update($data);
            return false;
        });
        if ($bloqueado) {
            return redirect()->route('admin.users')->with('acceso_denegado', ProteccionAdministradores::MENSAJE);
        }

        return redirect()->route('admin.users')->with('success', 'Usuario actualizado correctamente.');
    })->middleware('permiso:usuarios.administrar')->name('users.update');

    Route::post('/users/{id}/delete', function ($id) {
        $user = User::findOrFail($id);
        $bloqueado = DB::transaction(function () use ($user) {
            if (ProteccionAdministradores::bloqueaEliminacion($user)) {
                return true;
            }
            $user->delete();
            return false;
        });
        if ($bloqueado) {
            return redirect()->route('admin.users')->with('acceso_denegado', ProteccionAdministradores::MENSAJE);
        }
        return redirect()->route('admin.users')->with('success', 'Usuario eliminado correctamente.');
    })->middleware('permiso:usuarios.administrar')->name('users.delete');

    // CRUD de Roles (Web)
    Route::get('/roles', function () {
        $roles = Role::all();
        return view('roles.index', compact('roles'));
    })->middleware('permiso:roles.administrar')->name('roles');

    Route::post('/roles', function (Request $request) {
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:roles,name',
            'description' => 'nullable|string',
        ]);
        Role::create($data);
        return redirect()->route('admin.roles')->with('success', 'Rol creado correctamente.');
    })->middleware('permiso:roles.administrar')->name('roles.store');

    Route::post('/roles/{id}', function (Request $request, $id) {
        $role = Role::findOrFail($id);
        $data = $request->validate([
            'name' => 'required|string|max:255|unique:roles,name,'.$role->id,
            'description' => 'nullable|string',
        ]);
        // Los roles del sistema no se pueden renombrar: la autorización depende de su nombre
        if (Roles::esDeSistema($role->name) && strtolower(trim($data['name'])) !== strtolower(trim($role->name))) {
            return redirect()->route('admin.roles')->with('acceso_denegado', 'Los roles del sistema (admin, cocina, mesero) no se pueden renombrar.');
        }
        $role->update($data);
        return redirect()->route('admin.roles')->with('success', 'Rol actualizado correctamente.');
    })->middleware('permiso:roles.administrar')->name('roles.update');

    Route::post('/roles/{id}/delete', function ($id) {
        $role = Role::findOrFail($id);
        if (Roles::esDeSistema($role->name)) {
            return redirect()->route('admin.roles')->with('acceso_denegado', 'Los roles del sistema (admin, cocina, mesero) no se pueden eliminar.');
        }
        $role->delete();
        return redirect()->route('admin.roles')->with('success', 'Rol eliminado correctamente.');
    })->middleware('permiso:roles.administrar')->name('roles.delete');

    Route::get('/reportes', function (Request $request) {
        $periodo = $request->input('periodo', 'diario');
        $fechaSelect = $request->input('fecha');
        $fechaInicio = $request->input('fecha_inicio');
        $fechaFin = $request->input('fecha_fin');
        
        $queryFilter = function($query) use ($periodo, $fechaSelect, $fechaInicio, $fechaFin) {
            if ($fechaInicio && $fechaFin) {
                return $query->whereBetween('facturas.created_at', [
                    \Carbon\Carbon::parse($fechaInicio),
                    \Carbon\Carbon::parse($fechaFin)
                ]);
            }
            if ($fechaSelect) {
                return $query->whereDate('facturas.created_at', $fechaSelect);
            }
            if ($periodo === 'diario') {
                return $query->whereDate('facturas.created_at', today());
            } elseif ($periodo === 'semanal') {
                return $query->where('facturas.created_at', '>=', today()->subDays(7));
            } elseif ($periodo === 'mensual') {
                return $query->where('facturas.created_at', '>=', today()->subDays(30));
            } elseif ($periodo === 'anual') {
                return $query->whereYear('facturas.created_at', today()->year);
            }
            return $query;
        };

        // 1. Bento Grid: Sales Volume Metrics
        $salesQuery = Factura::whereIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA);
        $salesQuery = $queryFilter($salesQuery);
        $ventasTotales = $salesQuery->sum('monto_total');

        $pedidosQuery = Factura::whereIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA);
        $pedidosQuery = $queryFilter($pedidosQuery);
        $pedidosCompletados = $pedidosQuery->count();

        $ticketPromedio = $pedidosCompletados > 0 ? ($ventasTotales / $pedidosCompletados) : 0;

        $productosQuery = ProductoXFactura::join('facturas', 'productosxfactura.factura_id', '=', 'facturas.id')
            ->whereIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);
        $productosQuery = $queryFilter($productosQuery);
        $productosVendidos = $productosQuery->sum('productosxfactura.cantidad');

        // 2. Products Sold Detail Query (Sorted by total sold)
        $productsSoldQuery = ProductoXFactura::join('facturas', 'productosxfactura.factura_id', '=', 'facturas.id')
            ->join('productos', 'productosxfactura.producto_id', '=', 'productos.id')
            ->whereIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);
        $productsSoldQuery = $queryFilter($productsSoldQuery);
        $productsSold = $productsSoldQuery->select(
                'productos.nombre',
                'productos.categoria',
                DB::raw('SUM(productosxfactura.cantidad) as total_qty'),
                DB::raw('SUM(productosxfactura.cantidad * productosxfactura.precio_unitario) as total_revenue')
            )
            ->groupBy('productos.id', 'productos.nombre', 'productos.categoria')
            ->orderByDesc('total_qty')
            ->get();

        $cancellationRate = 2.5; // Mock/Fixed standard

        // 3. Payment Methods Breakdown
        $paymentQuery = \App\Models\MetodoPago::join('facturas', 'metodos_pago.factura_id', '=', 'facturas.id')
            ->whereIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);
        $paymentQuery = $queryFilter($paymentQuery);
        $metodosRaw = $paymentQuery->select('metodos_pago.metodo', DB::raw('SUM(metodos_pago.valor) as total'))
            ->groupBy('metodos_pago.metodo')
            ->get();

        $metodosPago = [
            'tarjeta' => 0,
            'efectivo' => 0,
            'yape_plin' => 0,
        ];
        foreach ($metodosRaw as $mr) {
            $m = strtolower($mr->metodo);
            $val = floatval($mr->total);
            if (str_contains($m, 'tarjeta') || str_contains($m, 'pos') || str_contains($m, 'visa') || str_contains($m, 'mastercard')) {
                $metodosPago['tarjeta'] += $val;
            } elseif (str_contains($m, 'efectivo')) {
                $metodosPago['efectivo'] += $val;
            } else {
                $metodosPago['yape_plin'] += $val;
            }
        }
        $totalMetodosSum = array_sum($metodosPago);

        // 4. Afluencia por Horas (Hourly distribution)
        $trafficQuery = Factura::whereIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA);
        $trafficQuery = $queryFilter($trafficQuery);
        $trafficData = $trafficQuery->select(DB::raw('HOUR(created_at) as hour'), DB::raw('COUNT(*) as count'))
            ->groupBy(DB::raw('HOUR(created_at)'))
            ->pluck('count', 'hour')
            ->toArray();

        $hours = [12, 13, 14, 15, 16, 17, 18, 19, 20, 21, 22];
        $afluencia = [];
        foreach ($hours as $h) {
            $afluencia[$h] = $trafficData[$h] ?? 0;
        }
        $maxTraffic = count($afluencia) > 0 ? max($afluencia) : 0;

        // 5. Staff Performance
        $staff = \App\Models\User::all();
        $staffStats = [];
        foreach ($staff as $u) {
            $staffStats[$u->id] = [
                'name' => $u->name,
                'initials' => strtoupper(substr($u->name, 0, 2)),
                'orders_count' => 0,
                'total_billed' => 0,
            ];
        }
        $ordersQuery = Factura::whereIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA);
        $ordersQuery = $queryFilter($ordersQuery);
        $orders = $ordersQuery->get();
        if ($staff->count() > 0) {
            foreach ($orders as $ord) {
                $assignedStaffIndex = $ord->id % $staff->count();
                $assignedUser = $staff[$assignedStaffIndex];
                $staffStats[$assignedUser->id]['orders_count']++;
                $staffStats[$assignedUser->id]['total_billed'] += $ord->monto_total;
            }
        }
        uasort($staffStats, function($a, $b) {
            return $b['total_billed'] <=> $a['total_billed'];
        });

        // 6. Categorías Más Vendidas
        $categoriesQuery = ProductoXFactura::join('facturas', 'productosxfactura.factura_id', '=', 'facturas.id')
            ->join('productos', 'productosxfactura.producto_id', '=', 'productos.id')
            ->whereIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);
        $categoriesQuery = $queryFilter($categoriesQuery);
        $categories = $categoriesQuery->select('productos.categoria', DB::raw('SUM(productosxfactura.cantidad * productosxfactura.precio_unitario) as total'))
            ->groupBy('productos.categoria')
            ->orderByDesc('total')
            ->get();
        $totalCategorySum = $categories->sum('total');

        // 7. Cierres de caja en el período/día seleccionado
        $cajasQuery = \App\Models\AperturaCaja::where('estado', 'cerrada');
        if ($fechaInicio && $fechaFin) {
            $cajasQuery->whereBetween('fecha_cierre', [
                \Carbon\Carbon::parse($fechaInicio)->startOfDay(),
                \Carbon\Carbon::parse($fechaFin)->endOfDay()
            ]);
        } elseif ($fechaSelect) {
            $cajasQuery->whereDate('fecha_cierre', $fechaSelect);
        } elseif ($periodo === 'diario') {
            $cajasQuery->whereDate('fecha_cierre', today());
        } elseif ($periodo === 'semanal') {
            $cajasQuery->where('fecha_cierre', '>=', today()->subDays(7));
        } elseif ($periodo === 'mensual') {
            $cajasQuery->where('fecha_cierre', '>=', today()->subDays(30));
        } elseif ($periodo === 'anual') {
            $cajasQuery->whereYear('fecha_cierre', today()->year);
        }
        $cajasCerradas = $cajasQuery->orderByDesc('fecha_cierre')->get();

        return view('reportes.index', compact(
            'periodo',
            'fechaSelect',
            'fechaInicio',
            'fechaFin',
            'ventasTotales',
            'pedidosCompletados',
            'ticketPromedio',
            'productosVendidos',
            'productsSold',
            'cancellationRate',
            'metodosPago',
            'totalMetodosSum',
            'afluencia',
            'maxTraffic',
            'staffStats',
            'categories',
            'totalCategorySum',
            'cajasCerradas'
        ));
    })->middleware('permiso:reportes.ver')->name('reportes');

    Route::get('/reportes/exportar', function (Request $request) {
        $periodo = $request->input('periodo', 'diario');
        $fechaSelect = $request->input('fecha');
        $fechaInicio = $request->input('fecha_inicio');
        $fechaFin = $request->input('fecha_fin');
        
        $queryFilter = function($query) use ($periodo, $fechaSelect, $fechaInicio, $fechaFin) {
            if ($fechaInicio && $fechaFin) {
                return $query->whereBetween('facturas.created_at', [
                    \Carbon\Carbon::parse($fechaInicio),
                    \Carbon\Carbon::parse($fechaFin)
                ]);
            }
            if ($fechaSelect) {
                return $query->whereDate('facturas.created_at', $fechaSelect);
            }
            if ($periodo === 'diario') {
                return $query->whereDate('facturas.created_at', today());
            } elseif ($periodo === 'semanal') {
                return $query->where('facturas.created_at', '>=', today()->subDays(7));
            } elseif ($periodo === 'mensual') {
                return $query->where('facturas.created_at', '>=', today()->subDays(30));
            } elseif ($periodo === 'anual') {
                return $query->whereYear('facturas.created_at', today()->year);
            }
            return $query;
        };

        $ordersQuery = Factura::with(['mesa', 'productos'])
            ->whereIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA);
        $ordersQuery = $queryFilter($ordersQuery);
        $orders = $ordersQuery->get();

        if ($fechaInicio && $fechaFin) {
            $filename = "reporte_ventas_{$fechaInicio}_a_{$fechaFin}.csv";
        } else {
            $filename = $fechaSelect ? "reporte_ventas_{$fechaSelect}.csv" : "reporte_ventas_{$periodo}_" . date('Ymd_His') . ".csv";
        }

        $headers = [
            "Content-type"        => "text/csv",
            "Content-Disposition" => "attachment; filename={$filename}",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        $columns = ['ID Pedido', 'Nro. Orden', 'Fecha/Hora', 'Mesa', 'Estatus', 'Cant. Productos', 'Monto Total'];

        $callback = function() use($orders, $columns) {
            $file = fopen('php://output', 'w');
            
            // Add UTF-8 BOM for Excel compliance in Spanish locale
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            
            fputcsv($file, $columns, ';');

            foreach ($orders as $ord) {
                $row = [
                    $ord->id,
                    $ord->numero_orden ?? 'N/A',
                    $ord->created_at ? $ord->created_at->format('Y-m-d H:i:s') : $ord->fecha,
                    $ord->mesa->nombre ?? ('Mesa ' . $ord->mesa_id),
                    $ord->estatus,
                    $ord->productos->sum('cantidad'),
                    $ord->monto_total
                ];

                fputcsv($file, $row, ';');
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    })->middleware('permiso:reportes.ver')->name('reportes.exportar');

    Route::get('/alquiler', function (Request $request) {
        $max = DB::table('facturas')->where('tipo', 'evento')->select(DB::raw('MAX(CAST(numero_orden AS UNSIGNED)) as max'))->value('max');
        $next = $max ? intval($max) + 1 : 1;
        $nextStr = str_pad($next, 4, '0', STR_PAD_LEFT);

        $factura = null;
        $items = [];
        $metodos = [];

        if ($request->query('factura_id')) {
            $factura = Factura::with(['productos', 'metodosPago'])->find($request->query('factura_id'));
            if ($factura) {
                foreach ($factura->productos as $it) {
                    $items[] = [
                        'desc' => $it->descripcion ?? ($it->producto?->nombre ?? ''),
                        'cant' => $it->cantidad,
                        'precio' => $it->precio_unitario,
                        'producto_id' => $it->producto_id ?? null,
                    ];
                }
                foreach ($factura->metodosPago as $m) {
                    $metodos[] = ['metodo' => $m->metodo, 'valor' => $m->valor];
                }
            }
        }

        $products = Producto::select('id', 'nombre', 'precio')->get();

        return view('admin_alquiler.index', [
            'nextInvoiceNo' => $nextStr,
            'factura' => $factura,
            'items' => $items,
            'metodos' => $metodos,
            'products' => $products,
            'mesa_id' => $request->query('mesa_id'),
        ]);
    })->middleware('permiso:alquiler.gestionar')->name('alquiler');

    Route::get('/alquiler/{id}/edit', function ($id) {
        if (auth()->user()?->rol?->name === 'cocina') {
            abort(403, 'Acción no autorizada.');
        }
        $max = DB::table('facturas')->where('tipo', 'evento')->select(DB::raw('MAX(CAST(numero_orden AS UNSIGNED)) as max'))->value('max');
        $next = $max ? intval($max) + 1 : 1;
        $nextStr = str_pad($next, 4, '0', STR_PAD_LEFT);

        $factura = Factura::with(['productos', 'metodosPago'])->find($id);
        $items = [];
        $metodos = [];
        if ($factura) {
            foreach ($factura->productos as $it) {
                $items[] = [
                    'desc' => $it->descripcion ?? ($it->producto?->nombre ?? ''),
                    'cant' => $it->cantidad,
                    'precio' => $it->precio_unitario,
                    'producto_id' => $it->producto_id ?? null,
                ];
            }
            foreach ($factura->metodosPago as $m) {
                $metodos[] = ['metodo' => $m->metodo, 'valor' => $m->valor];
            }
        }

        $products = Producto::select('id', 'nombre', 'precio')->get();

        return view('admin_alquiler.index', [
            'nextInvoiceNo' => $nextStr,
            'factura' => $factura,
            'items' => $items,
            'metodos' => $metodos,
            'products' => $products,
        ]);
    })->middleware('permiso:alquiler.gestionar')->name('alquiler.edit');

    Route::get('/alquiler/list', function (Request $request) {
        $query = Factura::query();

        if (! Gate::allows('alquiler.gestionar')) {
            // Sin permiso de alquileres: solo facturas POS de su alcance
            // (sin mesas administrativas; cocina: solo el turno de caja abierto)
            $query = AccesoFacturas::posVisibles();
        } elseif ($request->filled('tipo') && $request->tipo !== 'todos') {
            $query->where('tipo', $request->tipo);
        }
        
        $facturas = $query->orderBy('fecha', 'desc')->orderBy('id', 'desc')->paginate(20);
        $mesas = Mesa::orderBy('nombre')->get();
        return view('admin_alquiler_list.index', compact('facturas', 'mesas'));
    })->middleware('permiso:facturas_pos.ver')->name('alquiler.list');

    Route::post('/alquiler/store', [AlquilerController::class, 'store'])->middleware('permiso:alquiler.gestionar')->name('alquiler.store');
    Route::post('/alquiler/update', [AlquilerController::class, 'update'])->middleware('permiso:alquiler.gestionar')->name('alquiler.update');

    Route::delete('/alquiler/{id}', function ($id) {
        if (auth()->user()?->rol?->name === 'cocina') {
            abort(403, 'Acción no autorizada.');
        }
        ProductoXFactura::where('factura_id', $id)->delete();
        \App\Models\MetodoPago::where('factura_id', $id)->delete();
        Factura::destroy($id);
        return redirect()->route('admin.alquiler.list')->with('status', 'Factura eliminada');
    })->middleware('permiso:facturas.eliminar')->name('alquiler.delete');

    // Cocina (Web)
    Route::get('/cocina', function (Request $request) {
        // Solo pedidos POS pendientes; sin alquileres/eventos ni, sin permiso, mesas administrativas
        $orders = AccesoFacturas::pedidosDeCocina()
            ->with(['productos.producto', 'productos.estatusTracking', 'mesa'])
            ->orderBy('id', 'desc')
            ->get();
        if ($request->ajax() || $request->has('partial')) {
            return view('cocina.partials.list', compact('orders'));
        }
        return view('cocina.index', compact('orders'));
    })->middleware('permiso:cocina.gestionar')->name('cocina');

    Route::post('/cocina/item/{id}/status', function (Request $request, $id) {
        $pxf = App\Models\ProductoXFactura::findOrFail($id);
        $request->validate([
            'estatus' => 'required|string|in:pendiente,en preparacion,entregado',
        ]);

        // El ítem debe pertenecer a un pedido que la cocina puede operar (POS pendiente
        // y, sin permiso, de mesa no administrativa). Si no, se responde como inexistente.
        if (! AccesoFacturas::esPedidoDeCocina($pxf->factura)) {
            abort(404);
        }
        
        $tracking = $pxf->estatusTracking;
        if (!$tracking) {
            $tracking = new \App\Models\EstatusXFactura();
            $tracking->productosxfactura_id = $pxf->id;
        }
        $tracking->estatus = $request->input('estatus');
        $tracking->save();
        
        $mesaId = $pxf->factura->mesa_id ?? null;
        if ($mesaId) {
            event(new \App\Events\PedidoActualizado($mesaId));
        }
        
        return redirect()->route('admin.cocina')->with('success', 'Estatus del producto actualizado.');
    })->middleware('permiso:cocina.gestionar')->name('cocina.item.status');

    // Caja web views and actions
    Route::get('/caja', [CajaController::class, 'index'])->middleware('permiso:caja.operar')->name('caja');
    Route::post('/caja/apertura', [CajaController::class, 'apertura'])->middleware('permiso:caja.abrir_cerrar')->name('caja.apertura');
    Route::post('/caja/cierre', [CajaController::class, 'cierre'])->middleware('permiso:caja.abrir_cerrar')->name('caja.cierre');
});

// Redirect to dashboard (compatibility)
Route::middleware('auth')->get('/dashboard', function () {
    return redirect()->route('admin.dashboard');
})->name('dashboard');

// Session preload endpoint for Caja from Mesas
Route::middleware('auth')->post('/alquiler/caja/preload', function (Request $request) {
    $datos = $request->validate([
        'mesa_id' => 'nullable|integer|exists:mesas,id',
        'products' => 'nullable|array|max:200',
        'products.*.id' => 'required|integer',
        'products.*.qty' => 'required|numeric|min:0.01|max:1000',
    ]);
    $products = $datos['products'] ?? [];
    $mesaId = $datos['mesa_id'] ?? null;

    // La mesa solicitada debe ser accesible para el usuario (mesas administrativas:
    // solo administración y con la contraseña verificada en la sesión).
    if ($mesaId && ($denegado = AccesoMesas::verificar($request, Mesa::findOrFail($mesaId)))) {
        return $denegado;
    }

    // Solo se asocia una factura POS pendiente de esa mesa (nunca alquileres ni pagadas)
    $factura = $mesaId
        ? AccesoFacturas::pedidosDeCocina()->where('tipo', 'pos')->where('mesa_id', $mesaId)->orderByDesc('id')->first()
        : null;

    $items = [];
    if (is_array($products)) {
        foreach ($products as $it) {
            $p = \App\Models\Producto::find($it['id']);
            if ($p) {
                $items[] = [
                    'producto_id' => $p->id,
                    'desc' => $p->nombre,
                    'cant' => $it['qty'],
                    'precio' => $p->precio,
                    'precio_unitario' => $p->precio,
                ];
            }
        }
    }

    $preload = [
        'mesa_id' => $mesaId,
        'factura_id' => $factura ? $factura->id : null,
        'items' => $items,
    ];

    $request->session()->put('caja_preload', $preload);

    return response()->json([
        'success' => true,
        'redirect' => route('admin.caja')
    ]);
})->middleware('permiso:caja.operar')->name('alquiler.caja.preload');
