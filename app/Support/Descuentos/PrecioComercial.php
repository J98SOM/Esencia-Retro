<?php

namespace App\Support\Descuentos;

use App\Models\ProductoXFactura;
use App\Support\Dinero;

/**
 * Precio comercial de UNA unidad de un producto en un momento dado, o el que
 * quedó registrado en una línea de venta. Todos los montos son enteros de
 * centavos (App\Support\Dinero); el porcentaje se guarda en centésimas de
 * punto (5.25 % => 525) para no usar float.
 */
final class PrecioComercial
{
    public function __construct(
        public readonly int $originalCentavos,
        public readonly ?int $promocionId = null,
        public readonly ?string $promocionNombre = null,
        public readonly int $porcentajeCentesimas = 0,
        public readonly int $descuentoCentavos = 0,
    ) {}

    /** Precio sin promoción (o mesa administrativa con precio 0). */
    public static function sinPromocion(int $originalCentavos): self
    {
        return new self($originalCentavos);
    }

    public function finalCentavos(): int
    {
        return $this->originalCentavos - $this->descuentoCentavos;
    }

    public function tienePromocion(): bool
    {
        return $this->promocionId !== null && $this->descuentoCentavos > 0;
    }

    /** Porcentaje como texto DECIMAL(5,2): 525 => "5.25". */
    public function porcentajeTexto(): string
    {
        return PreciosPromocionales::porcentajeTexto($this->porcentajeCentesimas);
    }

    /**
     * Columnas de productosxfactura que fijan el precio de la línea en el momento
     * del registro (precio_unitario = precio final efectivo).
     */
    public function atributosLinea(): array
    {
        return [
            'precio_unitario' => Dinero::aDecimal($this->finalCentavos()),
            'precio_original' => Dinero::aDecimal($this->originalCentavos),
            'promocion_id' => $this->tienePromocion() ? $this->promocionId : null,
            'promocion_nombre' => $this->tienePromocion() ? $this->promocionNombre : null,
            'descuento_porcentaje' => $this->tienePromocion() ? $this->porcentajeTexto() : null,
            'descuento_unitario' => $this->tienePromocion() ? Dinero::aDecimal($this->descuentoCentavos) : null,
        ];
    }

    /**
     * Lo registrado en una línea. Las líneas anteriores a la etapa 05.3.1 (sin
     * instantánea) se leen como vendidas a su precio_unitario sin promoción: en
     * ese momento no existían descuentos. No se escribe nada en la línea.
     */
    public static function desdeLinea(ProductoXFactura $item): self
    {
        $final = Dinero::desdeBaseDeDatos($item->getRawOriginal('precio_unitario'));
        $original = $item->getRawOriginal('precio_original');
        if ($original === null) {
            return new self($final);
        }
        $descuento = Dinero::desdeBaseDeDatos($item->getRawOriginal('descuento_unitario'));
        $promocionId = $item->getRawOriginal('promocion_id');

        return new self(
            Dinero::desdeBaseDeDatos($original),
            $promocionId !== null ? (int) $promocionId : null,
            $item->getRawOriginal('promocion_nombre'),
            PreciosPromocionales::centesimasDesdeTexto((string) ($item->getRawOriginal('descuento_porcentaje') ?? '0')),
            $descuento,
        );
    }

    /**
     * Misma información comercial (precio original, promoción, porcentaje,
     * descuento y precio final). Dos líneas con el mismo precio final pero
     * distinta promoción NO son iguales: no se acumulan.
     */
    public function coincideCon(self $otro): bool
    {
        return $this->originalCentavos === $otro->originalCentavos
            && $this->finalCentavos() === $otro->finalCentavos()
            && ($this->tienePromocion() ? $this->promocionId : null) === ($otro->tienePromocion() ? $otro->promocionId : null)
            && ($this->tienePromocion() ? $this->porcentajeCentesimas : 0) === ($otro->tienePromocion() ? $otro->porcentajeCentesimas : 0)
            && ($this->tienePromocion() ? ($this->promocionNombre ?? '') : '') === ($otro->tienePromocion() ? ($otro->promocionNombre ?? '') : '');
    }

    /** Representación para pantallas y API (montos en texto DECIMAL). */
    public function aArreglo(): array
    {
        return [
            'precio_original' => Dinero::aDecimal($this->originalCentavos),
            'precio_final' => Dinero::aDecimal($this->finalCentavos()),
            'descuento_unitario' => Dinero::aDecimal($this->tienePromocion() ? $this->descuentoCentavos : 0),
            'porcentaje' => $this->tienePromocion() ? $this->porcentajeTexto() : null,
            'promocion_id' => $this->tienePromocion() ? $this->promocionId : null,
            'promocion' => $this->tienePromocion() ? $this->promocionNombre : null,
        ];
    }

    /** Texto corto para la interfaz: "$28.500 (−5% Martes de mojitos)". */
    public function descripcion(): string
    {
        $final = Dinero::formato($this->finalCentavos());
        if (! $this->tienePromocion()) {
            return $final;
        }

        return $final.' (−'.PreciosPromocionales::porcentajeCorto($this->porcentajeCentesimas).'% '.$this->promocionNombre.')';
    }
}
