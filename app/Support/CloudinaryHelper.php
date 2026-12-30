<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Almacenamiento de las imágenes de productos (web y API).
 *
 * - Con config('services.cloudinary.url') (CLOUDINARY_URL) las imágenes se suben a
 *   Cloudinary. Sin configuración, o si la subida falla, se guardan en
 *   public/img/productos (almacenamiento local alternativo).
 * - La configuración se lee de config/services.php: compatible con config:cache
 *   (antes se leía con getenv/$_ENV/env aquí y con env() en la API de productos).
 * - Las URLs de entrega al tamaño mostrado son de App\Support\Imagenes\Cloudinary;
 *   la imagen original subida no se modifica.
 */
class CloudinaryHelper
{
    private const API = 'https://api.cloudinary.com/v1_1/';

    /**
     * Sube la imagen. Si Cloudinary no está configurado o no devuelve la URL, la guarda
     * en el almacenamiento local (public_id nulo).
     *
     * @return array{secure_url: string, public_id: ?string}
     */
    public static function upload($file): array
    {
        $cuenta = self::config();
        if (! $cuenta) {
            return self::local($file);
        }

        try {
            $timestamp = time();
            $respuesta = Http::asMultipart()
                ->attach('file', file_get_contents($file->getRealPath()), $file->getClientOriginalName(), ['Content-Type' => $file->getMimeType()])
                ->post(self::API.$cuenta['cloud_name'].'/image/upload', [
                    'api_key' => $cuenta['api_key'],
                    'timestamp' => $timestamp,
                    'signature' => sha1('timestamp='.$timestamp.$cuenta['api_secret']),
                ]);

            $decoded = $respuesta->json();
            if (is_array($decoded) && isset($decoded['secure_url'])) {
                return [
                    'secure_url' => $decoded['secure_url'],
                    'public_id' => $decoded['public_id'] ?? null,
                ];
            }

            Log::error('Cloudinary upload failed: '.$respuesta->body());
        } catch (\Exception $e) {
            Log::error('Cloudinary upload exception: '.$e->getMessage());
        }

        return self::local($file);
    }

    /** Elimina una imagen de Cloudinary por su public_id. Sin configuración no hace nada. */
    public static function delete($publicId): bool
    {
        if (! $publicId) {
            return false;
        }

        $cuenta = self::config();
        if (! $cuenta) {
            return false;
        }

        try {
            Http::withBasicAuth($cuenta['api_key'], $cuenta['api_secret'])
                ->delete(self::API.$cuenta['cloud_name'].'/resources/image/upload?'.http_build_query(['public_ids' => [$publicId]]));

            return true;
        } catch (\Exception $e) {
            Log::error('Cloudinary delete exception: '.$e->getMessage());

            return false;
        }
    }

    /**
     * Elimina la imagen actual de un producto: en Cloudinary si tiene public_id; si no,
     * el archivo local de public/img/productos (nunca una URL externa).
     */
    public static function deleteProductImage($producto): void
    {
        if ($producto->imagen_public_id) {
            self::delete($producto->imagen_public_id);

            return;
        }

        if (! $producto->imagen_url) {
            return;
        }

        $path = parse_url($producto->imagen_url, PHP_URL_PATH);
        if (! $path) {
            return;
        }

        if (str_starts_with($path, '/img/productos/')) {
            $fullPath = public_path(ltrim($path, '/'));
            if (is_file($fullPath)) {
                unlink($fullPath);
            }
        }
    }

    /** @return array{secure_url: string, public_id: null} */
    private static function local($file): array
    {
        return ['secure_url' => self::storeLocal($file), 'public_id' => null];
    }

    protected static function storeLocal($file): string
    {
        $directory = public_path('img/productos');

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $filename = uniqid('producto_', true).'_'.$file->getClientOriginalName();
        $file->move($directory, $filename);

        return '/img/productos/'.$filename;
    }

    /** @return array{api_key: string, api_secret: string, cloud_name: string}|null */
    protected static function config(): ?array
    {
        $url = config('services.cloudinary.url');

        if (! is_string($url) || $url === '') {
            return null;
        }

        if (! preg_match('/^cloudinary:\/\/([^:]+):([^@]+)@([^\/]+)$/', $url, $matches)) {
            return null;
        }

        return [
            'api_key' => rawurldecode($matches[1]),
            'api_secret' => rawurldecode($matches[2]),
            'cloud_name' => rawurldecode($matches[3]),
        ];
    }
}
