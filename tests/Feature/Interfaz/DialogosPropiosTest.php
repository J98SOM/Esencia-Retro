<?php

namespace Tests\Feature\Interfaz;

use App\Models\Producto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Seguridad\ConUsuariosPorRol;
use Tests\TestCase;

/**
 * Etapa 05.3.1 (ajustes de interfaz): la aplicación usa sus propios diálogos
 * (resources/js/dialogo.js) en lugar de window.alert / confirm / prompt.
 * La impresión de recibos (window.print) sigue siendo la del navegador.
 */
class DialogosPropiosTest extends TestCase
{
    use ConUsuariosPorRol, RefreshDatabase;

    /** Archivos sin uso: no se cargan en ninguna página (layout inexistente / sin entrada de Vite). */
    private const SIN_USO = [
        'resources/js/alquiler_list.js',
        'resources/views/mesas/index.blade.php',
    ];

    public function test_ninguna_pantalla_usa_alert_confirm_ni_prompt_nativos(): void
    {
        $hallazgos = [];
        foreach (['resources/js', 'resources/views'] as $carpeta) {
            $iterador = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($carpeta), \FilesystemIterator::SKIP_DOTS));
            foreach ($iterador as $archivo) {
                $relativo = str_replace('\\', '/', substr($archivo->getPathname(), strlen(base_path()) + 1));
                if (! preg_match('/\.(js|php)$/', $relativo) || in_array($relativo, self::SIN_USO, true)) {
                    continue;
                }
                foreach (file($archivo->getPathname()) as $n => $linea) {
                    // alert( / confirm( / prompt( sueltos o como window.x( (no métodos propios como .confirmar( )
                    if (preg_match('/(?<![\w.$])(?:window\s*\.\s*)?(alert|confirm|prompt)\s*\(/', $linea)) {
                        $hallazgos[] = $relativo.':'.($n + 1).': '.trim($linea);
                    }
                }
            }
        }

        $this->assertSame([], $hallazgos, "Diálogos nativos encontrados:\n".implode("\n", $hallazgos));
    }

    public function test_el_componente_se_carga_en_el_layout_y_en_el_cobro(): void
    {
        $this->assertStringContainsString("import './dialogo';", file_get_contents(resource_path('js/app.js')));
        $this->assertStringContainsString("'resources/js/dialogo.js'", file_get_contents(resource_path('views/checkout/index.blade.php')));
        $this->assertStringContainsString("'resources/js/dialogo.js'", file_get_contents(base_path('vite.config.js')));
    }

    public function test_eliminar_pide_confirmacion_propia_con_el_nombre_escapado(): void
    {
        $this->prepararEscenario();
        Producto::create(['nombre' => 'Mojito "doble" <b>', 'precio' => 30000, 'categoria' => 'Cocteles']);
        $this->actingAs($this->admin());

        $html = $this->get('/admin/productos')->assertOk()->getContent();
        $this->assertStringNotContainsString('return confirm(', $html);
        $this->assertStringContainsString('data-confirmar-titulo="Eliminar producto" data-confirmar-boton="Eliminar"', $html);
        $this->assertStringContainsString('data-confirmar="¿Eliminar el producto Mojito &quot;doble&quot; &lt;b&gt;?', $html);
    }
}
