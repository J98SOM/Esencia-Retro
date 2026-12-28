<?php

namespace App\Http\Controllers;

use App\Exceptions\OperacionRechazada;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\PromocionAlcance;
use App\Support\Descuentos\GestionPromociones;
use App\Support\Descuentos\PreciosPromocionales;
use App\Support\Dinero;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Descuentos programados (etapa 05.3.1), web y API.
 *
 * Autorización en las rutas: "permiso:descuentos.administrar" (solo admin) para
 * consultar la configuración, crear, editar, activar, desactivar, archivar y la
 * vista previa; "permiso:productos.consultar" (admin, cocina, mesero) para los
 * precios vigentes que se usan al registrar pedidos y ventas. Las reglas están en
 * App\Support\Descuentos.
 */
class DescuentoController extends Controller
{
    /** Resultados por lote del selector de productos del formulario. */
    public const BUSQUEDA_LIMITE = 20;

    /** Desplazamiento máximo aceptado al pedir lotes siguientes (protege la paginación). */
    public const BUSQUEDA_DESDE_MAXIMO = 10000;

    public function index(Request $request)
    {
        $dia = $this->dia($request->query('dia'));
        $promociones = Promocion::activos()->with(['dias', 'alcances.producto:id,nombre,categoria,precio,archivado_at'])->orderBy('nombre')->orderBy('id')->get();
        $vigentesAhora = PreciosPromocionales::vigentes(PreciosPromocionales::ahora())->pluck('id')->all();
        $delDia = PreciosPromocionales::vigentes($dia);
        $productos = Producto::activos()->orderBy('nombre')->get(['id', 'nombre', 'categoria', 'precio']);

        // Precios resultantes del día consultado (por lotes; solo los que cambian)
        $preciosDelDia = [];
        foreach ($productos as $producto) {
            $precio = PreciosPromocionales::paraProducto($producto, $delDia);
            if ($precio->tienePromocion()) {
                $preciosDelDia[] = ['producto' => $producto, 'precio' => $precio];
            }
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'zona_horaria' => PreciosPromocionales::ZONA,
                'ahora' => PreciosPromocionales::ahora()->toIso8601String(),
                'dia_consultado' => $dia->toDateString(),
                'promociones' => $promociones->map(fn (Promocion $p) => $this->promocionJson($p, in_array($p->id, $vigentesAhora, true)))->values(),
                'vigentes_en_dia' => $delDia->pluck('id')->values(),
                'precios_del_dia' => collect($preciosDelDia)->map(fn ($f) => ['producto_id' => $f['producto']->id, 'nombre' => $f['producto']->nombre] + $f['precio']->aArreglo())->values(),
            ]);
        }

        return view('descuentos.index', [
            'promociones' => $promociones,
            'archivadas' => Promocion::archivados()->orderByDesc('archivado_at')->limit(50)->get(),
            'vigentesAhora' => $vigentesAhora,
            'ahora' => PreciosPromocionales::ahora(),
            'dia' => $dia,
            'delDia' => $delDia->pluck('id')->all(),
            'preciosDelDia' => $preciosDelDia,
            'categorias' => GestionPromociones::categoriasDelCatalogo(),
        ]);
    }

    public function store(Request $request)
    {
        $promocion = GestionPromociones::crear($this->entrada($request), $request->user());

        return $this->respuesta($request, $promocion, 'Promoción creada.', 201);
    }

    public function update(Request $request, int $id)
    {
        $promocion = GestionPromociones::actualizar($id, $this->entrada($request), $request->input('version'), $request->user());

        return $this->respuesta($request, $promocion, 'Promoción actualizada.');
    }

    public function estado(Request $request, int $id)
    {
        $activa = filter_var($request->input('activa'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($activa === null) {
            throw ValidationException::withMessages(['activa' => 'Indica si la promoción queda activa o inactiva.']);
        }
        $promocion = GestionPromociones::cambiarEstado($id, $activa, $request->input('version'), $request->user());

        return $this->respuesta($request, $promocion, $activa ? 'Promoción activada.' : 'Promoción desactivada: ya no se aplica a unidades nuevas.');
    }

    public function archivar(Request $request, int $id)
    {
        $promocion = GestionPromociones::archivar($id, $request->input('version'), $request->user());

        return $this->respuesta($request, $promocion, 'Promoción archivada: ya no se aplica y se conserva en el historial de ventas.');
    }

    /**
     * Selector del formulario (productos específicos), por lotes y en una sola
     * consulta por lote. Sin texto lista los productos activos en orden
     * alfabético; con texto filtra por nombre (primero los que empiezan por el
     * texto). `desde` pide el lote siguiente. El navegador nunca recibe el
     * catálogo completo. Los productos archivados no se ofrecen; los que ya
     * tenía una promoción se cargan con ella al editarla.
     */
    public function buscarProductos(Request $request)
    {
        $texto = $request->query('q');
        $texto = is_string($texto) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $texto)), 0, 80) : '';
        $desde = $request->query('desde');
        $desde = is_string($desde) && preg_match('/^\d{1,5}$/', $desde) ? min((int) $desde, self::BUSQUEDA_DESDE_MAXIMO) : 0;

        $consulta = Producto::activos();
        if ($texto !== '') {
            $literal = addcslashes($texto, '\\%_');
            $consulta->where('nombre', 'like', '%'.$literal.'%')
                ->orderByRaw('CASE WHEN nombre LIKE ? THEN 0 ELSE 1 END', [$literal.'%']);
        }
        $filas = $consulta->orderBy('nombre')->orderBy('id')
            ->offset($desde)
            ->limit(self::BUSQUEDA_LIMITE + 1)
            ->get(['id', 'nombre', 'categoria', 'precio', 'archivado_at']);

        $hayMas = $filas->count() > self::BUSQUEDA_LIMITE && $desde + self::BUSQUEDA_LIMITE <= self::BUSQUEDA_DESDE_MAXIMO;

        return response()->json([
            'q' => $texto,
            'desde' => $desde,
            'productos' => $filas->take(self::BUSQUEDA_LIMITE)->map(fn (Producto $p) => self::productoJson($p))->values(),
            'hay_mas' => $hayMas,
            'siguiente' => $hayMas ? $desde + self::BUSQUEDA_LIMITE : null,
        ]);
    }

    /** Datos de un producto para el selector (precio en centavos exactos y texto). */
    public static function productoJson(Producto $p): array
    {
        $centavos = Dinero::desdeBaseDeDatos($p->getRawOriginal('precio'));

        return [
            'id' => $p->id,
            'nombre' => $p->nombre,
            'categoria' => $p->categoria,
            'precio_centavos' => $centavos,
            'precio_texto' => Dinero::formato($centavos),
            'archivado' => $p->estaArchivado(),
        ];
    }

    /** Precios resultantes de los datos del formulario (sin guardar), para todo el catálogo activo. */
    public function vistaPrevia(Request $request)
    {
        $actual = $request->filled('id') ? Promocion::find($request->input('id')) : null;
        $datos = GestionPromociones::validar($this->entrada($request), $actual);

        $promocion = new Promocion(['nombre' => $datos['nombre'], 'modalidad' => $datos['modalidad'], 'porcentaje' => $datos['porcentaje'], 'alcance' => $datos['alcance']]);
        $promocion->id = $actual?->id ?? 0;
        $promocion->syncOriginal();
        $promocion->setRelation('alcances', collect(array_merge(
            array_map(fn ($id) => new PromocionAlcance(['producto_id' => $id]), $datos['productos']),
            array_map(fn ($c) => new PromocionAlcance(['categoria' => $c]), $datos['categorias']),
        )));

        $filas = [];
        foreach (Producto::activos()->orderBy('nombre')->get(['id', 'nombre', 'categoria', 'precio']) as $producto) {
            $precio = PreciosPromocionales::paraProducto($producto, collect([$promocion]));
            if ($precio->tienePromocion()) {
                $filas[] = ['producto_id' => $producto->id, 'nombre' => $producto->nombre, 'categoria' => $producto->categoria] + $precio->aArreglo()
                    + ['precio_original_texto' => Dinero::formato($precio->originalCentavos), 'precio_final_texto' => Dinero::formato($precio->finalCentavos())];
            }
        }

        return response()->json(['success' => true, 'productos' => $filas, 'total' => count($filas)]);
    }

    /**
     * Precio vigente de cada producto activo (hoy, America/Bogota). Admin puede
     * consultar otra fecha con ?fecha=AAAA-MM-DD; cocina y mesero, solo hoy.
     */
    public function preciosVigentes(Request $request)
    {
        $momento = PreciosPromocionales::ahora();
        if ($request->filled('fecha')) {
            if (! Gate::allows('descuentos.administrar')) {
                return response()->json(['message' => 'Solo administración consulta precios de otras fechas.'], 403);
            }
            $momento = $this->dia($request->query('fecha'));
        }
        $productos = Producto::activos()->orderBy('nombre')->get(['id', 'nombre', 'categoria', 'precio']);
        $precios = PreciosPromocionales::resolver($productos, $momento);

        return response()->json([
            'fecha' => $momento->toDateString(),
            'zona_horaria' => PreciosPromocionales::ZONA,
            'productos' => $productos->map(fn (Producto $p) => ['producto_id' => $p->id, 'nombre' => $p->nombre, 'categoria' => $p->categoria] + $precios[$p->id]->aArreglo())->values(),
        ]);
    }

    // ---------------------------------------------------------------------

    private function entrada(Request $request): array
    {
        return $request->only(['nombre', 'modalidad', 'porcentaje', 'alcance', 'activa', 'dias_semana', 'dias_mes', 'fechas', 'productos', 'categorias']);
    }

    private function dia(mixed $valor): CarbonImmutable
    {
        if (is_string($valor) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $p) && checkdate((int) $p[2], (int) $p[3], (int) $p[1])) {
            try {
                return CarbonImmutable::createFromFormat('!Y-m-d', $valor, PreciosPromocionales::ZONA)->setTime(12, 0);
            } catch (Throwable) {
                // cae a hoy
            }
        }

        return PreciosPromocionales::ahora();
    }

    private function respuesta(Request $request, Promocion $promocion, string $mensaje, int $estado = 200)
    {
        if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
            $promocion->load(['dias', 'alcances']);

            return response()->json(['success' => true, 'message' => $mensaje, 'promocion' => $this->promocionJson($promocion->fresh(['dias', 'alcances']), null)], $estado);
        }

        return redirect()->route('admin.descuentos')->with('success', $mensaje);
    }

    private function promocionJson(Promocion $p, ?bool $vigenteAhora): array
    {
        return [
            'id' => $p->id,
            'nombre' => $p->nombre,
            'modalidad' => $p->modalidad,
            'porcentaje' => $p->porcentajeTexto(),
            'alcance' => $p->alcance,
            'activa' => $p->activa,
            'archivada' => $p->estaArchivado(),
            'version' => $p->version,
            'vigente_ahora' => $vigenteAhora,
            'dias_semana' => $p->dias->pluck('dia_semana')->filter()->map(fn ($d) => (int) $d)->values(),
            'dias_mes' => $p->dias->pluck('dia_mes')->filter()->map(fn ($d) => (int) $d)->values(),
            'fechas' => $p->dias->pluck('fecha')->filter()->map(fn ($f) => substr((string) $f, 0, 10))->values(),
            'productos' => $p->alcances->pluck('producto_id')->filter()->map(fn ($id) => (int) $id)->values(),
            'categorias' => $p->alcances->pluck('categoria')->filter()->values(),
        ];
    }
}
