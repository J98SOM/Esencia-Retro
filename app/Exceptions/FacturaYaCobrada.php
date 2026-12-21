<?php

namespace App\Exceptions;

use App\Support\AccesoFacturas;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Intento de cobro normal sobre una factura ya pagada (409, para todos los roles). */
class FacturaYaCobrada extends OperacionRechazada
{
    public function __construct()
    {
        parent::__construct(AccesoFacturas::MENSAJE_YA_COBRADA, 409);
    }

    public function render(Request $request): Response
    {
        return AccesoFacturas::respuestaYaCobrada($request);
    }
}
