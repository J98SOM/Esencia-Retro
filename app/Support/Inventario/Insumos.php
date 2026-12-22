<?php

namespace App\Support\Inventario;

use App\Exceptions\OperacionRechazada;
use App\Models\Inventario;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Alta, edición y ajustes de insumos: una sola lógica para web y API.
 *
 * - El stock NUNCA se fija con un valor absoluto desde el formulario de edición
 *   sin control: un formulario abierto antes de una venta sobrescribiría esa
 *   venta. Las variaciones de stock son movimientos (Existencias::ajustar):
 *   entrada, salida o corrección por conteo (esta última exige el stock que el
 *   usuario estaba viendo y se rechaza si cambió).
 * - Compatibilidad: si la edición incluye stock_inicial igual al actual, se
 *   ignora; si es distinto, solo se acepta como corrección con stock_esperado
 *   y motivo. Si no, 409 sin aplicar ningún cambio.
 * - El alta registra el stock inicial en el libro de movimientos.
 */
final class Insumos
{
    public const MAX_STOCK = 2_000_000_000;

    public static function reglas(?Inventario $insumo = null, bool $api = false): array
    {
        return [
            'nombre' => array_values(array_filter(['required', 'string', 'max:255',
                $api ? Rule::unique('inventarios', 'nombre')->ignore($insumo?->id) : null])),
            'producto_id' => ['nullable', 'integer', Rule::exists('productos', 'id')],
            'stock_minimo' => 'required|integer|min:0|max:'.self::MAX_STOCK,
            'unidad_medida' => ($api ? 'nullable' : 'required').'|string|max:50',
            'descuento_inventario' => ($api ? 'nullable' : 'required').'|integer|min:0|max:100000',
        ];
    }

    public static function crear(Request $request, bool $api = false): Inventario
    {
        $data = $request->validate(self::reglas(null, $api) + [
            'stock_inicial' => 'required|integer|min:0|max:'.self::MAX_STOCK,
        ]);

        self::exigirProductoActivo($data['producto_id'] ?? null);

        return DB::transaction(function () use ($data) {
            $insumo = Inventario::create($data);
            Existencias::registrarAlta($insumo);

            return $insumo;
        });
    }

    public static function actualizar(Request $request, Inventario $insumo, bool $api = false): Inventario
    {
        $data = $request->validate(self::reglas($insumo, $api) + [
            'stock_inicial' => 'sometimes|nullable|integer|min:0|max:'.self::MAX_STOCK,
            'stock_esperado' => 'sometimes|nullable|integer|min:0|max:'.self::MAX_STOCK,
            'motivo' => 'sometimes|nullable|string|max:255',
        ]);
        $stockNuevo = isset($data['stock_inicial']) ? (int) $data['stock_inicial'] : null;
        $esperado = isset($data['stock_esperado']) ? (int) $data['stock_esperado'] : null;
        $motivo = (string) ($data['motivo'] ?? '');
        unset($data['stock_inicial'], $data['stock_esperado'], $data['motivo']);
        if (array_key_exists('producto_id', $data) && (int) $data['producto_id'] !== (int) $insumo->producto_id) {
            self::exigirProductoActivo($data['producto_id']);
        }

        return DB::transaction(function () use ($insumo, $data, $stockNuevo, $esperado, $motivo) {
            $actual = Inventario::whereKey($insumo->id)->lockForUpdate()->firstOrFail();
            $stockActual = (int) $actual->stock_inicial;

            if ($stockNuevo !== null && $stockNuevo !== $stockActual && ($esperado === null || $stockNuevo !== $esperado)) {
                if ($esperado === null) {
                    throw OperacionRechazada::conflicto("El stock actual de {$actual->nombre} es {$stockActual}. Para modificarlo registra un ajuste "
                        .'(entrada, salida o corrección por conteo) con su motivo. No se guardó ningún cambio.');
                }
                Existencias::ajustar($actual->id, 'correccion', $stockNuevo, $motivo !== '' ? $motivo : 'Corrección desde la edición del insumo', $esperado);
            }

            $actual->fill($data)->save();

            return $actual->fresh();
        }, 3);
    }

    /**
     * Registra un ajuste manual validado.
     *
     * @return array{anterior:int, cantidad:int, resultante:int, movimiento_id:int}
     */
    public static function ajustar(Request $request, Inventario $insumo): array
    {
        $data = $request->validate([
            'tipo' => ['required', Rule::in(Existencias::TIPOS_AJUSTE)],
            'cantidad' => 'required|integer|min:0|max:'.Existencias::MAX_AJUSTE,
            'motivo' => 'required|string|min:3|max:255',
            'stock_esperado' => ($request->input('tipo') === 'correccion' ? 'required' : 'nullable').'|integer|min:0|max:'.self::MAX_STOCK,
        ], [
            'stock_esperado.required' => 'Recarga la pantalla: la corrección necesita el stock que estabas viendo.',
            'motivo.required' => 'Indica el motivo del ajuste.',
        ]);

        return DB::transaction(function () use ($insumo, $data) {
            if (Inventario::whereKey($insumo->id)->value('archivado_at') !== null) {
                throw OperacionRechazada::conflicto('El insumo está archivado. Restáuralo antes de ajustar su stock.');
            }

            return Existencias::ajustar(
                $insumo->id,
                $data['tipo'],
                (int) $data['cantidad'],
                $data['motivo'],
                $data['tipo'] === 'correccion' ? (int) $data['stock_esperado'] : null,
            );
        }, 3);
    }

    private static function exigirProductoActivo(mixed $productoId): void
    {
        if ($productoId && \App\Models\Producto::whereKey($productoId)->value('archivado_at') !== null) {
            throw \Illuminate\Validation\ValidationException::withMessages(['producto_id' => 'El producto está archivado; no se le pueden vincular insumos.']);
        }
    }

    /** Movimientos del insumo, más recientes primero. */
    public static function movimientos(int $insumoId, int $limite = 100)
    {
        return DB::table('movimientos_inventario')
            ->leftJoin('users', 'users.id', '=', 'movimientos_inventario.user_id')
            ->where('inventario_id', $insumoId)
            ->orderByDesc('movimientos_inventario.id')
            ->limit($limite)
            ->get(['movimientos_inventario.*', 'users.name as usuario']);
    }
}
