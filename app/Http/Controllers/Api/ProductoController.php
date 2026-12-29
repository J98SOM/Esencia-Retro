<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Producto;
use App\Support\Catalogo\Catalogo;
use App\Support\Catalogo\ValidacionProducto;
use App\Support\CloudinaryHelper;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ProductoController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) ($request->query('q') ?? $request->query('search') ?? ''));
        if ($q) {
            $query = $this->catalogo($request);
            if (is_numeric($q)) {
                $query->where(fn ($w) => $w->where('id', $q)->orWhere('nombre', 'like', "%{$q}%"));
            } else {
                $query->where('nombre', 'like', "%{$q}%");
            }
            $results = $query->select('id', 'nombre', 'categoria', 'precio', 'imagen_url')->limit(15)->get();

            return response()->json($results);
        }

        return response()->json($this->catalogo($request)->select('id', 'nombre', 'categoria', 'precio', 'imagen_url', 'archivado_at')->get());
    }

    public function store(Request $request)
    {
        $data = $request->validate(ValidacionProducto::reglas() + [
            'imagen' => 'nullable|file|image|max:5120',
        ]);
        $data['precio'] = ValidacionProducto::precio($data['precio']);

        try {
            if ($request->hasFile('imagen')) {
                // Cloudinary o, sin configuración o si falla, almacenamiento local
                $subida = CloudinaryHelper::upload($request->file('imagen'));
                $data['imagen_url'] = $subida['secure_url'];
                $data['imagen_public_id'] = $subida['public_id'];
            }

            $producto = Producto::create([
                'nombre' => $data['nombre'],
                'categoria' => $data['categoria'],
                'precio' => $data['precio'],
                'imagen_url' => $data['imagen_url'] ?? null,
                'imagen_public_id' => $data['imagen_public_id'] ?? null,
            ]);

            return response()->json($producto, 201);
        } catch (\Exception $e) {
            Log::error('Producto store error: '.$e->getMessage());

            return response()->json(['message' => 'Error al guardar producto'], 500);
        }
    }

    public function show(Producto $producto)
    {
        return response()->json($producto);
    }

    public function update(Request $request, Producto $producto)
    {
        $data = $request->validate(ValidacionProducto::reglas() + [
            'imagen' => 'nullable|file|image|max:5120',
        ]);
        $data['precio'] = ValidacionProducto::precio($data['precio']);
        ValidacionProducto::verificarCambioCategoria($producto, $data['categoria']);

        try {
            if ($request->hasFile('imagen')) {
                // La API solo elimina la imagen anterior si está en Cloudinary (un archivo
                // local anterior se conserva, a diferencia de la pantalla de productos)
                if ($producto->imagen_public_id) {
                    CloudinaryHelper::delete($producto->imagen_public_id);
                }
                $subida = CloudinaryHelper::upload($request->file('imagen'));
                $data['imagen_url'] = $subida['secure_url'];
                $data['imagen_public_id'] = $subida['public_id'];
            }

            $producto->update([
                'nombre' => $data['nombre'],
                'categoria' => $data['categoria'],
                'precio' => $data['precio'],
                'imagen_url' => $data['imagen_url'] ?? $producto->imagen_url,
                'imagen_public_id' => $data['imagen_public_id'] ?? $producto->imagen_public_id,
            ]);

            return response()->json($producto);
        } catch (\Exception $e) {
            Log::error('Producto update error: '.$e->getMessage());

            return response()->json(['message' => 'Error al actualizar producto'], 500);
        }
    }

    public function destroy(Producto $producto)
    {
        // Con historial se archiva (las facturas anteriores lo conservan); sin historial se elimina
        $resultado = Catalogo::eliminarProducto($producto->id);
        try {
            if ($resultado === Catalogo::ELIMINADO) {
                CloudinaryHelper::deleteProductImage($producto);
            }

            return response()->json(['message' => Catalogo::mensaje($resultado, 'producto'), 'resultado' => $resultado]);
        } catch (\Exception $e) {
            Log::error('Producto destroy error: '.$e->getMessage());

            return response()->json(['message' => 'Error al eliminar producto'], 500);
        }
    }

    /**
     * Productos disponibles para vender. Los archivados solo se listan para la
     * administración con ?incluir_archivados=1.
     */
    private function catalogo(Request $request)
    {
        return $request->boolean('incluir_archivados') && Gate::allows('productos.administrar')
            ? Producto::query()
            : Producto::activos();
    }
}
