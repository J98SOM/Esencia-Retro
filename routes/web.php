<?php

use App\Http\Controllers\AlquilerController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\MesaController;
use App\Http\Controllers\CajaController;
use App\Http\Controllers\DescuentoController;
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
    // Tipo y longitud antes del formato (bail): un correo enorme o que no es texto
    // se rechaza sin llegar a la validación RFC, que es la costosa.
    $credentials = $request->validate([
        'email' => ['bail', 'required', 'string', 'max:255', 'email'],
        'password' => ['bail', 'required', 'string'],
    ]);

    // Límite de intentos: 5 por minuto por email + IP
    $throttleKey = strtolower($credentials['email']).'|'.\App\Support\Seguridad\IpCliente::de($request);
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
})->middleware('throttle:login-ip')->name('login.post');

// Logout Route
Route::post('/logout', function (Request $request) {
    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();
    return redirect()->route('login');
})->name('logout');

// Keep original admin views prefix mapping with Session Authentication
Route::prefix('admin')->name('admin.')->middleware('auth')->group(function () {
    
    // Mesas activas visibles para el usuario (las administrativas solo con permiso), con su
    // último pedido. La usan Dashboard y Mesas, y sus actualizaciones parciales (fase 06).
    $mesasVisibles = fn () => Mesa::activos()->with(['latestFactura.productos.producto'])
        ->when(! Gate::allows('mesas.administrativas'), fn ($q) => $q->where('es_admin', false))
        ->orderByRaw('LENGTH(nombre) ASC')
        ->orderBy('nombre', 'ASC')
        ->get();

    Route::get('/dashboard', function () use ($mesasVisibles) {
        $mesas = $mesasVisibles();
        $pedidosActivos = Factura::whereNotIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA)
            ->count();

        // Ventas del día y producto más vendido son estadísticas financieras del
        // negocio: solo se calculan (y se muestran) con "ventas.consultar".
        $ventasDia = null;
        $topProducto = null;
        $topProductoQty = 0;
        if (Gate::allows('ventas.consultar')) {
            // Misma fuente que el reporte "Diario": ventas POS cobradas hoy. Antes
            // sumaba por la columna "fecha" e incluía alquileres, y el producto
            // más vendido contaba pedidos pendientes y alquileres de todo el historial.
            $reporteHoy = \App\Support\Reportes\ReporteVentas::desdeRequest(new Request(['periodo' => 'diario']));
            $ventasDia = $reporteHoy->ventas() / 100; // solo el total: una consulta (antes el resumen completo, tres)
            $topProductoObj = $reporteHoy->productos()->first();
            $topProducto = $topProductoObj->nombre ?? 'Ninguno';
            $topProductoQty = $topProductoObj ? (int) $topProductoObj->total_qty : 0;
        }
        
        // Count low stock alerts
        $alertasInventario = Inventario::whereRaw('stock_inicial <= stock_minimo')->count();
        $alertas = Inventario::with('producto')
            ->whereRaw('stock_inicial <= stock_minimo')
            ->get();

        $activeCaja = \App\Models\AperturaCaja::where('estado', 'abierta')->first();

        return view('dashboard.index', compact('mesas', 'ventasDia', 'pedidosActivos', 'topProducto', 'topProductoQty', 'alertasInventario', 'alertas', 'activeCaja'));
    })->middleware('permiso:dashboard.ver')->name('dashboard');

    // Fase 06: cuadrícula de mesas del dashboard para la actualización en tiempo real
    // (antes se descargaba el dashboard completo, con sus estadísticas, en cada evento).
    Route::get('/dashboard/mesas', function () use ($mesasVisibles) {
        $mesas = $mesasVisibles();
        $activeCaja = \App\Models\AperturaCaja::where('estado', 'abierta')->first();

        return response()->view('dashboard.partials.mesas', compact('mesas', 'activeCaja'))
            ->header('Cache-Control', 'no-store, private');
    })->middleware('permiso:dashboard.ver')->name('dashboard.mesas');

    // CRUD de Productos (Web)
    Route::get('/productos', function () {
        $productos = Producto::activos()->orderBy('nombre')->get();
        $archivados = Producto::archivados()->orderBy('nombre')->get();
        $disponiblesParaPetaco = Producto::activos()->whereRaw("LOWER(categoria) != 'petaco'")->orderBy('nombre')->get(['id', 'nombre', 'precio']);
        $categorias = Producto::select('categoria')
            ->distinct()
            ->whereNotNull('categoria')
            ->pluck('categoria')
            ->filter(fn($c) => strtolower(trim($c)) !== 'petaco' && trim($c) !== '')
            ->values();
            
        return view('productos.index', compact('productos', 'archivados', 'disponiblesParaPetaco', 'categorias'));
    })->middleware('permiso:productos.administrar')->name('productos');

    // Validación única de productos (web y API): App\Support\Catalogo\ValidacionProducto
    $datosProducto = function (Request $request, ?Producto $producto = null) {
        $data = $request->validate(\App\Support\Catalogo\ValidacionProducto::reglas() + [
            'nueva_categoria' => 'nullable|string|max:255',
            'imagen' => 'nullable|image|max:2048',
        ]);
        $data['precio'] = \App\Support\Catalogo\ValidacionProducto::precio($data['precio']);

        // Manejar categoría personalizada si seleccionó "otra"
        if ($data['categoria'] === 'otra' && !empty($data['nueva_categoria'])) {
            $data['categoria'] = trim($data['nueva_categoria']);
        }
        unset($data['nueva_categoria']);
        if ($producto) {
            \App\Support\Catalogo\ValidacionProducto::verificarCambioCategoria($producto, $data['categoria']);
        }

        return $data;
    };

    Route::post('/productos', function (Request $request) use ($datosProducto) {
        $data = $datosProducto($request);

        if ($request->hasFile('imagen')) {
            $uploaded = CloudinaryHelper::upload($request->file('imagen'));
            $data['imagen_url'] = $uploaded['secure_url'];
            $data['imagen_public_id'] = $uploaded['public_id'];
        }

        Producto::create($data);

        return redirect()->route('admin.productos')->with('success', 'Producto creado correctamente.');
    })->middleware('permiso:productos.administrar')->name('productos.store');

    Route::post('/productos/{id}', function (Request $request, $id) use ($datosProducto) {
        $producto = Producto::findOrFail($id);
        $data = $datosProducto($request, $producto);

        if ($request->hasFile('imagen')) {
            CloudinaryHelper::deleteProductImage($producto);
            $uploaded = CloudinaryHelper::upload($request->file('imagen'));
            $data['imagen_url'] = $uploaded['secure_url'];
            $data['imagen_public_id'] = $uploaded['public_id'];
        }

        $producto->update($data);

        return redirect()->route('admin.productos')->with('success', 'Producto actualizado correctamente.');
    })->middleware('permiso:productos.administrar')->name('productos.update');

    // Con historial (ventas, petacos, movimientos) se archiva; sin historial se elimina
    Route::post('/productos/{id}/delete', function ($id) {
        $producto = Producto::findOrFail($id);
        $resultado = \App\Support\Catalogo\Catalogo::eliminarProducto($producto->id);
        if ($resultado === \App\Support\Catalogo\Catalogo::ELIMINADO) {
            CloudinaryHelper::deleteProductImage($producto);
        }
        return redirect()->route('admin.productos')->with('success', \App\Support\Catalogo\Catalogo::mensaje($resultado, 'producto'));
    })->middleware('permiso:productos.administrar')->name('productos.delete');

    Route::post('/productos/{id}/restaurar', function ($id) {
        \App\Support\Catalogo\Catalogo::restaurar(Producto::class, (int) $id);
        return redirect()->route('admin.productos')->with('success', 'Producto restaurado: vuelve a estar disponible para la venta.');
    })->middleware('permiso:productos.administrar')->name('productos.restaurar');

    // CRUD de Inventario (Web). Toda variación de stock es un movimiento registrado
    // (App\Support\Inventario\Existencias / Insumos), nunca una sobrescritura.
    Route::get('/inventario', function () {
        $inventarios = Inventario::activos()->with('producto')->orderBy('nombre')->get();
        $archivados = Inventario::archivados()->orderBy('nombre')->get();
        $productos = Producto::activos()->orderBy('nombre')->get();
        $alertasInventario = Inventario::activos()->whereRaw('stock_inicial <= stock_minimo')->count();
        $movimientosRecientes = DB::table('movimientos_inventario')
            ->join('inventarios', 'inventarios.id', '=', 'movimientos_inventario.inventario_id')
            ->leftJoin('users', 'users.id', '=', 'movimientos_inventario.user_id')
            ->orderByDesc('movimientos_inventario.id')->limit(15)
            ->get(['movimientos_inventario.*', 'inventarios.nombre as insumo', 'inventarios.unidad_medida', 'users.name as usuario']);
        $conciliacionesPendientes = DB::table('conciliaciones_inventario')->where('estado', 'pendiente')->count();
        return view('inventario.index', compact('inventarios', 'archivados', 'productos', 'alertasInventario', 'movimientosRecientes', 'conciliacionesPendientes'));
    })->middleware('permiso:inventario.administrar')->name('inventario');

    Route::post('/inventario', function (Request $request) {
        \App\Support\Inventario\Insumos::crear($request);
        return redirect()->route('admin.inventario')->with('success', 'Insumo creado correctamente; su stock inicial quedó registrado en el historial.');
    })->middleware('permiso:inventario.administrar')->name('inventario.store');

    Route::post('/inventario/{id}', function (Request $request, $id) {
        \App\Support\Inventario\Insumos::actualizar($request, Inventario::findOrFail($id));
        return redirect()->route('admin.inventario')->with('success', 'Insumo actualizado correctamente.');
    })->middleware('permiso:inventario.administrar')->name('inventario.update');

    // Entrada de mercancía, salida manual o corrección por conteo físico
    Route::post('/inventario/{id}/ajuste', function (Request $request, $id) {
        $insumo = Inventario::findOrFail($id);
        $ajuste = \App\Support\Inventario\Insumos::ajustar($request, $insumo);
        return redirect()->route('admin.inventario')->with('success', "Ajuste registrado en {$insumo->nombre}: stock {$ajuste['anterior']} → {$ajuste['resultante']}.");
    })->middleware('permiso:inventario.administrar')->name('inventario.ajuste');

    Route::get('/inventario/{id}/movimientos', function ($id) {
        $insumo = Inventario::with('producto')->findOrFail($id);
        $movimientos = \App\Support\Inventario\Insumos::movimientos($insumo->id, 300);
        return view('inventario.movimientos', compact('insumo', 'movimientos'));
    })->middleware('permiso:inventario.administrar')->name('inventario.movimientos');

    // Con movimientos registrados se archiva (se necesita para devolver existencias)
    Route::post('/inventario/{id}/delete', function ($id) {
        $resultado = \App\Support\Catalogo\Catalogo::eliminarInsumo((int) Inventario::findOrFail($id)->id);
        return redirect()->route('admin.inventario')->with('success', \App\Support\Catalogo\Catalogo::mensaje($resultado, 'insumo'));
    })->middleware('permiso:inventario.administrar')->name('inventario.delete');

    Route::post('/inventario/{id}/restaurar', function ($id) {
        \App\Support\Catalogo\Catalogo::restaurar(Inventario::class, (int) $id);
        return redirect()->route('admin.inventario')->with('success', 'Insumo restaurado.');
    })->middleware('permiso:inventario.administrar')->name('inventario.restaurar');

    // CRUD de Mesas (Web)
    Route::get('/mesas', function () use ($mesasVisibles) {
        $mesas = $mesasVisibles();
        $mesasArchivadas = Gate::allows('mesas.administrar') ? Mesa::archivados()->orderBy('nombre')->get() : collect();
        $activeCaja = \App\Models\AperturaCaja::where('estado', 'abierta')->exists();
        return view('admin_mesas.index', compact('mesas', 'mesasArchivadas', 'activeCaja'));
    })->middleware('permiso:mesas.ver')->name('mesas');

    // Fase 06: filtros y cuadrícula de Mesas para la actualización en tiempo real
    // (antes se descargaba la página completa en cada evento).
    Route::get('/mesas/secciones', function () use ($mesasVisibles) {
        $mesas = $mesasVisibles();
        $activeCaja = \App\Models\AperturaCaja::where('estado', 'abierta')->exists();

        return response()->view('admin_mesas.secciones', compact('mesas', 'activeCaja'))
            ->header('Cache-Control', 'no-store, private');
    })->middleware('permiso:mesas.ver')->name('mesas.secciones');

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

    // Con pedido pendiente: rechazado. Con historial: se archiva. Sin historial: se elimina.
    Route::post('/mesas/{id}/delete', function ($id) {
        $resultado = \App\Support\Catalogo\Catalogo::eliminarMesa((int) Mesa::findOrFail($id)->id);
        return redirect()->route('admin.mesas')->with('success', \App\Support\Catalogo\Catalogo::mensaje($resultado, 'mesa', true));
    })->middleware('permiso:mesas.administrar')->name('mesas.delete');

    Route::post('/mesas/{id}/restaurar', function ($id) {
        \App\Support\Catalogo\Catalogo::restaurar(Mesa::class, (int) $id);
        return redirect()->route('admin.mesas')->with('success', 'Mesa restaurada.');
    })->middleware('permiso:mesas.administrar')->name('mesas.restaurar');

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
    $datosPedido = function (Mesa $mesa, bool $conMenu = true) {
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
            'resumenDescuentos' => $factura && ! $mesa->es_admin ? \App\Support\Descuentos\PreciosPromocionales::resumen($items) : null,
            // Clave de idempotencia de la próxima adición (se renueva en cada render)
            'claveAgregar' => (string) Str::uuid(),
            // Menú del modal «Agregar productos» (pedido.partials.modal-menu). Antes lo cargaba el
            // layout en todas las páginas; solo se usa aquí. Precio de hoy informativo: el servidor
            // lo vuelve a calcular al registrar cada unidad.
        ] + ($conMenu ? [
            'menuProductos' => $menu = Producto::activos()->orderBy('nombre')->get(),
            'preciosMenu' => \App\Support\Descuentos\PreciosPromocionales::resolver($menu),
        ] : []);
    };

    // Fase 06: las respuestas de agregar o modificar productos devuelven solo las secciones que
    // actualiza la pantalla (pedido.secciones), no la página completa con el layout y el menú.
    $renderPedidoHtml = function ($mesaId) use ($datosPedido) {
        return view('pedido.secciones', $datosPedido(Mesa::findOrFail($mesaId), false))->render();
    };

    // Mesas libres para el modal «Nueva orden» (se pide al abrir el modal). Mismas reglas que
    // tenía el layout: activas, sin pedidos sin pagar, y las administrativas solo con permiso.
    Route::get('/nueva-orden/mesas', function () {
        $freeMesas = Mesa::activos()
            ->whereDoesntHave('facturas', fn ($q) => $q->whereNotIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA))
            ->when(! Gate::allows('mesas.administrativas'), fn ($q) => $q->where('es_admin', false))
            ->orderBy('nombre')->get();
        $hasActiveCaja = \App\Models\AperturaCaja::where('estado', 'abierta')->exists();

        return response()->view('layouts.partials.mesas-libres', compact('freeMesas', 'hasActiveCaja'))
            ->header('Cache-Control', 'no-store, private');
    })->middleware('permiso:pedidos.gestionar')->name('nueva_orden.mesas');

    Route::get('/mesas/{id}/pedido', function ($id) use ($datosPedido) {
        if (! TurnoCaja::actual()) {
            return redirect()->route('admin.mesas')->with('error', 'La caja se encuentra cerrada. Debes abrir caja para gestionar pedidos.');
        }
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) { return $denegado; }

        return view('pedido.index', $datosPedido($mesa));
    })->middleware('permiso:pedidos.gestionar')->name('pedido');

    // Fase 06: secciones del pedido para la actualización en tiempo real (antes se descargaba
    // la página completa). Mismos permisos y comprobaciones que la pantalla; con la caja
    // cerrada responde 409 y la pantalla conserva lo que muestra.
    Route::get('/mesas/{id}/pedido/secciones', function ($id) use ($renderPedidoHtml) {
        if (! TurnoCaja::actual()) {
            return response('', 409)->header('Cache-Control', 'no-store, private');
        }
        $mesa = Mesa::findOrFail($id);
        if ($denegado = AccesoMesas::verificar(request(), $mesa)) { return $denegado; }

        return response($renderPedidoHtml($mesa->id))->header('Cache-Control', 'no-store, private');
    })->middleware('permiso:pedidos.gestionar')->name('pedido.secciones');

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
            return response()->json(['success' => true, 'repetida' => $repetida, 'html' => $renderPedidoHtml($id), 'message' => $mensaje]);
        }
        return redirect()->route('admin.pedido', ['id' => $id])->with('success', $mensaje);
    })->middleware('permiso:pedidos.gestionar')->name('pedido.add');

    /*
     * Modificaciones del pedido de una mesa (retirar ítem, cambiar cantidad,
     * cambiar bebidas de un petaco). Cada una es atómica:
     *   turno abierto (compartido) -> mesa -> factura -> ítem -> inventario.
     * Dos trabajadores sobre el mismo pedido se ordenan por el bloqueo de la
     * mesa; si el ítem ya no existe o la factura se cobró mientras tanto, se
     * rechaza sin cambios. Las facturas pagadas no se modifican (ningún rol).
     */
    $modificarPedido = function (Request $request, $mesaId, $itemId, Closure $cambio, string $tipoEvento) use ($renderPedidoHtml) {
        $mesa = Mesa::findOrFail($mesaId);
        $item = ProductoXFactura::findOrFail($itemId);
        if ($denegado = AccesoMesas::verificar($request, $mesa)) { return $denegado; }
        if ((int) optional($item->factura)->mesa_id !== (int) $mesa->id) { abort(404); } // el ítem debe pertenecer a la mesa de la URL
        if (! AccesoFacturas::puedeModificar($item->factura)) { return AutorizarPermiso::denegar($request, AccesoFacturas::MENSAJE_PAGADA); }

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
            return response()->json(['success' => true, 'html' => $renderPedidoHtml($mesaId), 'message' => $resultado['mensaje']]);
        }
        return redirect()->route('admin.pedido', ['id' => $mesaId])->with('success', $resultado['mensaje']);
    };

    $nombreItem = fn (ProductoXFactura $item) => $item->producto ? $item->producto->nombre : ($item->descripcion ?? 'Producto');

    Route::delete('/mesas/{mesaId}/pedido/item/{itemId}', function (Request $request, $mesaId, $itemId) use ($modificarPedido, $nombreItem) {
        return $modificarPedido($request, $mesaId, $itemId, function (ProductoXFactura $item) use ($nombreItem) {
            $nombre = $nombreItem($item);
            // Un petaco en preparación o entregado no se elimina (anulación formal: etapa 05.4)
            \App\Support\Ventas\EdicionPetaco::exigirComposicionEditable($item, 'eliminar');
            $item->delete(); // el observer devuelve exactamente lo descontado

            return ['mensaje' => 'Producto eliminado.', 'evento' => "Se quitó {$nombre} de :mesa"];
        }, 'eliminado');
    })->middleware('permiso:pedidos.gestionar')->name('pedido.delete_item');

    Route::post('/mesas/{mesaId}/pedido/item/{itemId}/update', function (Request $request, $mesaId, $itemId) use ($modificarPedido, $nombreItem) {
        $cantidad = $request->input('cantidad', 1);
        if (! (is_int($cantidad) || (is_string($cantidad) && preg_match('/^-?\d{1,9}$/', trim($cantidad))))) {
            throw \Illuminate\Validation\ValidationException::withMessages(['cantidad' => 'La cantidad debe ser un número entero.']);
        }
        $cantidad = (int) $cantidad;
        if ($cantidad > PedidoPos::MAX_CANTIDAD) {
            throw \Illuminate\Validation\ValidationException::withMessages(['cantidad' => 'La cantidad máxima por producto es '.PedidoPos::MAX_CANTIDAD.'.']);
        }

        // Precio informado para las unidades nuevas (opcional, solo para detectar cambios)
        $precioEsperado = $request->filled('precio_esperado') ? \App\Support\Dinero::aCentavos($request->input('precio_esperado'), 'precio esperado') : null;

        return $modificarPedido($request, $mesaId, $itemId, function (ProductoXFactura $item, Factura $factura, Mesa $mesa) use ($cantidad, $nombreItem, $precioEsperado) {
            $nombre = $nombreItem($item);
            if ($cantidad < (int) round((float) $item->getRawOriginal('cantidad'))) {
                // Un petaco en preparación o entregado no se disminuye ni se elimina
                \App\Support\Ventas\EdicionPetaco::exigirComposicionEditable($item, $cantidad <= 0 ? 'eliminar' : 'disminuir la cantidad de petacos');
            }
            if ($cantidad <= 0) {
                $item->delete();

                return ['mensaje' => 'Producto eliminado.', 'evento' => "Se quitó {$nombre} de :mesa"];
            }

            $actual = (int) round((float) $item->getRawOriginal('cantidad'));
            if ($cantidad > $actual) {
                // Aumento: si la línea ya está en preparación o entregada, las unidades
                // nuevas forman un ítem PENDIENTE aparte (no se marcan como preparadas)
                $estabaPendiente = PedidoPos::estadoPreparacion($item) === \App\Support\Cocina\PedidosCocina::PENDIENTE;
                $destino = PedidoPos::aumentar($item, $factura, $mesa, $cantidad - $actual, $precioEsperado);
                if ((int) $destino->id !== (int) $item->id) {
                    $nuevas = $cantidad - $actual;

                    return ['mensaje' => $estabaPendiente
                        ? "Se agregaron {$nuevas} unidades nuevas en una línea pendiente aparte, a "
                            .\App\Support\Descuentos\PrecioComercial::desdeLinea($destino)->descripcion().' c/u (precio vigente); las unidades ya registradas conservan su precio.'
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
    })->middleware('permiso:pedidos.gestionar')->name('pedido.update_item');

    /*
     * Bebidas de un petaco ya pedido (y, opcionalmente, la cantidad de petacos).
     * Edición incremental por identificadores persistentes de cada bebida
     * (App\Support\Ventas\EdicionPetaco): solo se mueve inventario por las
     * diferencias; exige la versión de la composición que se estaba viendo.
     */
    Route::post('/mesas/{mesaId}/pedido/item/{itemId}/petaco-items', function (Request $request, $mesaId, $itemId) use ($modificarPedido) {
        $filas = \App\Support\Ventas\EdicionPetaco::validarFormato($request->input('components', []));
        $version = $request->input('version'); // se valida después de los permisos (EdicionPetaco::aplicar)
        $version = is_string($version) ? $version : null;
        $cantidad = $request->input('cantidad');
        if ($cantidad !== null && $cantidad !== '') {
            if (! (is_int($cantidad) || (is_string($cantidad) && preg_match('/^\d{1,9}$/', trim($cantidad)))) || (int) $cantidad < 1 || (int) $cantidad > PedidoPos::MAX_CANTIDAD) {
                throw \Illuminate\Validation\ValidationException::withMessages(['cantidad' => 'La cantidad de petacos debe estar entre 1 y '.PedidoPos::MAX_CANTIDAD.'. Para quitar el petaco usa el botón de eliminar.']);
            }
            $cantidad = (int) $cantidad;
        } else {
            $cantidad = null;
        }

        return $modificarPedido($request, $mesaId, $itemId, function (ProductoXFactura $item, Factura $factura, Mesa $mesa) use ($filas, $version, $cantidad) {
            $tieneBebidas = \App\Models\PetacoProducto::where('productosxfactura_id', $item->id)->exists();
            if (! $tieneBebidas && (! $item->producto || ! $item->producto->esPetaco())) {
                throw new OperacionRechazada('Solo los petacos tienen bebidas configurables.');
            }
            $r = \App\Support\Ventas\EdicionPetaco::aplicar($item, $factura, $mesa, $filas, $version, $cantidad);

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
            'resumenDescuentos' => $mesa->es_admin ? null : \App\Support\Descuentos\PreciosPromocionales::resumen($factura->productos),
            'servicio' => 0,
            'total' => $totalCentavos / 100,
            // El formulario identifica explícitamente la factura y el total que el
            // cajero ve; la clave hace idempotente el envío (doble clic/reenvío).
            'totalEsperado' => Dinero::aDecimal($totalCentavos),
            'claveCobro' => (string) Str::uuid(),
            // Turno y contenido exacto del pedido que el cajero está viendo
            'turnoId' => TurnoCaja::actual()?->id,
            'huellaPedido' => PedidoPos::huella($factura),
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
            'turno_id' => 'nullable|integer|min:1',
            'huella_pedido' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'monto_efectivo' => 'nullable',
            'monto_tarjeta' => 'nullable',
            'monto_qr' => 'nullable',
        ]);
        $pagos = CobroPos::pagosDesdeMontos($datos['monto_efectivo'] ?? 0, $datos['monto_tarjeta'] ?? 0, $datos['monto_qr'] ?? 0);
        $totalEsperado = isset($datos['total_esperado']) && $datos['total_esperado'] !== ''
            ? Dinero::aCentavos($datos['total_esperado'], 'total esperado') : null;
        $facturaId = (int) $datos['factura_id'];
        $cajero = $request->user();
        $turnoEsperado = isset($datos['turno_id']) ? (int) $datos['turno_id'] : null;
        $huellaPedido = $datos['huella_pedido'] ?? null;

        $resultado = Idempotencia::ejecutar(
            'cobro_mesa',
            $datos['idempotency_key'],
            [(int) $mesa->id, $facturaId, $pagos, $totalEsperado, $turnoEsperado, $huellaPedido],
            function () use ($mesa, $facturaId, $pagos, $totalEsperado, $cajero, $urlCobro, $turnoEsperado, $huellaPedido) {
                $turno = TurnoCaja::paraOperar(route('admin.mesas'));
                // Un formulario abierto en un turno anterior no cobra en el turno actual sin revisión
                if ($turnoEsperado !== null && (int) $turno->id !== $turnoEsperado) {
                    throw OperacionRechazada::conflicto('El turno de caja cambió desde que abriste el cobro (turno #'.$turnoEsperado.'; ahora está abierto el turno #'.$turno->id.'). No se registró el cobro: revisa el pedido y cóbralo de nuevo.', $urlCobro)->conCodigo('turno_cambiado');
                }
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
                    throw OperacionRechazada::conflicto('El total del pedido cambió desde que abriste el cobro. Revisa el nuevo total antes de cobrar.', $urlCobro)->conCodigo('pedido_cambiado');
                }
                // Mismo total pero distinto contenido (p. ej. otras bebidas en un petaco)
                if ($huellaPedido !== null && ! hash_equals(PedidoPos::huella($factura), $huellaPedido)) {
                    throw OperacionRechazada::conflicto('Los productos del pedido cambiaron desde que abriste el cobro. Revisa el pedido actualizado antes de cobrar; no se registró el cobro.', $urlCobro)->conCodigo('pedido_cambiado');
                }

                $cobro = CobroPos::cobrar($factura, $mesaBloqueada, $turno, $cajero, $pagos, 'pagado');

                return ['factura_id' => $factura->id, 'total' => $cobro['total'], 'cambio' => $cobro['cambio']];
            }
        );
        $datosCobro = $resultado['datos'];

        if (! $resultado['repetida']) {
            Notificar::pedido((int) $id, null, 'cobrado'); // la cocina retira el pedido sin aviso sonoro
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
        $factura = Factura::with(['productos.producto', 'productos.petacoItems.producto', 'metodosPago', 'mesa'])->findOrFail($id);

        // Sin permiso de alquileres solo se ven recibos POS dentro del alcance del
        // usuario (sin mesas administrativas; cocina: solo el turno de caja abierto)
        if (! Gate::allows('alquiler.gestionar') && ! AccesoFacturas::esVisible($factura)) {
            return AutorizarPermiso::denegar(request(), 'No tienes permisos para ver esta factura.');
        }

        return view('pos_receipt.index', compact('factura'));
    })->middleware('permiso:facturas_pos.ver')->name('pos.receipt');

    // CRUD de Usuarios (Web)
    Route::get('/users', function () {
        $users = User::with('rol')->get(); // la vista usa $u->rol (antes se precargaba 'role' y había una consulta por usuario)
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

    /*
     * Reportes de ventas (etapa 04): todas las cifras salen de
     * App\Support\Reportes\ReporteVentas, la misma fuente que el dashboard y el
     * CSV. Ventas POS por fecha de cobro (o turno), métodos de pago netos de
     * cambio, alquileres aparte y personal según los datos registrados.
     */
    Route::get('/reportes', function (Request $request) {
        $reporte = \App\Support\Reportes\ReporteVentas::desdeRequest($request);
        $resumen = $reporte->resumen();
        $pesos = fn (int $centavos) => $centavos / 100;

        $productsSold = $reporte->productos();
        $categories = $reporte->categorias();
        $afluencia = $reporte->afluencia();

        return view('reportes.index', [
            'periodo' => $reporte->periodo,
            'fechaSelect' => $request->input('fecha'),
            'fechaInicio' => $request->input('fecha_inicio'),
            'fechaFin' => $request->input('fecha_fin'),
            'turnoId' => $reporte->turno?->id,
            'etiquetaFiltro' => $reporte->etiqueta,
            'parametrosFiltro' => \App\Support\Reportes\ReporteVentas::parametros($request),
            'turnosRecientes' => \App\Models\AperturaCaja::orderByDesc('id')->limit(30)->get(['id', 'fecha_apertura', 'fecha_cierre', 'estado']),
            'ventasTotales' => $pesos($resumen['ventas']),
            'pedidosCompletados' => $resumen['pedidos'],
            'ticketPromedio' => $pesos($resumen['ticket_promedio']),
            'productosVendidos' => $resumen['productos'],
            'productsSold' => $productsSold,
            'metodosPago' => [
                'efectivo_recibido' => $pesos($resumen['efectivo_recibido']),
                'cambio' => $pesos($resumen['cambio']),
                'efectivo' => $pesos($resumen['efectivo_neto']),
                'tarjeta' => $pesos($resumen['tarjeta']),
                'qr' => $pesos($resumen['qr']),
            ],
            'totalMetodosSum' => $pesos($resumen['total_metodos']),
            'alquileres' => $reporte->alquileres(),
            'afluencia' => $afluencia,
            'maxTraffic' => max($afluencia),
            'personal' => $reporte->personal(),
            'categories' => $categories,
            'totalCategorySum' => $categories->sum('total'),
            'cajasCerradas' => $reporte->cierres(),
            'calidadDatos' => $reporte->calidadDatos(),
            'descuentos' => $reporte->descuentos(),
        ]);
    })->middleware('permiso:reportes.ver')->name('reportes');

    Route::get('/reportes/exportar', function (Request $request) {
        $reporte = \App\Support\Reportes\ReporteVentas::desdeRequest($request);
        $R = \App\Support\Reportes\ReporteVentas::class;

        // Exportación por lotes (etapa 05.4): antes se cargaban en memoria todas las facturas,
        // pagos e inconsistencias del periodo (~150 MB por un año de 40.000 facturas, por encima
        // del límite habitual de PHP). Ahora se obtiene la lista ordenada de ids y cada lote de
        // LOTE facturas trae sus filas, cantidades, descuentos, pagos y observaciones. Mismo
        // contenido y mismo orden (FECHA_SQL, id).
        // Todo se lee en UNA transacción de solo lectura con instantánea consistente
        // (REPEATABLE READ): un cobro simultáneo no puede duplicar ni omitir filas entre lotes.
        $LOTE = 1000;
        if (DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'); // solo la próxima transacción
        }
        DB::beginTransaction();
        $instantanea = (object) ['abierta' => true];
        try {
            $ids = $reporte->facturas()
                ->orderBy(DB::raw($R::FECHA_SQL))
                ->orderBy('facturas.id')
                ->pluck('facturas.id')
                ->map(fn ($id) => (int) $id)
                ->all();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $lote = function (array $idsLote) use ($reporte) {
            // Los ids salieron del filtro en esta misma instantánea: se buscan por clave primaria
            $filas = $reporte->facturasPorId($idsLote)
                ->leftJoin('mesas', 'mesas.id', '=', 'facturas.mesa_id')
                ->leftJoin('users as tomador', 'tomador.id', '=', 'facturas.creado_por')
                ->leftJoin('users as cajero', 'cajero.id', '=', 'facturas.cobrado_por')
                ->select('facturas.*', 'mesas.nombre as mesa_nombre', 'tomador.name as tomado_por', 'cajero.name as cobrado_por_nombre')
                ->get()
                ->keyBy('id');
            $cantidades = ProductoXFactura::whereIn('factura_id', $idsLote)->groupBy('factura_id')->selectRaw('factura_id, SUM(cantidad) as total')->pluck('total', 'factura_id');
            // Descuentos comerciales registrados por factura (etapa 05.3.1; las anteriores no tienen)
            $descuentos = ProductoXFactura::whereIn('factura_id', $idsLote)->whereNotNull('promocion_id')->groupBy('factura_id')
                ->selectRaw('factura_id, SUM(cantidad * descuento_unitario) as total')->pluck('total', 'factura_id');
            $pagos = [];
            foreach (DB::table('metodos_pago')->whereIn('factura_id', $idsLote)->orderBy('id')->get(['factura_id', 'metodo', 'valor']) as $pago) {
                $metodo = \App\Support\Caja\MetodosPago::clasificar($pago->metodo);
                $pagos[$pago->factura_id][$metodo] = ($pagos[$pago->factura_id][$metodo] ?? 0) + \App\Support\Dinero::desdeBaseDeDatos($pago->valor);
            }

            return [$filas, $cantidades, $descuentos, $pagos, $reporte->inconsistenciasDe($idsLote)];
        };

        $sufijo = match ($reporte->periodo) {
            'turno' => 'turno_'.$reporte->turno->id,
            'rango' => $reporte->desde->format('Ymd_Hi').'_a_'.$reporte->hasta->format('Ymd_Hi'),
            'fecha' => $reporte->desde->format('Y-m-d'),
            default => $reporte->periodo.'_'.now()->format('Ymd_His'),
        };

        $headers = [
            'Content-type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=reporte_ventas_{$sufijo}.csv",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        // Las fechas estimadas (históricas sin fecha de cobro) se identifican como tales
        $columnas = ['ID Pedido', 'Nro. Orden', 'Creado', 'Cobrado', 'Fecha de referencia', 'Origen de la fecha', 'Turno de caja', 'Mesa', 'Estatus', 'Cant. Productos',
            'Monto Total', 'Efectivo recibido', 'Cambio', 'Efectivo neto', 'Tarjeta', 'QR', 'Tomado por', 'Cobrado por', 'Observaciones',
            // Etapa 05.3.1 (al final para no mover las columnas existentes)
            'Subtotal antes de descuentos', 'Descuentos'];
        $callback = function () use ($ids, $lote, $LOTE, $columnas, $R, $instantanea) {
          try {
            $file = fopen('php://output', 'w');
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF)); // BOM UTF-8 para Excel
            fputcsv($file, $columnas, ';');

            $dec = fn (int $c) => \App\Support\Dinero::aDecimal($c);
            foreach (array_chunk($ids, $LOTE) as $idsLote) {
              [$facturas, $cantidades, $descuentosPorFactura, $pagos, $inconsistencias] = $lote($idsLote);
              foreach ($idsLote as $idFactura) {
                $f = $facturas[$idFactura];
                $p = $pagos[$f->id] ?? [];
                $efectivo = $p['efectivo'] ?? 0;
                $cambio = \App\Support\Dinero::desdeBaseDeDatos($f->cambio);
                fputcsv($file, array_map([$R, 'celdaCsv'], [
                    $f->id,
                    $f->numero_orden ?? 'N/A',
                    $R::fechaODato($f->created_at),
                    $R::fechaODato($f->pagada_at),
                    $R::fechaReferencia($f),
                    $R::origenFecha($f),
                    $f->apertura_caja_id ? '#'.$f->apertura_caja_id : $R::NO_DISPONIBLE,
                    $f->mesa_nombre ?? ($f->mesa_id ? 'Mesa '.$f->mesa_id : 'Venta directa'),
                    $f->estatus,
                    (int) ($cantidades[$f->id] ?? 0),
                    $dec(\App\Support\Dinero::desdeBaseDeDatos($f->monto_total)),
                    $dec($efectivo),
                    $dec($cambio),
                    $dec($efectivo - $cambio),
                    $dec($p['tarjeta'] ?? 0),
                    $dec($p['qr'] ?? 0),
                    $f->tomado_por ?? $R::NO_DISPONIBLE,
                    $f->cobrado_por_nombre ?? $R::NO_DISPONIBLE,
                    $inconsistencias[$f->id] ?? '',
                    $dec(\App\Support\Dinero::desdeBaseDeDatos($f->monto_total) + \App\Support\Dinero::desdeBaseDeDatos($descuentosPorFactura[$f->id] ?? '0')),
                    $dec(\App\Support\Dinero::desdeBaseDeDatos($descuentosPorFactura[$f->id] ?? '0')),
                ]), ';');
              }
              flush();
            }

            fclose($file);
            DB::commit();
            $instantanea->abierta = false;
          } finally {
            if ($instantanea->abierta) {
                $instantanea->abierta = false;
                DB::rollBack(); // solo lectura: cerrar la instantánea también si algo falló
            }
          }
        };

        return response()->stream($callback, 200, $headers);
    })->middleware('permiso:reportes.ver')->name('reportes.exportar');

    // Descuentos programados (etapa 05.3.1): solo administración. Las ventas aplican
    // los precios vigentes con App\Support\Descuentos\PreciosPromocionales.
    Route::middleware('permiso:descuentos.administrar')->group(function () {
        Route::get('/descuentos', [DescuentoController::class, 'index'])->name('descuentos');
        Route::post('/descuentos', [DescuentoController::class, 'store'])->name('descuentos.store');
        Route::post('/descuentos/vista-previa', [DescuentoController::class, 'vistaPrevia'])->name('descuentos.vista_previa');
        Route::get('/descuentos/productos', [DescuentoController::class, 'buscarProductos'])->name('descuentos.productos');
        Route::post('/descuentos/{id}', [DescuentoController::class, 'update'])->whereNumber('id')->name('descuentos.update');
        Route::post('/descuentos/{id}/estado', [DescuentoController::class, 'estado'])->whereNumber('id')->name('descuentos.estado');
        Route::post('/descuentos/{id}/archivar', [DescuentoController::class, 'archivar'])->whereNumber('id')->name('descuentos.archivar');
    });
    // Precios vigentes (con promoción) para registrar pedidos y ventas: los tres roles
    Route::get('/precios-vigentes', [DescuentoController::class, 'preciosVigentes'])->middleware('permiso:productos.consultar')->name('precios_vigentes');

    // Alquileres (solo facturas tipo "evento"; ver AlquilerController)
    Route::middleware('permiso:alquiler.gestionar')->group(function () {
        Route::get('/alquiler', [AlquilerController::class, 'formulario'])->name('alquiler');
        Route::get('/alquiler/{id}/edit', [AlquilerController::class, 'formulario'])->whereNumber('id')->name('alquiler.edit');
        Route::get('/alquiler/{id}/imprimir', [AlquilerController::class, 'imprimir'])->whereNumber('id')->name('alquiler.imprimir');
        Route::get('/alquiler/{id}/pdf', [AlquilerController::class, 'pdf'])->whereNumber('id')->name('alquiler.pdf');
        Route::post('/alquiler/{id}/pagos', [AlquilerController::class, 'registrarPago'])->whereNumber('id')->name('alquiler.pagos');
    });
    Route::get('/alquiler/list', function (Request $request) {
        $query = Factura::query();

        if (! Gate::allows('alquiler.gestionar')) {
            // Sin permiso de alquileres: solo facturas POS de su alcance
            // (sin mesas administrativas; cocina: solo el turno de caja abierto)
            $query = AccesoFacturas::posVisibles();
        } elseif ($request->filled('tipo') && $request->tipo !== 'todos') {
            $query->where('tipo', $request->tipo);
        }
        
        $query->select('facturas.*');
        if (Gate::allows('alquiler.gestionar')) {
            // Estado de pago de los alquileres (derivado de los pagos registrados)
            \App\Support\Alquiler\CuentaAlquiler::conResumen($query);
        }
        $facturas = $query->orderBy('fecha', 'desc')->orderBy('id', 'desc')->paginate(20)->withQueryString();
        $mesas = Mesa::orderBy('nombre')->get();
        return view('admin_alquiler_list.index', compact('facturas', 'mesas'));
    })->middleware('permiso:facturas_pos.ver')->name('alquiler.list');

    Route::post('/alquiler/store', [AlquilerController::class, 'store'])->middleware('permiso:alquiler.gestionar')->name('alquiler.store');
    Route::post('/alquiler/update', [AlquilerController::class, 'update'])->middleware('permiso:alquiler.gestionar')->name('alquiler.update');

    Route::delete('/alquiler/{id}', function ($id) {
        if (auth()->user()?->rol?->name === 'cocina') {
            abort(403, 'Acción no autorizada.');
        }
        // Antes: borrado masivo que omitía los observers (no devolvía inventario)
        // y permitía borrar facturas POS pagadas. Ahora transaccional y validado.
        if (! \App\Support\Ventas\EliminarFactura::ejecutar($id)) {
            abort(404);
        }
        return redirect()->route('admin.alquiler.list')->with('status', 'Factura eliminada');
    })->middleware('permiso:facturas.eliminar')->name('alquiler.delete');

    // Cocina (Web): pedidos POS pendientes reales, mismo servicio que la API
    // (App\Support\Cocina\PedidosCocina). Estados solo hacia adelante, atómicos
    // (mesa -> factura -> ítem), sin cambios en pedidos cobrados; la notificación en
    // tiempo real se envía después del commit y solo si algo cambió.
    Route::get('/cocina', [\App\Http\Controllers\CocinaController::class, 'index'])
        ->middleware('permiso:cocina.gestionar')->name('cocina');
    Route::post('/cocina/item/{id}/status', [\App\Http\Controllers\CocinaController::class, 'estadoItem'])
        ->whereNumber('id')->middleware('permiso:cocina.gestionar')->name('cocina.item.status');

    // Caja web views and actions
    Route::get('/caja', [CajaController::class, 'index'])->middleware('permiso:caja.operar')->name('caja');
    Route::post('/caja/apertura', [CajaController::class, 'apertura'])->middleware('permiso:caja.abrir_cerrar')->name('caja.apertura');
    Route::post('/caja/cierre', [CajaController::class, 'cierre'])->middleware('permiso:caja.abrir_cerrar')->name('caja.cierre');
    // Venta directa / cobro desde la pantalla de Caja POS: sesión + CSRF del navegador
    // (misma lógica que POST /api/caja: precios del servidor, turno, idempotencia).
    Route::post('/caja/ventas', [CajaController::class, 'store'])->middleware('permiso:caja.operar')->name('caja.ventas');
});

// Redirect to dashboard (compatibility)
Route::middleware('auth')->get('/dashboard', function () {
    return redirect()->route('admin.dashboard');
})->name('dashboard');

// Precarga de una venta directa en Caja POS desde otra pantalla (por pestaña,
// sin precios; ver CajaController::precargar). URL y nombre conservados.
Route::middleware('auth')->post('/alquiler/caja/preload', [CajaController::class, 'precargar'])
    ->middleware('permiso:caja.operar')->name('alquiler.caja.preload');
