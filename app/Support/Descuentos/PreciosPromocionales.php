<?php

namespace App\Support\Descuentos;

use App\Models\Producto;
use App\Models\Promocion;
use App\Support\Dinero;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Servicio único de precios comerciales (etapa 05.3.1). Lo usan pedidos de
 * mesa, Caja POS, petacos, pantallas de catálogo, API y vista previa.
 *
 * Vigencia
 * - La fecha y el día se determinan en America/Bogota. Una promoción vale el día
 *   calendario completo (00:00:00 a 23:59:59) de cada día que la incluye.
 * - Semanal: días ISO (1 = lunes ... 7 = domingo), todas las semanas.
 * - Fechas: fechas exactas (día, mes y año); no se repiten otros años.
 * - Mensual: números de día 1-31 de cada mes; si el mes no tiene ese día (31 de
 *   abril, 30 de febrero), ese mes no aplica (no se traslada a otro día).
 * - Solo promociones activas y no archivadas.
 *
 * Alcance: todos los productos, productos concretos o categorías (comparando
 * productos.categoria sin distinguir mayúsculas ni espacios extremos; un
 * producto nuevo de la categoría participa automáticamente).
 *
 * Coincidencias: si varias promociones aplican a un producto, se usa SOLO la de
 * mayor porcentaje (sin acumular); a igual porcentaje, la más antigua (menor id).
 *
 * Redondeo (criterio único en todos los módulos)
 * - descuento unitario = precio original x porcentaje / 100, TRUNCADO al peso
 *   entero (hacia abajo). Nunca supera el porcentaje configurado y el precio
 *   final nunca llega a 0 ni es negativo (no hay productos gratuitos).
 * - precio final unitario = precio original - descuento unitario.
 * - subtotal de línea = precio final unitario x cantidad (el redondeo se hace
 *   por unidad, nunca sobre el total; así el total es la suma exacta de las
 *   líneas y no depende de cómo se agrupen las unidades).
 * - Todo en enteros (centavos y centésimas de punto porcentual): sin float.
 *
 * El navegador nunca fija precios, porcentajes ni totales: este servicio los
 * calcula en el servidor en el momento de registrar cada unidad.
 */
final class PreciosPromocionales
{
    public const ZONA = 'America/Bogota';

    /** 0.01 % a 99.99 % en centésimas de punto. */
    public const PORCENTAJE_MINIMO = 1;

    public const PORCENTAJE_MAXIMO = 9999;

    public static function ahora(): CarbonImmutable
    {
        return CarbonImmutable::now(self::ZONA);
    }

    /**
     * Precio comercial de cada producto en el momento indicado (por lotes: dos o
     * tres consultas para cualquier cantidad de productos).
     *
     * Con $bloquear (dentro de la transacción de una venta) las promociones
     * candidatas se leen con bloqueo compartido: editar, activar, desactivar o
     * archivar una promoción espera a la venta en curso, o la venta ve el cambio
     * completo. Nunca se mezcla la promoción anterior con la nueva.
     *
     * @param  iterable<Producto>  $productos
     * @return array<int, PrecioComercial> por id de producto
     */
    public static function resolver(iterable $productos, ?CarbonInterface $momento = null, bool $bloquear = false): array
    {
        $promociones = self::vigentes($momento ?? self::ahora(), $bloquear);
        $resultado = [];
        foreach ($productos as $producto) {
            $resultado[(int) $producto->id] = self::paraProducto($producto, $promociones);
        }

        return $resultado;
    }

    public static function resolverUno(Producto $producto, ?CarbonInterface $momento = null, bool $bloquear = false): PrecioComercial
    {
        return self::resolver([$producto], $momento, $bloquear)[(int) $producto->id];
    }

    /**
     * Promociones vigentes en la fecha (America/Bogota) del momento indicado, con
     * sus alcances ya cargados.
     *
     * @return Collection<int, Promocion>
     */
    public static function vigentes(CarbonInterface $momento, bool $bloquear = false): Collection
    {
        $dia = CarbonImmutable::instance($momento)->setTimezone(self::ZONA);

        $ids = null;
        if ($bloquear) {
            // 1) Bloqueo compartido de las promociones no archivadas, en orden de id.
            //    Una edición en curso (FOR UPDATE) se espera y luego se lee confirmada.
            $ids = Promocion::query()->whereNull('archivado_at')->orderBy('id')->sharedLock()->pluck('id')->all();
            if ($ids === []) {
                return collect();
            }
        }

        // 2) Lectura de lo ya confirmado (las bloqueadas no pueden cambiar hasta el commit)
        $consulta = Promocion::query()
            ->where('activa', true)
            ->whereNull('archivado_at')
            ->whereExists(function ($q) use ($dia) {
                $q->select(DB::raw(1))->from('promocion_dias')
                    ->whereColumn('promocion_dias.promocion_id', 'promociones.id')
                    ->where(function ($w) use ($dia) {
                        $w->where(fn ($s) => $s->where('promociones.modalidad', Promocion::SEMANAL)->where('promocion_dias.dia_semana', $dia->dayOfWeekIso))
                            ->orWhere(fn ($s) => $s->where('promociones.modalidad', Promocion::FECHAS)->where('promocion_dias.fecha', $dia->toDateString()))
                            ->orWhere(fn ($s) => $s->where('promociones.modalidad', Promocion::MENSUAL)->where('promocion_dias.dia_mes', $dia->day));
                    });
            })
            ->with('alcances')
            ->orderBy('id');
        if ($ids !== null) {
            $consulta->whereIn('id', $ids);
        }

        return $consulta->get();
    }

