<?php

namespace App\Models;

use App\Models\Concerns\Archivable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Promoción programada (descuento porcentual por día). Ver
 * App\Support\Descuentos\PreciosPromocionales para cómo se resuelve el precio.
 * Nunca se elimina: se archiva (las ventas conservan su nombre y porcentaje).
 */
class Promocion extends Model
{
    use Archivable;

    public const SEMANAL = 'semanal';

    public const FECHAS = 'fechas';

    public const MENSUAL = 'mensual';

    public const MODALIDADES = [self::SEMANAL, self::FECHAS, self::MENSUAL];

    public const TODOS = 'todos';

    public const PRODUCTOS = 'productos';

    public const CATEGORIAS = 'categorias';

    public const ALCANCES = [self::TODOS, self::PRODUCTOS, self::CATEGORIAS];

    public const DIAS_SEMANA = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    protected $table = 'promociones';

    protected $fillable = ['nombre', 'modalidad', 'porcentaje', 'alcance', 'activa', 'creado_por', 'actualizado_por'];

    protected $casts = [
        'activa' => 'boolean',
        'version' => 'integer',
    ];

    public function dias(): HasMany
    {
        return $this->hasMany(PromocionDia::class, 'promocion_id');
    }

    public function alcances(): HasMany
    {
        return $this->hasMany(PromocionAlcance::class, 'promocion_id');
    }

    /** Porcentaje como texto DECIMAL exacto ("5.00"), sin pasar por float. */
    public function porcentajeTexto(): string
    {
        return (string) $this->getRawOriginal('porcentaje');
    }
}
