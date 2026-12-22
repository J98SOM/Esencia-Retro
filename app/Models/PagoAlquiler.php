<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Pago individual (anticipo o abono) de un alquiler. Los pagos no se editan ni
 * se eliminan desde la aplicación: las correcciones financieras requieren el
 * procedimiento formal de la etapa 05.4.
 */
class PagoAlquiler extends Model
{
    protected $table = 'pagos_alquiler';

    protected $fillable = ['factura_id', 'valor', 'metodo', 'recibido_at', 'user_id', 'referencia'];

    protected $casts = ['recibido_at' => 'datetime'];

    public function factura()
    {
        return $this->belongsTo(Factura::class, 'factura_id');
    }

    public function usuario()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
