<?php

namespace App\Http\Controllers;

use App\Models\Producto;
use App\Support\Catalogo\Catalogo;
use App\Support\Catalogo\ValidacionProducto;
use App\Support\CloudinaryHelper;
use Illuminate\Http\Request;

/**
 * Pantalla de productos (web). La API equivalente es Api\ProductoController; ambas
 * validan con ValidacionProducto y guardan imágenes con CloudinaryHelper.
 */
class ProductoController extends Controller
{
    public function index()
    {
        $productos = Producto::activos()->orderBy('nombre')->get();
        $archivados = Producto::archivados()->orderBy('nombre')->get();
        $disponiblesParaPetaco = Producto::activos()->whereRaw("LOWER(categoria) != 'petaco'")->orderBy('nombre')->get(['id', 'nombre', 'precio']);
        $categorias = Producto::select('categoria')
            ->distinct()
            ->whereNotNull('categoria')
            ->pluck('categoria')
            ->filter(fn ($c) => strtolower(trim($c)) !== 'petaco' && trim($c) !== '')
            ->values();

        return view('productos.index', compact('productos', 'archivados', 'disponiblesParaPetaco', 'categorias'));
    }

    public function store(Request $request)
    {
        $data = $this->datosProducto($request);

        if ($request->hasFile('imagen')) {
            $uploaded = CloudinaryHelper::upload($request->file('imagen'));
            $data['imagen_url'] = $uploaded['secure_url'];
            $data['imagen_public_id'] = $uploaded['public_id'];
        }

        Producto::create($data);

        return redirect()->route('admin.productos')->with('success', 'Producto creado correctamente.');
    }

    public function update(Request $request, $id)
    {
        $producto = Producto::findOrFail($id);
        $data = $this->datosProducto($request, $producto);

        if ($request->hasFile('imagen')) {
            CloudinaryHelper::deleteProductImage($producto);
            $uploaded = CloudinaryHelper::upload($request->file('imagen'));
            $data['imagen_url'] = $uploaded['secure_url'];
            $data['imagen_public_id'] = $uploaded['public_id'];
        }

        $producto->update($data);

        return redirect()->route('admin.productos')->with('success', 'Producto actualizado correctamente.');
    }

    /** Con historial (ventas, petacos, movimientos) se archiva; sin historial se elimina. */
    public function destroy($id)
    {
        $producto = Producto::findOrFail($id);
        $resultado = Catalogo::eliminarProducto($producto->id);
        if ($resultado === Catalogo::ELIMINADO) {
            CloudinaryHelper::deleteProductImage($producto);
        }

        return redirect()->route('admin.productos')->with('success', Catalogo::mensaje($resultado, 'producto'));
    }

    public function restaurar($id)
    {
        Catalogo::restaurar(Producto::class, (int) $id);

        return redirect()->route('admin.productos')->with('success', 'Producto restaurado: vuelve a estar disponible para la venta.');
    }

    /** Validación única de productos (web y API): ValidacionProducto. */
    private function datosProducto(Request $request, ?Producto $producto = null): array
    {
        $data = $request->validate(ValidacionProducto::reglas() + [
            'nueva_categoria' => 'nullable|string|max:255',
            'imagen' => 'nullable|image|max:2048',
        ]);
        $data['precio'] = ValidacionProducto::precio($data['precio']);

        // Categoría personalizada si se seleccionó "otra"
        if ($data['categoria'] === 'otra' && ! empty($data['nueva_categoria'])) {
            $data['categoria'] = trim($data['nueva_categoria']);
        }
        unset($data['nueva_categoria']);
        if ($producto) {
            ValidacionProducto::verificarCambioCategoria($producto, $data['categoria']);
        }

        return $data;
    }
}
