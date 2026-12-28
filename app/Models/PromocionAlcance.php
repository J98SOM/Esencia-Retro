<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Producto concreto o categoría (texto de productos.categoria) que recibe una promoción. */
class PromocionAlcance extends Model
{
    public $timestamps = false;

    protected $table = 'promocion_alcances';

    protected $fillable = ['promocion_id', 'producto_id', 'categoria'];

    public function producto()
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }
}
