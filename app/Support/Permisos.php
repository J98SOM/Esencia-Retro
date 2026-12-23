<?php

namespace App\Support;

/**
 * Matriz central de permisos: habilidad (Gate) => roles autorizados.
 *
 * Cada habilidad se registra como Gate en AppServiceProvider y se aplica a las
 * rutas con el middleware "permiso:<habilidad>". Lo que no está aquí no está
 * permitido (denegación por defecto). Las vistas usan @can con las mismas
 * habilidades para que el menú refleje los permisos reales.
 */
final class Permisos
{
    public const MAPA = [
        // Operación general
        'dashboard.ver' => [Roles::ADMIN, Roles::COCINA, Roles::MESERO],
        'mesas.ver' => [Roles::ADMIN, Roles::COCINA, Roles::MESERO],
        'pedidos.gestionar' => [Roles::ADMIN, Roles::COCINA, Roles::MESERO],
        'productos.consultar' => [Roles::ADMIN, Roles::COCINA, Roles::MESERO],
        'realtime.ver' => [Roles::ADMIN, Roles::COCINA, Roles::MESERO],

        // Cocina
        'cocina.gestionar' => [Roles::ADMIN, Roles::COCINA],

        // Cobro y caja
        'cobros.realizar' => [Roles::ADMIN, Roles::COCINA],
        'caja.operar' => [Roles::ADMIN, Roles::COCINA],
        'facturas_pos.ver' => [Roles::ADMIN, Roles::COCINA],
        // Apertura/cierre de turno y consulta de ventas generales: solo administración
        'caja.abrir_cerrar' => [Roles::ADMIN],
        'ventas.consultar' => [Roles::ADMIN],
        // Modificar o eliminar facturas ya pagadas (o sus ítems): solo administración
        'facturas.modificar_pagadas' => [Roles::ADMIN],

        // Administración
        'mesas.administrar' => [Roles::ADMIN],
        'mesas.administrativas' => [Roles::ADMIN],
        'productos.administrar' => [Roles::ADMIN],
        // Descuentos programados: crear, editar, activar, desactivar y archivar. Cocina y
        // mesero solo consultan los precios vigentes (productos.consultar).
        'descuentos.administrar' => [Roles::ADMIN],
        'inventario.administrar' => [Roles::ADMIN],
        'facturas.eliminar' => [Roles::ADMIN],
        'alquiler.gestionar' => [Roles::ADMIN],
        'reportes.ver' => [Roles::ADMIN],
        'usuarios.administrar' => [Roles::ADMIN],
        'roles.administrar' => [Roles::ADMIN],
    ];
}
