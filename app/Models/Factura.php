<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Factura extends Model
{
    use HasFactory;

    protected $table = 'facturas';

    protected $fillable = [
        'tipo', 'numero_orden', 'fecha', 'persona', 'nit', 'direccion', 'telefono', 'ciudad',
        'orden_compra', 'observaciones', 'mesa_id', 'estatus', 'monto_total', 'cambio',
        'apertura_caja_id', 'pagada_at', 'creado_por', 'cobrado_por',
    ];

    protected $casts = [
        'pagada_at' => 'datetime',
    ];

    /** Turno de caja en el que se recibió el dinero (NULL en históricos). */
    public function aperturaCaja()
    {
        return $this->belongsTo(AperturaCaja::class, 'apertura_caja_id');
    }

    /** Trabajador que abrió el pedido o registró la venta (NULL en históricos). */
    public function creador()
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    /** Trabajador que realizó el cobro (NULL en históricos). */
    public function cajero()
    {
        return $this->belongsTo(User::class, 'cobrado_por');
    }

    public function productos()
    {
        return $this->hasMany(ProductoXFactura::class, 'factura_id');
    }

    public function metodosPago()
    {
        return $this->hasMany(MetodoPago::class, 'factura_id');
    }

    public function mesa()
    {
        return $this->belongsTo(Mesa::class, 'mesa_id');
    }
}
