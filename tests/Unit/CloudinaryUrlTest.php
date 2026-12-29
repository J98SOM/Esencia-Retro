<?php

namespace Tests\Unit;

use App\Support\Imagenes\Cloudinary;
use PHPUnit\Framework\TestCase;

class CloudinaryUrlTest extends TestCase
{
    private const BASE = 'https://res.cloudinary.com/cuenta-demo/image/upload/';

    public function test_inserta_la_transformacion_conservando_version_y_carpetas(): void
    {
        $this->assertSame(self::BASE.'c_limit,w_400,f_auto,q_auto/v1700000123/productos/foto.jpg',
            Cloudinary::url(self::BASE.'v1700000123/productos/foto.jpg', 400));
        $this->assertSame(self::BASE.'c_limit,w_160,f_auto,q_auto/productos/foto.png',
            Cloudinary::url(self::BASE.'productos/foto.png', 160));
    }

    public function test_no_modifica_urls_ajenas_vacias_o_ya_transformadas(): void
    {
        $this->assertNull(Cloudinary::url(null, 400));
        $this->assertSame('', Cloudinary::url('', 400));
        foreach ([
            'https://lh3.googleusercontent.com/aida-public/abc',
            'http://res.cloudinary.com/cuenta/image/upload/v1/foto.jpg',
            'https://res.cloudinary.com/cuenta/video/upload/v1/clip.mp4',
            '/storage/productos/foto.jpg',
            self::BASE.'w_200,c_fill/v1/foto.jpg',
            self::BASE.'c_limit,w_400,f_auto,q_auto/v1/foto.jpg',
        ] as $url) {
            $this->assertSame($url, Cloudinary::url($url, 400), $url);
        }
    }

    public function test_srcset_con_varios_anchos_y_vacio_si_no_es_transformable(): void
    {
        $url = self::BASE.'v1/foto.jpg';
        $this->assertSame(
            self::BASE.'c_limit,w_160,f_auto,q_auto/v1/foto.jpg 160w, '.self::BASE.'c_limit,w_320,f_auto,q_auto/v1/foto.jpg 320w',
            Cloudinary::srcset($url, [160, 320]));
        $this->assertSame('', Cloudinary::srcset(null, [160]));
        $this->assertSame('', Cloudinary::srcset('https://example.test/foto.jpg', [160]));
    }
}
