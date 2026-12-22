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
    /** Código estable para la interfaz (p. ej. "turno_cambiado"); el texto visible sigue siendo el mensaje. */
    private ?string $codigo = null;

    public function __construct(string $mensaje, private int $estado = 422, private ?string $redireccion = null)
    {
        parent::__construct($mensaje);
    }

    public function conCodigo(string $codigo): static
    {
        $this->codigo = $codigo;

        return $this;
    }

    public function codigo(): ?string
    {
        return $this->codigo;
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
            $cuerpo = ['success' => false, 'message' => $this->getMessage()];
            if ($this->codigo !== null) {
                $cuerpo['codigo'] = $this->codigo;
            }

            return response()->json($cuerpo, $this->estado);
        }

        $destino = $this->redireccion ? redirect()->to($this->redireccion) : redirect()->back();

        return $destino->with('error', $this->getMessage())->setStatusCode(302);
    }
}
