<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ProductoXFactura extends Model
{
    use HasFactory;

    protected $table = 'productosxfactura';

    protected $fillable = [
        'producto_id', 'factura_id', 'cantidad', 'precio_unitario', 'descripcion',
        // Instantánea comercial de la línea (etapa 05.3.1); NULL en ventas anteriores
        'precio_original', 'promocion_id', 'promocion_nombre', 'descuento_porcentaje', 'descuento_unitario',
    ];

    public function factura()
    {
        return $this->belongsTo(Factura::class, 'factura_id');
    }

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function estatusTracking()
    {
        return $this->hasOne(EstatusXFactura::class, 'productosxfactura_id');
    }

    public function petacoItems()
    {
        return $this->hasMany(PetacoProducto::class, 'productosxfactura_id');
    }
}
