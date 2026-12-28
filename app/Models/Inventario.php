<?php

namespace App\Models;

use App\Models\Concerns\Archivable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Inventario extends Model
{
    use Archivable;
    use HasFactory;

    protected $table = 'inventarios';

    protected $fillable = [
        'nombre',
        'producto_id',
        'stock_inicial',
        'stock_minimo',
        'unidad_medida',
        'descuento_inventario',
    ];

    public function producto()
    {
        return $this->belongsTo(Producto::class);
    }
}
