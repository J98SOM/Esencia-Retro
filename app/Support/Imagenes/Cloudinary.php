<?php

namespace App\Support\Imagenes;

/**
 * URLs de entrega de Cloudinary al tamaño en que se muestran (fase 06).
 *
 * Las fotos de productos se guardan en Cloudinary tal como se subieron (a menudo de
 * varios megabytes) y se mostraban así en miniaturas de 40 a 200 píxeles. Cloudinary
 * genera al vuelo una versión transformada si la URL lo indica:
 *
 *   https://res.cloudinary.com/<cuenta>/image/upload/v123/foto.jpg
 *   https://res.cloudinary.com/<cuenta>/image/upload/c_limit,w_400,f_auto,q_auto/v123/foto.jpg
 *
 *  - c_limit,w_N: como máximo N píxeles de ancho, sin agrandar ni recortar (el recorte
 *    visual lo sigue haciendo object-cover en la vista);
 *  - f_auto,q_auto: formato y calidad adecuados para cada navegador (WebP/AVIF).
 *
 * La imagen original almacenada no se modifica ni se reemplaza. Las URLs que no son de
 * entrega de imágenes de Cloudinary, o que ya tienen una transformación, se devuelven
 * sin cambios.
 */
final class Cloudinary
{
    private const PATRON = '#^(https://res\.cloudinary\.com/[A-Za-z0-9_-]+/image/upload/)(.+)$#';

    public static function url(?string $url, int $ancho): ?string
    {
        if ($url === null || $url === '' || $ancho <= 0 || ! preg_match(self::PATRON, $url, $m)) {
            return $url;
        }
        $primerSegmento = explode('/', $m[2], 2)[0];
        // Ya transformada (p. ej. "w_200,c_fill"): se respeta tal cual
        if (preg_match('#(^|,)[a-z]{1,3}_[^/]*#', $primerSegmento) && ! preg_match('#^v\d+$#', $primerSegmento)) {
            return $url;
        }

        return $m[1].'c_limit,w_'.$ancho.',f_auto,q_auto/'.$m[2];
    }

    /**
     * Atributo srcset con varios anchos (el navegador elige según el tamaño mostrado y la
     * densidad de la pantalla). Vacío si la URL no es transformable.
     *
     * @param  int[]  $anchos
     */
    public static function srcset(?string $url, array $anchos): string
    {
        if (self::url($url, 1) === $url) {
            return '';
        }

        return implode(', ', array_map(fn (int $a) => self::url($url, $a).' '.$a.'w', $anchos));
    }
}
