<?php

namespace Tests\Feature\Interfaz;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Blade solo compila una directiva cuando no está pegada a una palabra:
 * "pedido@if(...)" se imprime tal cual en la interfaz. Esta prueba revisa
 * todas las vistas para que ninguna directiva quede pegada al texto anterior.
 */
class DirectivasBladeTest extends TestCase
{
    public function test_ninguna_vista_tiene_directivas_pegadas_a_una_palabra(): void
    {
        $directivas = 'if|elseif|else|endif|unless|endunless|isset|endisset|empty|endempty|foreach|endforeach|forelse|endforelse|for|endfor|while|endwhile|php|endphp|can|endcan|auth|endauth|guest|endguest';
        $patron = '/[\p{L}\p{N}_)]@('.$directivas.')\b/u';
        $hallazgos = [];

        foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $archivo) {
            foreach (preg_split('/\R/', $archivo->getContents()) as $i => $linea) {
                if (preg_match($patron, $linea)) {
                    $hallazgos[] = $archivo->getRelativePathname().':'.($i + 1);
                }
            }
        }

        $this->assertSame([], $hallazgos, 'Directivas Blade pegadas a una palabra (se mostrarían como texto)');
    }
}
