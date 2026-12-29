<?php

use App\Http\Controllers\AlquilerController;
use App\Http\Controllers\AutenticacionController;
use App\Http\Controllers\CajaController;
use App\Http\Controllers\CobroMesaController;
use App\Http\Controllers\CocinaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DescuentoController;
use App\Http\Controllers\FacturaController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\MesaController;
use App\Http\Controllers\PedidoController;
use App\Http\Controllers\ProductoController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\RolController;
use App\Http\Controllers\UsuarioController;
use Illuminate\Support\Facades\Route;

/*
 * Rutas web (sesión + CSRF). Cada ruta exige un permiso explícito (middleware
 * "permiso", App\Support\Permisos); la lógica está en los controladores de cada
 * módulo (docs/arquitectura.md). URL, nombres, parámetros y middleware se
 * conservan: las pantallas y el JavaScript los usan tal cual.
 */

// Acceso
Route::get('/', [AutenticacionController::class, 'formulario'])->name('login');
Route::post('/login', [AutenticacionController::class, 'login'])->middleware('throttle:login-ip')->name('login.post');
Route::post('/logout', [AutenticacionController::class, 'logout'])->name('logout');

Route::prefix('admin')->name('admin.')->middleware('auth')->group(function () {

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('permiso:dashboard.ver')->name('dashboard');
    // Fase 06: cuadrícula de mesas del dashboard (actualización en tiempo real)
    Route::get('/dashboard/mesas', [DashboardController::class, 'mesas'])->middleware('permiso:dashboard.ver')->name('dashboard.mesas');

    // Productos
    Route::get('/productos', [ProductoController::class, 'index'])->middleware('permiso:productos.administrar')->name('productos');
    Route::post('/productos', [ProductoController::class, 'store'])->middleware('permiso:productos.administrar')->name('productos.store');
    Route::post('/productos/{id}', [ProductoController::class, 'update'])->middleware('permiso:productos.administrar')->name('productos.update');
    Route::post('/productos/{id}/delete', [ProductoController::class, 'destroy'])->middleware('permiso:productos.administrar')->name('productos.delete');
    Route::post('/productos/{id}/restaurar', [ProductoController::class, 'restaurar'])->middleware('permiso:productos.administrar')->name('productos.restaurar');

    // Inventario
    Route::get('/inventario', [InventarioController::class, 'index'])->middleware('permiso:inventario.administrar')->name('inventario');
    Route::post('/inventario', [InventarioController::class, 'store'])->middleware('permiso:inventario.administrar')->name('inventario.store');
    Route::post('/inventario/{id}', [InventarioController::class, 'update'])->middleware('permiso:inventario.administrar')->name('inventario.update');
    Route::post('/inventario/{id}/ajuste', [InventarioController::class, 'ajuste'])->middleware('permiso:inventario.administrar')->name('inventario.ajuste');
    Route::get('/inventario/{id}/movimientos', [InventarioController::class, 'movimientos'])->middleware('permiso:inventario.administrar')->name('inventario.movimientos');
    Route::post('/inventario/{id}/delete', [InventarioController::class, 'destroy'])->middleware('permiso:inventario.administrar')->name('inventario.delete');
    Route::post('/inventario/{id}/restaurar', [InventarioController::class, 'restaurar'])->middleware('permiso:inventario.administrar')->name('inventario.restaurar');

    // Mesas
    Route::get('/mesas', [MesaController::class, 'index'])->middleware('permiso:mesas.ver')->name('mesas');
    // Fase 06: filtros y cuadrícula de Mesas (actualización en tiempo real)
    Route::get('/mesas/secciones', [MesaController::class, 'secciones'])->middleware('permiso:mesas.ver')->name('mesas.secciones');
    Route::post('/mesas', [MesaController::class, 'store'])->middleware('permiso:mesas.administrar')->name('mesas.store');
    Route::post('/mesas/{id}/delete', [MesaController::class, 'destroy'])->middleware('permiso:mesas.administrar')->name('mesas.delete');
    Route::post('/mesas/{id}/restaurar', [MesaController::class, 'restaurar'])->middleware('permiso:mesas.administrar')->name('mesas.restaurar');
    Route::post('/mesas/{id}/verify-password', [MesaController::class, 'verificarClave'])->middleware(['permiso:mesas.ver', 'throttle:mesa-password'])->name('mesas.verify');

    // Pedidos de las mesas
    Route::get('/nueva-orden/mesas', [PedidoController::class, 'mesasLibres'])->middleware('permiso:pedidos.gestionar')->name('nueva_orden.mesas');
    Route::get('/mesas/{id}/pedido', [PedidoController::class, 'show'])->middleware('permiso:pedidos.gestionar')->name('pedido');
    // Fase 06: secciones del pedido (actualización en tiempo real)
    Route::get('/mesas/{id}/pedido/secciones', [PedidoController::class, 'secciones'])->middleware('permiso:pedidos.gestionar')->name('pedido.secciones');
    Route::post('/mesas/{id}/pedido/add', [PedidoController::class, 'agregar'])->middleware('permiso:pedidos.gestionar')->name('pedido.add');
    Route::delete('/mesas/{mesaId}/pedido/item/{itemId}', [PedidoController::class, 'eliminarItem'])->middleware('permiso:pedidos.gestionar')->name('pedido.delete_item');
    Route::post('/mesas/{mesaId}/pedido/item/{itemId}/update', [PedidoController::class, 'actualizarItem'])->middleware('permiso:pedidos.gestionar')->name('pedido.update_item');
    Route::post('/mesas/{mesaId}/pedido/item/{itemId}/petaco-items', [PedidoController::class, 'actualizarPetaco'])->middleware('permiso:pedidos.gestionar')->name('pedido.update_petaco_items');

    // Cobro de mesa
    Route::get('/mesas/{id}/checkout', [CobroMesaController::class, 'show'])->middleware('permiso:cobros.realizar')->name('checkout');
    Route::post('/mesas/{id}/checkout/pay', [CobroMesaController::class, 'pagar'])->middleware('permiso:cobros.realizar')->name('checkout.pay');

    // Recibo POS
    Route::get('/factura/{id}/pos-receipt', [FacturaController::class, 'recibo'])->middleware('permiso:facturas_pos.ver')->name('pos.receipt');

    // Usuarios
    Route::get('/users', [UsuarioController::class, 'index'])->middleware('permiso:usuarios.administrar')->name('users');
    Route::post('/users', [UsuarioController::class, 'store'])->middleware('permiso:usuarios.administrar')->name('users.store');
    Route::post('/users/{id}', [UsuarioController::class, 'update'])->middleware('permiso:usuarios.administrar')->name('users.update');
    Route::post('/users/{id}/delete', [UsuarioController::class, 'destroy'])->middleware('permiso:usuarios.administrar')->name('users.delete');

    // Roles
    Route::get('/roles', [RolController::class, 'index'])->middleware('permiso:roles.administrar')->name('roles');
    Route::post('/roles', [RolController::class, 'store'])->middleware('permiso:roles.administrar')->name('roles.store');
    Route::post('/roles/{id}', [RolController::class, 'update'])->middleware('permiso:roles.administrar')->name('roles.update');
    Route::post('/roles/{id}/delete', [RolController::class, 'destroy'])->middleware('permiso:roles.administrar')->name('roles.delete');

    // Reportes de ventas (App\Support\Reportes\ReporteVentas)
    Route::get('/reportes', [ReporteController::class, 'index'])->middleware('permiso:reportes.ver')->name('reportes');
    Route::get('/reportes/exportar', [ReporteController::class, 'exportar'])->middleware('permiso:reportes.ver')->name('reportes.exportar');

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
    // Listado de facturas: POS de su alcance para todos; también alquileres con permiso
    Route::get('/alquiler/list', [FacturaController::class, 'listado'])->middleware('permiso:facturas_pos.ver')->name('alquiler.list');

    Route::post('/alquiler/store', [AlquilerController::class, 'store'])->middleware('permiso:alquiler.gestionar')->name('alquiler.store');
    Route::post('/alquiler/update', [AlquilerController::class, 'update'])->middleware('permiso:alquiler.gestionar')->name('alquiler.update');

    Route::delete('/alquiler/{id}', [FacturaController::class, 'destroy'])->middleware('permiso:facturas.eliminar')->name('alquiler.delete');

    // Cocina (Web): pedidos POS pendientes reales, mismo servicio que la API
    // (App\Support\Cocina\PedidosCocina). Estados solo hacia adelante, atómicos
    // (mesa -> factura -> ítem), sin cambios en pedidos cobrados; la notificación en
    // tiempo real se envía después del commit y solo si algo cambió.
    Route::get('/cocina', [CocinaController::class, 'index'])
        ->middleware('permiso:cocina.gestionar')->name('cocina');
    Route::post('/cocina/item/{id}/status', [CocinaController::class, 'estadoItem'])
        ->whereNumber('id')->middleware('permiso:cocina.gestionar')->name('cocina.item.status');

    // Caja POS
    Route::get('/caja', [CajaController::class, 'index'])->middleware('permiso:caja.operar')->name('caja');
    Route::post('/caja/apertura', [CajaController::class, 'apertura'])->middleware('permiso:caja.abrir_cerrar')->name('caja.apertura');
    Route::post('/caja/cierre', [CajaController::class, 'cierre'])->middleware('permiso:caja.abrir_cerrar')->name('caja.cierre');
    // Venta directa / cobro desde la pantalla de Caja POS: sesión + CSRF del navegador
    // (misma lógica que POST /api/caja: precios del servidor, turno, idempotencia).
    Route::post('/caja/ventas', [CajaController::class, 'store'])->middleware('permiso:caja.operar')->name('caja.ventas');
});

// /dashboard (compatibilidad): redirige a /admin/dashboard
Route::middleware('auth')->get('/dashboard', [AutenticacionController::class, 'irAlDashboard'])->name('dashboard');

// Precarga de una venta directa en Caja POS desde otra pantalla (por pestaña,
// sin precios; ver CajaController::precargar). URL y nombre conservados.
Route::middleware('auth')->post('/alquiler/caja/preload', [CajaController::class, 'precargar'])
    ->middleware('permiso:caja.operar')->name('alquiler.caja.preload');