    /** @param  Collection<int, Promocion>  $promociones */
    public static function paraProducto(Producto $producto, Collection $promociones): PrecioComercial
    {
        $original = Dinero::desdeBaseDeDatos($producto->getRawOriginal('precio'));
        $categoria = self::normalizarCategoria($producto->categoria);
        $mejor = null;
        $mejorCentesimas = 0;

        foreach ($promociones as $promocion) {
            if (! self::alcanza($promocion, (int) $producto->id, $categoria)) {
                continue;
            }
            $centesimas = self::centesimasDesdeTexto($promocion->porcentajeTexto());
            // Mayor porcentaje; a igualdad, la de menor id (ya vienen ordenadas)
            if ($centesimas > $mejorCentesimas) {
                $mejor = $promocion;
                $mejorCentesimas = $centesimas;
            }
        }

        if (! $mejor) {
            return PrecioComercial::sinPromocion($original);
        }

        $descuento = self::descuentoUnitario($original, $mejorCentesimas);
        if ($descuento <= 0) {
            return PrecioComercial::sinPromocion($original); // el truncado deja 0: no hay descuento real
        }

        return new PrecioComercial($original, (int) $mejor->id, $mejor->nombre, $mejorCentesimas, $descuento);
    }

    private static function alcanza(Promocion $promocion, int $productoId, string $categoria): bool
    {
        if ($promocion->alcance === Promocion::TODOS) {
            return true;
        }
        foreach ($promocion->alcances as $alcance) {
            if ($promocion->alcance === Promocion::PRODUCTOS && (int) $alcance->producto_id === $productoId) {
                return true;
            }
            if ($promocion->alcance === Promocion::CATEGORIAS && $alcance->categoria !== null
                && self::normalizarCategoria($alcance->categoria) === $categoria && $categoria !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Descuento de una unidad: precio x porcentaje, truncado al peso entero.
     * Ej.: 30.000 x 5 % = 1.500; 12.345 x 7,5 % = 925,875 => 925.
     */
    public static function descuentoUnitario(int $originalCentavos, int $centesimas): int
    {
        if ($originalCentavos <= 0 || $centesimas <= 0) {
            return 0;
        }
        // centavos x (centésimas / 10000) => centavos exactos; / 100 => pesos truncados
        $pesos = intdiv($originalCentavos * $centesimas, 1_000_000);

        return $pesos * 100;
    }

    /**
     * Resumen comercial de las líneas registradas de un pedido o venta, en
     * centavos: subtotal antes de descuentos, descuentos y total neto (que es
     * la suma de precio_unitario x cantidad, la misma base que el cobro).
     *
     * @param  iterable<\App\Models\ProductoXFactura>  $items
     * @return array{bruto:int, descuento:int, neto:int}
     */
    public static function resumen(iterable $items): array
    {
        $bruto = $descuento = $neto = 0;
        foreach ($items as $item) {
            $comercial = PrecioComercial::desdeLinea($item);
            $cantidad = $item->getRawOriginal('cantidad');
            $lineaNeta = Dinero::subtotalLinea($item->getRawOriginal('precio_unitario'), $cantidad);
            $lineaDescuento = $comercial->tienePromocion() ? Dinero::subtotalLinea(Dinero::aDecimal($comercial->descuentoCentavos), $cantidad) : 0;
            $neto += $lineaNeta;
            $descuento += $lineaDescuento;
            $bruto += $lineaNeta + $lineaDescuento;
        }

        return ['bruto' => $bruto, 'descuento' => $descuento, 'neto' => $neto];
    }

    public static function normalizarCategoria(?string $categoria): string
    {
        return mb_strtolower(trim((string) $categoria));
    }

    /**
     * Valida un porcentaje de entrada: número positivo menor que 100 con máximo
     * dos decimales (0.01 a 99.99). Devuelve el texto DECIMAL ("5.00").
     */
    public static function validarPorcentaje(mixed $valor, string $campo = 'porcentaje'): string
    {
        $texto = match (true) {
            is_int($valor) => (string) $valor,
            is_string($valor) => trim($valor),
            // Número JSON (5.5): se toma su representación decimal exacta y se valida como texto
            is_float($valor) && is_finite($valor) => rtrim(rtrim(sprintf('%.6F', $valor), '0'), '.'),
            default => null,
        };
        if ($texto === null || ! preg_match('/^\d{1,2}(?:\.\d{1,2})?$/', $texto)) {
            throw ValidationException::withMessages([$campo => 'El porcentaje debe ser un número mayor que 0 y menor que 100, con máximo dos decimales (por ejemplo 5 o 12.5).']);
        }
        $centesimas = self::centesimasDesdeTexto($texto);
        if ($centesimas < self::PORCENTAJE_MINIMO || $centesimas > self::PORCENTAJE_MAXIMO) {
            throw ValidationException::withMessages([$campo => 'El porcentaje debe ser mayor que 0 y menor que 100.']);
        }

        return self::porcentajeTexto($centesimas);
    }

    /** "5.25" => 525 (sin float). */
    public static function centesimasDesdeTexto(string $texto): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d{1,2})\d*)?$/', trim($texto), $partes)) {
            return 0;
        }

        return (int) $partes[1] * 100 + (int) str_pad($partes[2] ?? '0', 2, '0');
    }

    /** 525 => "5.25". */
    public static function porcentajeTexto(int $centesimas): string
    {
        return intdiv($centesimas, 100).'.'.str_pad((string) ($centesimas % 100), 2, '0', STR_PAD_LEFT);
    }

    /** 500 => "5"; 525 => "5,25" (presentación). */
    public static function porcentajeCorto(int $centesimas): string
    {
        $resto = $centesimas % 100;

        return intdiv($centesimas, 100).($resto ? ','.rtrim(str_pad((string) $resto, 2, '0', STR_PAD_LEFT), '0') : '');
    }
}
