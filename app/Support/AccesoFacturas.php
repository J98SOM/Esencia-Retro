<?php

namespace App\Support;

use App\Models\AperturaCaja;
use App\Models\Factura;
use App\Models\Mesa;
use Illuminate\Database\Eloquent\Builder;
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
 * Modificación:
 * - Una factura ya pagada solo la modifica quien tenga "facturas.modificar_pagadas".
 */
final class AccesoFacturas
{
    public const ESTADOS_PAGADA = ['pagado', 'pagada'];

    public const MENSAJE_PAGADA = 'La factura ya está pagada y no se puede modificar.';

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

    public static function esVisible(Factura $factura): bool
    {
        return self::posVisibles()->whereKey($factura->getKey())->exists();
    }

    public static function estaPagada(?Factura $factura): bool
    {
        return $factura !== null
            && in_array(strtolower(trim((string) $factura->estatus)), self::ESTADOS_PAGADA, true);
    }

    /** ¿Puede el usuario actual modificar (o eliminar ítems de) esta factura? */
    public static function puedeModificar(?Factura $factura): bool
    {
        return ! self::estaPagada($factura) || Gate::allows('facturas.modificar_pagadas');
    }

    /**
     * Turno abierto: mismo criterio que usa CajaController para el arqueo
     * (facturas creadas después de la apertura o actualizadas desde entonces).
     * Además, siempre las facturas pendientes de cobro, de cualquier turno.
     */
    private static function limitarAlTurnoYPendientes(Builder $query): void
    {
        $turno = AperturaCaja::where('estado', 'abierta')->first();

        $query->where(function ($q) use ($turno) {
            $q->whereNotIn(DB::raw('LOWER(facturas.estatus)'), self::ESTADOS_PAGADA);

            if ($turno) {
                $q->orWhere('facturas.id', '>', $turno->last_factura_id)
                    ->orWhere('facturas.updated_at', '>=', $turno->fecha_apertura);
            }
        });
    }
}
