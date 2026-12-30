<?php

namespace App\Support;

use App\Http\Middleware\AutorizarPermiso;
use App\Models\Mesa;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Control de acceso a mesas administrativas (es_admin = true).
 *
 * - Solo los roles con "mesas.administrativas" pueden operarlas.
 * - Si la mesa tiene contraseña, además debe haberse verificado en el servidor
 *   (POST verify-password) durante la sesión actual.
 */
final class AccesoMesas
{
    private const SESION = 'mesas_admin_desbloqueadas';

    /**
     * Devuelve una respuesta de denegación, o null si el acceso está permitido.
     */
    public static function verificar(Request $request, Mesa $mesa): ?Response
    {
        if (! $mesa->es_admin) {
            return null;
        }

        if (! Gate::allows('mesas.administrativas')) {
            return AutorizarPermiso::denegar($request, 'No tienes permisos para acceder a esta mesa.');
        }

        if (! empty($mesa->password) && ! self::estaDesbloqueada($request, $mesa)) {
            $mensaje = 'Debes verificar la contraseña de la mesa administrativa.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $mensaje], 403);
            }

            return redirect()->route('admin.mesas')->with('acceso_denegado', $mensaje);
        }

        return null;
    }

    public static function desbloquear(Request $request, Mesa $mesa): void
    {
        $ids = $request->session()->get(self::SESION, []);
        $ids[] = (int) $mesa->id;
        $request->session()->put(self::SESION, array_values(array_unique($ids)));
    }

    public static function estaDesbloqueada(Request $request, Mesa $mesa): bool
    {
        return $request->hasSession()
            && in_array((int) $mesa->id, $request->session()->get(self::SESION, []), true);
    }

    /**
     * Mesas activas visibles para el usuario (las administrativas solo con permiso), con su
     * último pedido. La usan Dashboard y Mesas, y sus actualizaciones parciales (fase 06).
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Mesa>
     */
    public static function visiblesConUltimoPedido()
    {
        return Mesa::activos()->with(['latestFactura.productos.producto'])
            ->when(! Gate::allows('mesas.administrativas'), fn ($q) => $q->where('es_admin', false))
            ->orderByRaw('LENGTH(nombre) ASC')
            ->orderBy('nombre', 'ASC')
            ->get();
    }
}
