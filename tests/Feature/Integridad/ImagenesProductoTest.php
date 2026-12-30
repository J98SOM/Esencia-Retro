<?php

namespace Tests\Feature\Integridad;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as SolicitudHttp;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Fase 07: imágenes de productos con una sola implementación (App\Support\CloudinaryHelper)
 * para la pantalla de productos y la API, y configuración en config/services.php.
 *
 * Solo configuraciones ficticias: Cloudinary se simula con Http::fake y cualquier otra
 * solicitud HTTP falla (preventStrayRequests). El almacenamiento local usa una carpeta
 * pública temporal, no public/ del proyecto.
 */
class ImagenesProductoTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    private const URL_FICTICIA = 'cloudinary://clave-ficticia:secreto-ficticio@cuenta-ficticia';

    private string $publico;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prepararEscenario();
        Http::preventStrayRequests();
        $this->publico = sys_get_temp_dir().DIRECTORY_SEPARATOR.'esencia_f07_publico_'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->publico);
        $this->app->usePublicPath($this->publico);
        config(['services.cloudinary.url' => null]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->publico);
        parent::tearDown();
    }

    private function imagen(): UploadedFile
    {
        return UploadedFile::fake()->image('foto.png', 20, 20);
    }

    private function datos(array $extra = []): array
    {
        return $extra + ['nombre' => 'Producto foto', 'precio' => '12000', 'categoria' => 'snacks'];
    }

    private function archivosLocales(): array
    {
        return File::exists($this->publico.'/img/productos') ? File::files($this->publico.'/img/productos') : [];
    }

    private function cloudinaryResponde(array $cuerpo = ['secure_url' => 'https://res.cloudinary.com/cuenta-ficticia/image/upload/v1/nueva.png', 'public_id' => 'nueva']): void
    {
        config(['services.cloudinary.url' => self::URL_FICTICIA]);
        Http::fake(['https://api.cloudinary.com/*' => Http::response($cuerpo)]);
    }

    public function test_sin_configuracion_la_imagen_se_guarda_en_el_almacenamiento_local(): void
    {
        $this->actingAs($this->admin())->post('/admin/productos', $this->datos(['imagen' => $this->imagen()]))->assertRedirect('/admin/productos');
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/productos', $this->datos(['nombre' => 'API foto', 'imagen' => $this->imagen()]))->assertCreated();

        foreach (['Producto foto', 'API foto'] as $nombre) {
            $p = Producto::where('nombre', $nombre)->firstOrFail();
            $this->assertStringStartsWith('/img/productos/producto_', $p->imagen_url);
            $this->assertNull($p->imagen_public_id);
            $this->assertFileExists($this->publico.$p->imagen_url);
        }
        Http::assertNothingSent();
    }

    public function test_con_configuracion_se_sube_a_cloudinary_con_la_firma_y_la_cuenta_configuradas(): void
    {
        $this->cloudinaryResponde();

        $this->actingAs($this->admin())->post('/admin/productos', $this->datos(['imagen' => $this->imagen()]))->assertRedirect('/admin/productos');
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/productos', $this->datos(['nombre' => 'API foto', 'imagen' => $this->imagen()]))->assertCreated()
            ->assertJsonPath('imagen_public_id', 'nueva');

        foreach (['Producto foto', 'API foto'] as $nombre) {
            $p = Producto::where('nombre', $nombre)->firstOrFail();
            $this->assertSame('https://res.cloudinary.com/cuenta-ficticia/image/upload/v1/nueva.png', $p->imagen_url);
            $this->assertSame('nueva', $p->imagen_public_id);
        }
        $this->assertSame([], $this->archivosLocales());

        Http::assertSentCount(2);
        Http::assertSent(function (SolicitudHttp $s) {
            $campos = collect($s->data())->pluck('contents', 'name');

            return $s->method() === 'POST'
                && $s->url() === 'https://api.cloudinary.com/v1_1/cuenta-ficticia/image/upload'
                && $campos['api_key'] === 'clave-ficticia'
                && $campos['signature'] === sha1('timestamp='.$campos['timestamp'].'secreto-ficticio')
                && $campos->has('file');
        });
    }

    public function test_si_cloudinary_rechaza_la_subida_se_usa_el_almacenamiento_local(): void
    {
        $this->cloudinaryResponde(['error' => ['message' => 'Invalid Signature']]);

        $this->actingAs($this->admin())->post('/admin/productos', $this->datos(['imagen' => $this->imagen()]))->assertRedirect('/admin/productos');
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/productos', $this->datos(['nombre' => 'API foto', 'imagen' => $this->imagen()]))->assertCreated();

        $this->assertSame(2, Producto::whereNull('imagen_public_id')->where('imagen_url', 'like', '/img/productos/%')->count());
        $this->assertCount(2, $this->archivosLocales());
    }

    public function test_la_configuracion_se_lee_de_config_y_no_del_entorno(): void
    {
        // Con config:cache, env() devuelve null fuera de config/: solo cuenta config()
        putenv('CLOUDINARY_URL=cloudinary://otra:otra@cuenta-del-entorno');
        try {
            $this->cloudinaryResponde();
            $this->actingAs($this->admin())->post('/admin/productos', $this->datos(['imagen' => $this->imagen()]));
            Http::assertSent(fn (SolicitudHttp $s) => str_contains($s->url(), '/cuenta-ficticia/'));

            config(['services.cloudinary.url' => null]);
            $this->post('/admin/productos', $this->datos(['nombre' => 'Sin cuenta', 'imagen' => $this->imagen()]));
            $this->assertStringStartsWith('/img/productos/', Producto::where('nombre', 'Sin cuenta')->value('imagen_url'));
            Http::assertSentCount(1);
        } finally {
            putenv('CLOUDINARY_URL');
        }
    }

    public function test_la_pantalla_reemplaza_la_imagen_y_elimina_la_anterior_local_o_de_cloudinary(): void
    {
        $this->actingAs($this->admin())->post('/admin/productos', $this->datos(['imagen' => $this->imagen()]));
        $p = Producto::where('nombre', 'Producto foto')->firstOrFail();
        $anterior = $this->publico.$p->imagen_url;
        $this->assertFileExists($anterior);

        // Local -> local: el archivo anterior se elimina
        $this->post("/admin/productos/{$p->id}", $this->datos(['imagen' => $this->imagen()]))->assertRedirect('/admin/productos');
        $this->assertFileDoesNotExist($anterior);
        $this->assertCount(1, $this->archivosLocales());

        // Cloudinary -> Cloudinary: se elimina la anterior por su public_id
        $p->refresh()->update(['imagen_url' => 'https://res.cloudinary.com/cuenta-ficticia/image/upload/v1/vieja.png', 'imagen_public_id' => 'vieja']);
        $this->cloudinaryResponde();
        $this->post("/admin/productos/{$p->id}", $this->datos(['imagen' => $this->imagen()]))->assertRedirect('/admin/productos');
        $this->assertSame('nueva', $p->refresh()->imagen_public_id);
        Http::assertSent(fn (SolicitudHttp $s) => $s->method() === 'DELETE'
            && $s->url() === 'https://api.cloudinary.com/v1_1/cuenta-ficticia/resources/image/upload?'.http_build_query(['public_ids' => ['vieja']])
            && $s->hasHeader('Authorization', 'Basic '.base64_encode('clave-ficticia:secreto-ficticio')));
    }

    public function test_la_api_reemplaza_la_imagen_y_solo_elimina_la_anterior_de_cloudinary(): void
    {
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/productos', $this->datos(['imagen' => $this->imagen()]))->assertCreated();
        $p = Producto::where('nombre', 'Producto foto')->firstOrFail();
        $anterior = $this->publico.$p->imagen_url;

        // Comportamiento conservado: la API no elimina un archivo local anterior
        $this->postJson("/api/productos/{$p->id}", $this->datos(['_method' => 'PUT', 'imagen' => $this->imagen()]))->assertOk();
        $this->assertFileExists($anterior);
        $this->assertCount(2, $this->archivosLocales());

        $p->refresh()->update(['imagen_url' => 'https://res.cloudinary.com/cuenta-ficticia/image/upload/v1/vieja.png', 'imagen_public_id' => 'vieja']);
        $this->cloudinaryResponde();
        $this->postJson("/api/productos/{$p->id}", $this->datos(['_method' => 'PUT', 'imagen' => $this->imagen()]))->assertOk()
            ->assertJsonPath('imagen_public_id', 'nueva');
        Http::assertSent(fn (SolicitudHttp $s) => $s->method() === 'DELETE' && str_contains($s->url(), 'public_ids%5B0%5D=vieja'));
    }

    public function test_al_eliminar_un_producto_sin_historial_se_elimina_su_imagen(): void
    {
        $this->actingAs($this->admin())->post('/admin/productos', $this->datos(['imagen' => $this->imagen()]));
        $web = Producto::where('nombre', 'Producto foto')->firstOrFail();
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/productos', $this->datos(['nombre' => 'API foto', 'imagen' => $this->imagen()]))->assertCreated();
        $api = Producto::where('nombre', 'API foto')->firstOrFail();
        $this->assertCount(2, $this->archivosLocales());

        $this->actingAs($this->admin())->post("/admin/productos/{$web->id}/delete")->assertRedirect('/admin/productos');
        $this->deleteJson("/api/productos/{$api->id}")->assertOk()->assertJsonPath('resultado', 'eliminado');

        $this->assertSame([], $this->archivosLocales());
        $this->assertSame(0, Producto::count());

        // Una URL externa que no es de Cloudinary ni local nunca se toca
        $externo = Producto::create(['nombre' => 'Externo', 'categoria' => 'snacks', 'precio' => '1000.00', 'imagen_url' => 'https://ejemplo.invalid/a.png']);
        $this->deleteJson("/api/productos/{$externo->id}")->assertOk();
        Http::assertNothingSent();
    }
}
