<?php

use App\Http\Controllers\AlquilerController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FacturaPosController;
use App\Http\Controllers\Api\InventarioController;
use App\Http\Controllers\Api\MesaController;
use App\Http\Controllers\Api\ProductoController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\KitchenController;
use App\Http\Controllers\Api\TiempoRealController;
use App\Http\Controllers\CajaController;
use App\Http\Controllers\DescuentoController;
use Illuminate\Support\Facades\Route;

// Registro público eliminado: las cuentas solo se crean desde la administración (POST /api/users o /admin/users).
Route::post('/login', [AuthController::class, 'login'])->middleware(['throttle:login-ip', 'throttle:login']);

// Server-Sent Events stream. Autenticación con auth:sanctum (cookie de sesión del
// mismo origen o cabecera Authorization: Bearer). Ya NO se acepta el token en la
// URL (?token=...), porque quedaba expuesto en logs, historial y cabeceras Referer.
Route::get('/realtime/stream', [TiempoRealController::class, 'stream'])->middleware(['auth:sanctum', 'permiso:realtime.ver'])->name('api.realtime.stream');

Route::middleware('auth:sanctum')->group(function () {
    // Auth routes (cualquier usuario autenticado)
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    // Toda ruta de este grupo exige además un permiso explícito (App\Support\Permisos).
    // Usuarios sin rol reconocido reciben 403 (denegación por defecto).

    // User CRUD routes (solo administración)
    Route::middleware('permiso:usuarios.administrar')->group(function () {
        Route::get('/users', [AuthController::class, 'index']);
        Route::post('/users', [AuthController::class, 'store']);
        Route::get('/users/{user}', [AuthController::class, 'show']);
        Route::put('/users/{user}', [AuthController::class, 'update']);
        Route::delete('/users/{user}', [AuthController::class, 'destroy']);
    });

    // Role CRUD routes (solo administración)
    Route::middleware('permiso:roles.administrar')->group(function () {
        Route::get('/roles', [RoleController::class, 'index']);
        Route::get('/roles/{role}', [RoleController::class, 'show']);
        Route::post('/roles', [RoleController::class, 'store']);
        Route::put('/roles/{role}', [RoleController::class, 'update']);
        Route::delete('/roles/{role}', [RoleController::class, 'destroy']);
    });

    // Mesa CRUD API: consulta para todos los roles; escritura solo administración
    Route::apiResource('/mesas', MesaController::class)->only(['index', 'show'])
        ->names('api.mesas')->middleware('permiso:mesas.ver');
    Route::apiResource('/mesas', MesaController::class)->only(['store', 'update', 'destroy'])
        ->names('api.mesas')->middleware('permiso:mesas.administrar');

    // Productos CRUD API: consulta para tomar pedidos; escritura solo administración
    Route::apiResource('/productos', ProductoController::class)->only(['index', 'show'])
        ->names('api.productos')->middleware('permiso:productos.consultar');
    Route::apiResource('/productos', ProductoController::class)->only(['store', 'update', 'destroy'])
        ->names('api.productos')->middleware('permiso:productos.administrar');

    // Inventarios CRUD API (solo administración)
    Route::apiResource('/inventarios', InventarioController::class)
        ->names('api.inventarios')->middleware('permiso:inventario.administrar');
    // Ajustes manuales registrados (entrada, salida, corrección por conteo) e historial
    Route::middleware('permiso:inventario.administrar')->group(function () {
        Route::post('/inventarios/{inventario}/ajustes', [InventarioController::class, 'ajuste'])->name('api.inventarios.ajuste');
        Route::get('/inventarios/{inventario}/movimientos', [InventarioController::class, 'movimientos'])->name('api.inventarios.movimientos');
    });

    // Kitchen endpoints (for cocina users)
    // Descuentos programados: administración solo para admin; consulta de precios
    // vigentes para los tres roles (permiso productos.consultar).
    Route::middleware('permiso:descuentos.administrar')->group(function () {
        Route::get('/descuentos', [DescuentoController::class, 'index'])->name('api.descuentos.index');
        Route::post('/descuentos', [DescuentoController::class, 'store'])->name('api.descuentos.store');
        Route::post('/descuentos/vista-previa', [DescuentoController::class, 'vistaPrevia'])->name('api.descuentos.vista_previa');
        Route::get('/descuentos/productos', [DescuentoController::class, 'buscarProductos'])->name('api.descuentos.productos');
        Route::put('/descuentos/{id}', [DescuentoController::class, 'update'])->whereNumber('id')->name('api.descuentos.update');
        Route::post('/descuentos/{id}/estado', [DescuentoController::class, 'estado'])->whereNumber('id')->name('api.descuentos.estado');
        Route::post('/descuentos/{id}/archivar', [DescuentoController::class, 'archivar'])->whereNumber('id')->name('api.descuentos.archivar');
    });
    Route::get('/precios-vigentes', [DescuentoController::class, 'preciosVigentes'])->middleware('permiso:productos.consultar')->name('api.precios_vigentes');

    Route::middleware('permiso:cocina.gestionar')->group(function () {
        // Pedidos reales de MySQL (App\Support\Cocina\PedidosCocina, igual que /admin/cocina).
        // orders/{id} = factura (pedido completo, exige "version"); items/{id} = ítem.
        Route::get('/kitchen/orders', [KitchenController::class, 'index'])->name('api.kitchen.orders');
        Route::post('/kitchen/orders/{id}/status', [KitchenController::class, 'updateStatus'])->whereNumber('id')->name('api.kitchen.orders.status');
        Route::post('/kitchen/items/{id}/status', [KitchenController::class, 'updateItemStatus'])->whereNumber('id')->name('api.kitchen.items.status');
    });

    // Alquiler API endpoints (JSON) for frontend (solo administración)
    Route::middleware('permiso:alquiler.gestionar')->group(function () {
        Route::get('/alquiler', [AlquilerController::class, 'index'])->name('api.alquiler.index');

        // Solo facturas tipo "evento" (un id POS responde 404), con estado y pagos
        Route::get('/alquiler/{id}', [AlquilerController::class, 'show'])->whereNumber('id')->name('api.alquiler.show');
        Route::post('/alquiler/{id}/pagos', [AlquilerController::class, 'registrarPago'])->whereNumber('id')->name('api.alquiler.pagos');

        // Use existing controller methods (they already accept JSON payloads and return JSON)
        Route::post('/alquiler', [AlquilerController::class, 'store'])->name('api.alquiler.store');
        Route::put('/alquiler/{id}', [AlquilerController::class, 'update'])->name('api.alquiler.update');
        // Solo facturas de alquiler; ítems uno a uno para devolver inventario
        Route::delete('/alquiler/{id}', [AlquilerController::class, 'destroy'])->name('api.alquiler.delete');

        // PDF download via controller (returns binary/pdf)
        Route::get('/alquiler/{id}/pdf', [AlquilerController::class, 'pdf'])->name('api.alquiler.pdf');
    });

    // Caja endpoints (POS) - separate behavior from alquiler. Solo facturas tipo "pos".
    // Alcance central de facturas POS (App\Support\AccesoFacturas): sin mesas
    // administrativas sin permiso; cocina solo ve las del turno de caja abierto.
    Route::middleware('permiso:facturas_pos.ver')->group(function () {
        Route::get('/caja', [FacturaPosController::class, 'index'])->name('api.caja.index');
        Route::get('/caja/{id}', [FacturaPosController::class, 'show'])->name('api.caja.show');
    });

    Route::middleware('permiso:caja.operar')->group(function () {
        Route::post('/caja', [CajaController::class, 'store'])->name('api.caja.store');
        Route::put('/caja/{id}', [CajaController::class, 'update'])->name('api.caja.update');
    });

    // Solo pedidos POS pendientes (las pagadas → 409); devuelve inventario
    Route::delete('/caja/{id}', [FacturaPosController::class, 'destroy'])->middleware('permiso:facturas.eliminar')->name('api.caja.delete');

    Route::get('/realtime/events', [TiempoRealController::class, 'eventos'])->middleware('permiso:realtime.ver')->name('api.realtime.events');
});
