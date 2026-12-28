<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Día en que aplica una promoción: día de la semana (1-7, ISO), día del mes (1-31) o fecha exacta. */
class PromocionDia extends Model
{
    public $timestamps = false;

    protected $table = 'promocion_dias';

    protected $fillable = ['promocion_id', 'dia_semana', 'dia_mes', 'fecha'];
}
