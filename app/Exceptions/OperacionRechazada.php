<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Regla de negocio incumplida en una venta, cobro, pedido o turno de caja.
 *
 * Se lanza DENTRO de la transacción de la operación para que todos sus cambios
 * se reviertan. Laravel la convierte en respuesta con render(): JSON para
 * peticiones AJAX/API y redirección con mensaje para formularios web.
 */
class OperacionRechazada extends RuntimeException
{
    public function __construct(string $mensaje, private int $estado = 422, private ?string $redireccion = null)
    {
        parent::__construct($mensaje);
    }

    public static function conflicto(string $mensaje, ?string $redireccion = null): self
    {
        return new self($mensaje, 409, $redireccion);
    }

    public function estado(): int
    {
        return $this->estado;
    }

    public function render(Request $request): Response
    {
        if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json(['success' => false, 'message' => $this->getMessage()], $this->estado);
        }

        $destino = $this->redireccion ? redirect()->to($this->redireccion) : redirect()->back();

        return $destino->with('error', $this->getMessage())->setStatusCode(302);
    }
}
