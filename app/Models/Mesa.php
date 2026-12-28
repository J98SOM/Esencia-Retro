<?php

namespace App\Models;

use App\Models\Concerns\Archivable;
use Illuminate\Database\Eloquent\Model;

class Mesa extends Model
{
    use Archivable;

    protected $fillable = [
        'nombre',
        'capacidad',
        'es_admin',
        'password',
    ];

    protected $hidden = [
        'password',
    ];

    protected $casts = [
        'capacidad' => 'integer',
        'es_admin' => 'boolean',
    ];

    public function facturas()
    {
        return $this->hasMany(\App\Models\Factura::class, 'mesa_id');
    }

    /**
     * Latest factura (one) for quick access to current status
     */
    public function latestFactura()
    {
        // Use id ordering to avoid relying on created_at being present
        return $this->hasOne(\App\Models\Factura::class, 'mesa_id')->latestOfMany('id');
    }
}
