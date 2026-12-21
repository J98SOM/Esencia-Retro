<?php

namespace App\Support;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Mesa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Alcance de las facturas POS que puede consultar y modificar el usuario actual.
 *
 * Consulta:
 * - Con "ventas.consultar" (administración): todas las facturas POS.
 * - Sin él (cocina): las del turno de caja abierto (para cobrar y reimprimir)
 *   y las pendientes de cobro de cualquier turno (mesas que quedaron abiertas).
 *   El historial completo de ventas pagadas es información financiera general.
 * - Sin "mesas.administrativas": nunca facturas de mesas administrativas.
 *
 * Cobro normal (checkout de mesa y Caja POS, web y API):
 * - Una factura ya pagada NUNCA se vuelve a cobrar, para ningún rol (incluido
 *   el administrador). Ver puedeCobrar() y respuestaYaCobrada().
 *
 * Rectificación administrativa (distinta del cobro):
 * - Corregir una factura ya pagada (p. ej. sus ítems) queda reservado a
 *   "facturas.modificar_pagadas" (solo administración). Ver puedeModificar().
 *   Un sistema formal de devoluciones o anulaciones aún no existe.
 */
final class AccesoFacturas
{
    /** @deprecated Usar EstadoFactura::PAGADA (regla única de estado pagado). */
    public const ESTADOS_PAGADA = EstadoFactura::PAGADA;

    public const MENSAJE_PAGADA = 'La factura ya está pagada y no se puede modificar.';

    public const MENSAJE_YA_COBRADA = 'La factura ya está pagada y no se puede volver a cobrar. '
        .'Cualquier corrección debe hacerse mediante una rectificación administrativa.';

    public static function posVisibles(): Builder
    {
        $query = Factura::query()->where('tipo', 'pos');

        if (! Gate::allows('mesas.administrativas')) {
            $query->where(fn ($q) => $q->whereNull('mesa_id')
                ->orWhereIn('mesa_id', Mesa::where('es_admin', false)->select('id')));
        }

        if (! Gate::allows('ventas.consultar')) {
            self::limitarAlTurnoYPendientes($query);
        }

        return $query;
    }

    /**
     * Pedidos que la cocina puede ver y operar: facturas pendientes de cobro.
     * - Sin "alquiler.gestionar": solo POS (nunca alquileres/eventos).
     * - Sin "mesas.administrativas": nunca de mesas administrativas.
     * Sin límite de turno: un pedido abierto sigue en cocina.
     */
    public static function pedidosDeCocina(): Builder
    {
        $query = Factura::query()
            ->whereNotIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);

        if (! Gate::allows('alquiler.gestionar')) {
            $query->where('tipo', 'pos');
        }

        if (! Gate::allows('mesas.administrativas')) {
            $query->where(fn ($q) => $q->whereNull('facturas.mesa_id')
                ->orWhereIn('facturas.mesa_id', Mesa::where('es_admin', false)->select('id')));
        }

        return $query;
    }

    public static function esPedidoDeCocina(?Factura $factura): bool
    {
        return $factura !== null && self::pedidosDeCocina()->whereKey($factura->getKey())->exists();
    }

    public static function esVisible(Factura $factura): bool
    {
        return self::posVisibles()->whereKey($factura->getKey())->exists();
    }

    public static function estaPagada(?Factura $factura): bool
    {
        return $factura !== null
            && EstadoFactura::esPagada($factura->estatus);
    }

    /**
     * Cobro normal: solo se cobran facturas pendientes, sin excepción por rol.
     * Debe evaluarse sobre la fila bloqueada (lockForUpdate) dentro de la
     * transacción del cobro para evitar dobles cobros simultáneos.
     */
    public static function puedeCobrar(?Factura $factura): bool
    {
        return $factura !== null && ! self::estaPagada($factura);
    }

    /** Respuesta uniforme al intentar cobrar una factura ya pagada (409). */
    public static function respuestaYaCobrada(Request $request): Response
    {
        if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json(['success' => false, 'message' => self::MENSAJE_YA_COBRADA], 409);
        }

        return redirect()->route('admin.mesas')->with('acceso_denegado', self::MENSAJE_YA_COBRADA);
    }

    /**
     * Rectificación administrativa: ¿puede el usuario actual modificar (o
     * eliminar ítems de) esta factura? Las pagadas solo con permiso expreso.
     */
    public static function puedeModificar(?Factura $factura): bool
    {
        return ! self::estaPagada($factura) || Gate::allows('facturas.modificar_pagadas');
    }

    /**
     * Turno abierto: facturas cobradas en ese turno (apertura_caja_id, el mismo
     * criterio del arqueo) y, por compatibilidad con facturas anteriores a esa
     * columna, las creadas después de la apertura sin turno registrado. Ya no se
     * usa updated_at (cualquier edición lo cambia). Además, siempre las
     * facturas pendientes de cobro, de cualquier turno.
     */
    private static function limitarAlTurnoYPendientes(Builder $query): void
    {
        $turno = AperturaCaja::where('estado', 'abierta')->first();

        $query->where(function ($q) use ($turno) {
            $q->whereNotIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);

            if ($turno) {
                $q->orWhere('facturas.apertura_caja_id', $turno->id)
                    ->orWhere(fn ($legado) => $legado->whereNull('facturas.apertura_caja_id')
                        ->where('facturas.id', '>', $turno->last_factura_id));
            }
        });
    }
}
