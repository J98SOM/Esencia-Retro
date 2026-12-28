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
        'apertura_caja_id', 'pagada_at', 'creado_por', 'cobrado_por', 'revision',
    ];

    protected $casts = [
        'pagada_at' => 'datetime',
    ];

    /**
     * Al eliminar una factura, sus ítems se eliminan uno a uno (no por la cascada
     * de la clave foránea) para que los observers devuelvan el inventario
     * descontado. Debe ejecutarse dentro de una transacción.
     */
    protected static function booted(): void
    {
        static::deleting(function (Factura $factura) {
            foreach (ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')->get() as $item) {
                $item->delete();
            }
        });
    }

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

    /** Pagos individuales de un alquiler (anticipos y abonos), en orden de recepción. */
    public function pagosAlquiler()
    {
        return $this->hasMany(PagoAlquiler::class, 'factura_id')->orderBy('recibido_at')->orderBy('id');
    }

    public function mesa()
    {
        return $this->belongsTo(Mesa::class, 'mesa_id');
    }
}
