<?php

namespace Tests\Feature\Integridad;

use Tests\TestCase;

/**
 * Etapa 05.3, punto 9: una venta o un cobro pendiente solo se descarta con una
 * confirmación fiable del servidor. Un 200 sin JSON o sin los datos de
 * confirmación, una redirección a una pantalla HTML, un JSON inválido, una
 * saturación (429) o un 5xx no prueban que la operación original falló.
 *
 * El comportamiento se comprueba en el navegador (pruebas CDP de la etapa); aquí
 * se fija que las tres pantallas usan la misma clasificación y sus reglas.
 */
class CobrosRespuestasIncompletasTest extends TestCase
{
    private function modulo(): string
    {
        return file_get_contents(resource_path('js/cobros-pendientes.js'));
    }

    public function test_el_modulo_clasifica_solo_confirmaciones_y_rechazos_fiables(): void
    {
        $js = $this->modulo();

        $this->assertStringContainsString('export function clasificarRespuesta(respuesta, datos, jsonValido)', $js);
        $this->assertStringContainsString('export async function leerRespuesta(respuesta)', $js);
        // Solo JSON declarado por el servidor y que sea un objeto
        $this->assertStringContainsString("if (!/application\\/(.+\\+)?json/i.test(tipo))", $js);
        $this->assertStringContainsString('!Array.isArray(datos)', $js);
        // Una redirección (p. ej. a la pantalla de inicio de sesión) nunca es fiable
        $this->assertStringContainsString('const fiable = jsonValido && !respuesta.redirected;', $js);
        // Confirmación: 2xx con factura_id; rechazo: solo códigos que revierten la operación
        $this->assertStringContainsString('fiable && respuesta.ok && entero(datos.factura_id) && datos.success !== false', $js);
        $this->assertStringContainsString('export const ESTADOS_RECHAZO = [400, 404, 409, 410, 422];', $js);
        $this->assertStringNotContainsString('429', $this->extraer($js, 'ESTADOS_RECHAZO = [', ']'));
        // Todo lo demás conserva la operación
        $this->assertStringContainsString("return { estado: 'desconocido', motivo, status };", $js);
    }

    public function test_caja_y_cobro_de_mesa_usan_la_clasificacion_comun(): void
    {
        $caja = file_get_contents(resource_path('js/pages/caja.js'));
        $this->assertStringContainsString('lectura = await leerRespuesta(respuesta);', $caja);
        $this->assertStringContainsString('const r = clasificarRespuesta(respuesta, datos, lectura.jsonValido);', $caja);
        $this->assertStringNotContainsString('respuesta.json().catch', $caja);
        // La venta pendiente solo se borra si el resultado es confirmado o un rechazo fiable
        $enviar = $this->extraer($caja, 'async function enviar(op, ventana) {', "\n    }\n");
        $this->assertSame(2, substr_count($enviar, 'escribirJson(localStorage, CLAVE_PENDIENTE, null);'));
        $this->assertStringContainsString("if (r.estado === 'confirmado') {", $enviar);
        $this->assertStringContainsString("if (r.estado === 'desconocido') {", $enviar);

        $checkout = file_get_contents(resource_path('views/checkout/index.blade.php'));
        $this->assertStringContainsString('lectura = await CP.leerRespuesta(respuesta);', $checkout);
        $this->assertStringContainsString("if (resultado.estado !== 'rechazado') {", $checkout);
        $this->assertStringNotContainsString('respuesta.json().catch', $checkout);

        $modulo = $this->modulo();
        $this->assertStringContainsString('lectura = await leerRespuesta(respuesta);', $this->extraer($modulo, 'export async function enviarCobroPendiente', "\n}\n"));
        $this->assertStringNotContainsString('respuesta.json().catch', $modulo);
    }

    private function extraer(string $texto, string $desde, string $hasta): string
    {
        $inicio = strpos($texto, $desde);
        $this->assertNotFalse($inicio, "No se encontró: {$desde}");
        $fin = strpos($texto, $hasta, $inicio + strlen($desde));

        return substr($texto, $inicio, ($fin === false ? strlen($texto) : $fin) - $inicio);
    }
}
