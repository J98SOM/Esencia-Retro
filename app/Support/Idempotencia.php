<?php

namespace App\Support;

use App\Exceptions\OperacionRechazada;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Idempotencia de ventas y cobros.
 *
 * Cada operación lleva una clave generada una sola vez por el cliente (o por el
 * servidor al mostrar el formulario). Dentro de la MISMA transacción que la
 * venta se inserta primero el registro (operacion, clave), con índice único:
 *
 * - Reintento tras éxito (doble clic, reenvío, reconexión): el INSERT choca con
 *   el índice y se devuelve la respuesta guardada, sin repetir la operación.
 * - Peticiones simultáneas con la misma clave: MySQL bloquea la segunda en el
 *   índice hasta que la primera confirma; entonces recibe la misma respuesta.
 *   Si la primera falla y se revierte, la segunda se ejecuta normalmente.
 * - Dos ventas legítimas idénticas: llevan claves distintas y ambas se crean.
 * - Misma clave con datos distintos: se rechaza (422), no se reutiliza.
 *
 * Solo se guardan operaciones exitosas: un rechazo de negocio revierte también
 * el registro de la clave, y el cliente puede corregir y reintentar.
 */
final class Idempotencia
{
    public const PATRON = '/^[A-Za-z0-9][A-Za-z0-9_.:\-]{7,99}$/';

    /** Lee la clave de la cabecera Idempotency-Key o del campo idempotency_key. */
    public static function claveDe(Request $request, array $invoice = []): string
    {
        $clave = $request->header('Idempotency-Key')
            ?? $request->input('idempotency_key')
            ?? ($invoice['idempotency_key'] ?? null);

        if (! is_string($clave) || ! preg_match(self::PATRON, $clave)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Falta la clave de idempotencia de la operación (8 a 100 caracteres: letras, números, "-", "_", ".", ":"). '
                    .'Si estás en un formulario, recarga la página.',
            ]);
        }

        return $clave;
    }

    /**
     * Resultado ya confirmado para esta clave (o null si no existe todavía).
     *
     * Permite responder un reintento ANTES de validaciones que dependen del
     * estado actual (producto archivado, precio o catálogo cambiados): la venta
     * ya se registró con los datos de entonces y el reintento debe recibirla, no
     * un rechazo que la haría parecer no registrada. Misma clave con otros
     * datos: 422, igual que en ejecutar().
     */
    public static function previa(string $operacion, string $clave, array $datosHuella): ?array
    {
        $previo = DB::table('operaciones_idempotentes')
            ->where('operacion', $operacion)->where('clave', $clave)
            ->whereNotNull('respuesta')
            ->first();
        if (! $previo) {
            return null;
        }
        if (! hash_equals($previo->huella, self::huella($operacion, $datosHuella))) {
            throw new OperacionRechazada(
                'La clave de idempotencia ya se utilizó para una operación diferente. Recarga e intenta de nuevo.',
                422
            );
        }

        return (array) json_decode((string) $previo->respuesta, true);
    }

    private static function huella(string $operacion, array $datosHuella): string
    {
        return hash('sha256', json_encode([auth()->id(), $operacion, $datosHuella]));
    }

    /**
     * Ejecuta la operación una sola vez por clave. $operacion devuelve el arreglo
     * de respuesta (puede incluir 'factura_id'). El resultado indica si fue un
     * reintento ('repetida' => true).
     *
     * @return array{datos: array, repetida: bool}
     */
    public static function ejecutar(string $operacion, string $clave, array $datosHuella, Closure $accion): array
    {
        $usuarioId = auth()->id();
        $huella = self::huella($operacion, $datosHuella);

        return DB::transaction(function () use ($operacion, $clave, $usuarioId, $huella, $accion) {
            try {
                $registroId = DB::table('operaciones_idempotentes')->insertGetId([
                    'operacion' => $operacion,
                    'clave' => $clave,
                    'user_id' => $usuarioId,
                    'huella' => $huella,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Lectura bloqueante COMPARTIDA: ve la versión confirmada más reciente.
                // El INSERT duplicado ya dejó un bloqueo compartido sobre la clave;
                // pedir uno exclusivo (FOR UPDATE) obligaba a varios reintentos
                // simultáneos a "subir" de compartido a exclusivo a la vez y se
                // interbloqueaban (error 500 intermitente en la prueba de concurrencia).
                $previo = DB::table('operaciones_idempotentes')
                    ->where('operacion', $operacion)->where('clave', $clave)
                    ->sharedLock()->first();

                if (! $previo || ! hash_equals($previo->huella, $huella)) {
                    throw new OperacionRechazada(
                        'La clave de idempotencia ya se utilizó para una operación diferente. Recarga e intenta de nuevo.',
                        422
                    );
                }

                return ['datos' => (array) json_decode((string) $previo->respuesta, true), 'repetida' => true];
            }

            $datos = $accion();

            DB::table('operaciones_idempotentes')->where('id', $registroId)->update([
                'factura_id' => $datos['factura_id'] ?? null,
                'estado_http' => 200,
                'respuesta' => json_encode($datos, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);

            return ['datos' => $datos, 'repetida' => false];
        }, 3);
    }
}
