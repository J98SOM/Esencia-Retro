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
 * Facturas pagadas (etapa 04):
 * - Ningún rol modifica ni elimina por los flujos operativos los ítems de una
 *   factura pagada (tampoco administración): alteraría el total cobrado, el
 *   inventario y el arqueo de turnos cerrados. Ver puedeModificar().
 * - Las correcciones requieren un mecanismo formal de anulación / nota crédito
 *   / devolución que aún no existe ("facturas.modificar_pagadas" queda
 *   reservada para él).
 */
final class AccesoFacturas
{
    /** @deprecated Usar EstadoFactura::PAGADA (regla única de estado pagado). */
    public const ESTADOS_PAGADA = EstadoFactura::PAGADA;

    public const MENSAJE_PAGADA = 'La factura ya está pagada y no se puede modificar. '
        .'Las correcciones de facturas pagadas requieren el proceso formal de anulación (aún no disponible).';

    public const MENSAJE_YA_COBRADA = 'La factura ya está pagada y no se puede volver a cobrar. '
        .'Las correcciones requieren el proceso formal de anulación (aún no disponible).';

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
     * Pedidos que la cocina puede ver y operar: facturas POS pendientes de cobro.
     * - Solo POS para todos los roles, también administración (etapa 05.3): la
     *   cocina nunca trabaja con alquileres/eventos.
     * - Sin "mesas.administrativas": nunca de mesas administrativas.
     * Sin límite de turno: un pedido abierto sigue en cocina.
     */
    public static function pedidosDeCocina(): Builder
    {
        $query = Factura::query()
            ->where('facturas.tipo', 'pos')
            ->whereNotIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);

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
     * ¿Se pueden modificar (o eliminar) los ítems de esta factura?
     *
     * Etapa 04: una factura pagada NO se modifica por los flujos operativos para
     * ningún rol, tampoco el administrador. Editar sus ítems alteraba el total
     * cobrado, el inventario y el arqueo de un turno ya cerrado sin dejar rastro.
     * Esas correcciones requieren un mecanismo formal de anulación / nota
     * crédito / devolución (etapa futura); la habilidad
     * "facturas.modificar_pagadas" queda reservada para ese mecanismo.
     */
    public static function puedeModificar(?Factura $factura): bool
    {
        return ! self::estaPagada($factura);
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
