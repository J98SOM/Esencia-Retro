<?php

namespace Tests\Feature\Rendimiento;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Fase 06: estilos, fuentes e iconos se sirven desde la compilación local de Vite.
 */
class RecursosLocalesTest extends TestCase
{
    private function archivos(string $dir, string $patron): iterable
    {
        return (new Finder)->files()->in(resource_path($dir))->name($patron);
    }

    public function test_las_vistas_no_cargan_tailwind_ni_fuentes_desde_cdn(): void
    {
        foreach ($this->archivos('views', '*.blade.php') as $archivo) {
            $contenido = $archivo->getContents();
            foreach (['cdn.tailwindcss.com', 'fonts.googleapis.com', 'fonts.gstatic.com', 'tailwind.config'] as $externo) {
                $this->assertStringNotContainsString($externo, $contenido, "{$archivo->getRelativePathname()} usa $externo");
            }
        }
    }

    public function test_todo_icono_usado_esta_en_el_subconjunto_de_la_fuente(): void
    {
        $lista = array_filter(array_map('trim', file(resource_path('fonts/material-symbols/iconos.txt'))),
            fn ($l) => $l !== '' && $l[0] !== '#');
        $this->assertFileExists(resource_path('fonts/material-symbols/material-symbols-outlined-subconjunto.woff2'));

        $usados = [];
        foreach ([...$this->archivos('views', '*.blade.php'), ...$this->archivos('js', '*.js')] as $archivo) {
            preg_match_all('/material-symbols-outlined[^>]*>\s*([a-z0-9_]+)\s*</', $archivo->getContents(), $m);
            foreach ($m[1] as $icono) {
                $usados[$icono] = $archivo->getRelativePathname();
            }
        }
        $this->assertGreaterThan(50, count($usados));
        foreach ($usados as $icono => $origen) {
            $this->assertContains($icono, $lista, "El icono '$icono' ($origen) no está en el subconjunto: añadirlo a iconos.txt y regenerar la fuente");
        }
    }
}
