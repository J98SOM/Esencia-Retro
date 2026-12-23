<?php

namespace Tests\Feature\Descuentos;

use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use App\Support\Descuentos\GestionPromociones;
use App\Support\Descuentos\PreciosPromocionales;
use Carbon\CarbonImmutable;

/**
 * Utilidades de las pruebas de descuentos (etapa 05.3.1).
 */
trait ConPromociones
{
    private ?User $autorPromociones = null;

    /** Crea una promoción por el mismo servicio que usan web y API. */
    protected function promocion(array $datos): Promocion
    {
        $this->autorPromociones ??= $this->admin();

        return GestionPromociones::crear($datos + [
            'nombre' => 'Promo',
            'modalidad' => Promocion::SEMANAL,
            'porcentaje' => '10',
            'alcance' => Promocion::TODOS,
            'activa' => true,
        ], $this->autorPromociones)->fresh(['dias', 'alcances']);
    }

    /** Viaja a una fecha y hora de Colombia. */
    protected function enBogota(string $momento): CarbonImmutable
    {
        $instante = CarbonImmutable::parse($momento, PreciosPromocionales::ZONA);
        $this->travelTo($instante);

        return $instante;
    }

    /** Precio final vigente (centavos) de un producto ahora. */
    protected function precioFinal(Producto $producto): int
    {
        return PreciosPromocionales::resolverUno($producto->fresh())->finalCentavos();
    }
}
