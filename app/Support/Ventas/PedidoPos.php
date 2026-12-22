<?php

namespace App\Support\Ventas;

use App\Exceptions\OperacionRechazada;
use App\Models\EstatusXFactura;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Models\User;
use App\Support\Catalogo\ValidacionProducto;
use App\Support\Cocina\PedidosCocina;
use App\Support\Consecutivos;
use App\Support\Dinero;
use App\Support\EstadoFactura;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Pedidos POS: creación del pedido y alta de productos con precios del servidor.
 *
 * Todas las funciones deben ejecutarse dentro de una transacción que ya tenga
 * el turno (compartido), la mesa y la factura bloqueados en ese orden (ver
 * TurnoCaja). El precio de cada producto se toma de la tabla productos en el
 * momento de agregarlo y queda registrado en el ítem: cambios posteriores de
 * precio no alteran pedidos existentes. El navegador nunca fija precios.
 */
final class PedidoPos
{
    public const MAX_CANTIDAD = 1000;

    public const MAX_LINEAS = 200;

    /** Factura POS pendiente más reciente de la mesa (con la mesa ya bloqueada). */
    public static function pendienteDeMesa(Mesa $mesa, bool $bloquear = true): ?Factura
    {
        $consulta = Factura::where('mesa_id', $mesa->id)
            ->where('tipo', 'pos')
            ->whereNotIn(DB::raw(EstadoFactura::SQL), EstadoFactura::PAGADA)
            ->orderByDesc('id');

        return ($bloquear ? $consulta->lockForUpdate() : $consulta)->first();
    }

    /** Crea un pedido POS pendiente con consecutivo único. */
    public static function abrir(?Mesa $mesa, User $usuario, array $cliente = []): Factura
    {
        self::exigirTransaccion();
        self::exigirMesaActiva($mesa);

        return Factura::create([
            'tipo' => 'pos',
            'numero_orden' => Consecutivos::siguiente('pos'),
            'fecha' => now()->toDateString(),
            'mesa_id' => $mesa?->id,
            'estatus' => 'pendiente',
            'monto_total' => 0,
            'cambio' => 0,
            'creado_por' => $usuario->id,
        ] + $cliente);
    }

    /**
     * Normaliza y valida las líneas pedidas: [producto_id => cantidad] más los
     * componentes de petaco [producto_id => [[producto_id, cantidad], ...]].
     *
     * @return array<int, array{producto: Producto, cantidad: int, componentes: array<int, array{producto_id:int, cantidad:int}>}>
     */
    public static function validarLineas(array $cantidades, array $componentesPorPetaco = []): array
    {
        if (count($cantidades) > self::MAX_LINEAS) {
            throw ValidationException::withMessages(['products' => 'Demasiados productos en una sola operación.']);
        }

        $ids = [];
        foreach ($cantidades as $productoId => $cantidad) {
            if (! self::esEntero($productoId) || ! self::esEntero($cantidad)) {
                throw ValidationException::withMessages(['products' => 'Producto o cantidad inválidos.']);
            }
            $cantidad = (int) $cantidad;
            if ($cantidad < 0 || $cantidad > self::MAX_CANTIDAD) {
                throw ValidationException::withMessages(['products' => 'La cantidad debe estar entre 1 y '.self::MAX_CANTIDAD.'.']);
            }
            if ($cantidad > 0) {
                $ids[(int) $productoId] = $cantidad;
            }
        }

        if ($ids === []) {
            throw ValidationException::withMessages(['products' => 'Selecciona al menos un producto con cantidad mayor que cero.']);
        }

        $productos = Producto::whereIn('id', array_keys($ids))->get()->keyBy('id');
        $faltantes = array_diff(array_keys($ids), $productos->keys()->all());
        if ($faltantes !== []) {
            throw ValidationException::withMessages(['products' => 'Producto inexistente: '.implode(', ', $faltantes).'.']);
        }
        foreach ($productos as $producto) {
            self::exigirVendible($producto);
        }

        $lineas = [];
        foreach ($ids as $productoId => $cantidad) {
            $producto = $productos[$productoId];
            $componentes = $producto->esPetaco()
                ? self::validarComponentes($componentesPorPetaco[$productoId] ?? [])
                : [];
            $lineas[] = ['producto' => $producto, 'cantidad' => $cantidad, 'componentes' => $componentes];
        }

        return $lineas;
    }

    /**
     * @return array<int, array{producto_id:int, cantidad:int}>
     */
    public static function validarComponentes(mixed $componentes): array
    {
        if (! is_array($componentes)) {
            throw ValidationException::withMessages(['petaco_components' => 'Componentes del petaco inválidos.']);
        }
        if (count($componentes) > 50) {
            throw ValidationException::withMessages(['petaco_components' => 'Demasiados componentes en el petaco.']);
        }

        $validos = [];
        foreach ($componentes as $componente) {
            $id = $componente['producto_id'] ?? null;
            $cantidad = $componente['cantidad'] ?? 0;
            if (($id === null || $id === '') && ((string) $cantidad === '' || (int) $cantidad === 0)) {
                continue; // fila vacía del formulario
            }
            if (! self::esEntero($id) || ! self::esEntero($cantidad) || (int) $cantidad < 1 || (int) $cantidad > self::MAX_CANTIDAD) {
                throw ValidationException::withMessages(['petaco_components' => 'Cada bebida del petaco necesita un producto y una cantidad entre 1 y '.self::MAX_CANTIDAD.'.']);
            }
            $validos[] = ['producto_id' => (int) $id, 'cantidad' => (int) $cantidad];
        }

        $ids = array_unique(array_column($validos, 'producto_id'));
        $existentes = Producto::whereIn('id', $ids)->get(['id', 'categoria']);
        if ($existentes->count() !== count($ids)) {
            throw ValidationException::withMessages(['petaco_components' => 'Una de las bebidas del petaco no existe.']);
        }
        if ($archivada = Producto::whereIn('id', $ids)->whereNotNull('archivado_at')->value('nombre')) {
            throw ValidationException::withMessages(['petaco_components' => "La bebida {$archivada} ya no está disponible (producto archivado)."]);
        }
        if ($existentes->contains(fn (Producto $p) => $p->esPetaco())) {
            throw ValidationException::withMessages(['petaco_components' => 'Un petaco no puede contener otro petaco.']);
        }

        return $validos;
    }

    /**
     * Agrega las líneas a la factura (bloqueada). Los productos normales se
     * acumulan solo en un ítem PENDIENTE del mismo producto y precio (si el ítem ya
     * está en preparación o entregado, las unidades nuevas forman un ítem nuevo
     * pendiente); cada petaco es un ítem propio con sus bebidas. El inventario se descuenta en los observers dentro de la misma
     * transacción (si no alcanza, toda la operación se revierte).
     *
     * @return array<int, string> descripción de lo agregado ("2x Cerveza")
     */
    public static function agregar(Factura $factura, ?Mesa $mesa, array $lineas): array
    {
        self::exigirTransaccion();
        self::exigirMesaActiva($mesa);
        $esAdmin = (bool) $mesa?->es_admin;
        $agregados = [];

        // Productos y bebidas leídos con bloqueo compartido (en orden de id): archivar o
        // eliminar un producto espera a esta venta, o la venta ve el cambio y se rechaza.
        $ids = [];
        foreach ($lineas as $linea) {
            $ids[] = $linea['producto']->id;
            foreach ($linea['componentes'] as $componente) {
                $ids[] = $componente['producto_id'];
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        $vigentes = Producto::whereIn('id', $ids)->orderBy('id')->sharedLock()->get()->keyBy('id');
        foreach ($ids as $id) {
            if (! isset($vigentes[$id])) {
                throw OperacionRechazada::conflicto('Uno de los productos ya no existe. Recarga la pantalla.');
            }
            self::exigirVendible($vigentes[$id], true);
        }

        foreach ($lineas as ['producto' => $producto, 'cantidad' => $cantidad, 'componentes' => $componentes]) {
            $producto = $vigentes[$producto->id];
            $precio = $esAdmin ? '0.00' : Dinero::aDecimal(Dinero::desdeBaseDeDatos($producto->getRawOriginal('precio')));

            if ($producto->esPetaco()) {
                $item = ProductoXFactura::create([
                    'producto_id' => $producto->id,
                    'factura_id' => $factura->id,
                    'cantidad' => $cantidad,
                    'precio_unitario' => $precio,
                    'descripcion' => $producto->nombre,
                ]);
                EstatusXFactura::create(['productosxfactura_id' => $item->id, 'estatus' => 'pendiente']);
                foreach ($componentes as $componente) {
                    PetacoProducto::create($componente + ['productosxfactura_id' => $item->id]);
                }
            } else {
                // Solo se acumula en un ítem PENDIENTE del mismo producto y con el mismo
                // precio registrado: las unidades nuevas nunca se mezclan con unidades ya
                // entregadas o en preparación (quedarían marcadas como preparadas) ni
                // cambian el precio de lo ya registrado.
                $existente = self::itemPendienteAcumulable($factura, $producto->id, $precio);

                if ($existente) {
                    $existente->cantidad = bcadd((string) $existente->cantidad, (string) $cantidad, 2);
                    $existente->save();
                } else {
                    $item = ProductoXFactura::create([
                        'producto_id' => $producto->id,
                        'factura_id' => $factura->id,
                        'cantidad' => $cantidad,
                        'precio_unitario' => $precio,
                        'descripcion' => $producto->nombre,
                    ]);
                    EstatusXFactura::create(['productosxfactura_id' => $item->id, 'estatus' => 'pendiente']);
                }
            }

            $agregados[] = "{$cantidad}x {$producto->nombre}";
        }

        self::recalcularTotal($factura, $mesa);

        return $agregados;
    }

    /**
     * Ítem pendiente (sin preparar) del producto con el mismo precio registrado, ya
     * bloqueado, en el que se pueden acumular unidades nuevas; null si no hay.
     */
    public static function itemPendienteAcumulable(Factura $factura, int $productoId, string $precio): ?ProductoXFactura
    {
        $candidatos = ProductoXFactura::where('factura_id', $factura->id)
            ->where('producto_id', $productoId)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->get();
        $centavos = Dinero::desdeBaseDeDatos($precio);

        foreach ($candidatos as $item) {
            if (Dinero::desdeBaseDeDatos($item->getRawOriginal('precio_unitario')) !== $centavos) {
                continue;
            }
            if (PetacoProducto::where('productosxfactura_id', $item->id)->exists()) {
                continue;
            }
            if (self::estadoPreparacion($item) === PedidosCocina::PENDIENTE) {
                return $item;
            }
        }

        return null;
    }

    /** Estado de preparación guardado de un ítem (sin registro: pendiente). */
    public static function estadoPreparacion(ProductoXFactura $item): string
    {
        $guardado = EstatusXFactura::where('productosxfactura_id', $item->id)->orderByDesc('id')->value('estatus');

        return PedidosCocina::normalizar($guardado) ?? PedidosCocina::PENDIENTE;
    }

    /**
     * Aumento de cantidad desde la edición del pedido (ítem y factura bloqueados).
     *
     * - Ítem pendiente: se aumenta su cantidad (el observer descuenta la diferencia).
     * - Ítem en preparación o entregado: el ítem NO cambia; las unidades nuevas se
     *   registran como un ítem nuevo PENDIENTE con el mismo producto y el MISMO
     *   precio unitario registrado de la línea editada (el total coincide con lo que
     *   se veía en la línea). Un petaco nuevo copia las bebidas de la línea, que
     *   deben seguir disponibles (no archivadas). El inventario se descuenta solo
     *   por las unidades nuevas.
     *
     * @return ProductoXFactura el ítem que recibió las unidades
     */
    public static function aumentar(ProductoXFactura $item, Factura $factura, ?Mesa $mesa, int $unidades): ProductoXFactura
    {
        self::exigirTransaccion();
        if ($unidades <= 0) {
            return $item;
        }
        if ($item->producto_id) {
            $producto = Producto::whereKey($item->producto_id)->sharedLock()->first();
            if (! $producto) {
                throw OperacionRechazada::conflicto('El producto ya no existe. Recarga la pantalla.');
            }
            self::exigirVendible($producto, true); // no se venden más unidades de un producto archivado
        }
        $precio = $mesa?->es_admin ? '0.00' : Dinero::aDecimal(Dinero::desdeBaseDeDatos($item->getRawOriginal('precio_unitario')));

        if (self::estadoPreparacion($item) === PedidosCocina::PENDIENTE) {
            $item->cantidad = bcadd(self::cantidad($item), (string) $unidades, 2);
            if ($mesa?->es_admin) {
                $item->precio_unitario = '0.00';
            }
            $item->save();

            return $item;
        }

        $bebidas = PetacoProducto::where('productosxfactura_id', $item->id)->orderBy('id')->get(['producto_id', 'cantidad']);
        if ($bebidas->isNotEmpty()) {
            $vigentes = Producto::whereIn('id', $bebidas->pluck('producto_id')->unique()->sort()->values())->orderBy('id')->sharedLock()->get()->keyBy('id');
            foreach ($bebidas as $bebida) {
                $vigente = $vigentes[$bebida->producto_id] ?? null;
                if (! $vigente || $vigente->estaArchivado()) {
                    throw OperacionRechazada::conflicto('Una de las bebidas del petaco ya no está disponible: agrega un petaco nuevo con bebidas vigentes.');
                }
            }
        }

        $nuevo = ProductoXFactura::create([
            'producto_id' => $item->producto_id,
            'factura_id' => $factura->id,
            'cantidad' => $unidades,
            'precio_unitario' => $precio,
            'descripcion' => $item->descripcion,
        ]);
        EstatusXFactura::create(['productosxfactura_id' => $nuevo->id, 'estatus' => PedidosCocina::PENDIENTE]);
        foreach ($bebidas as $bebida) {
            PetacoProducto::create(['productosxfactura_id' => $nuevo->id, 'producto_id' => $bebida->producto_id, 'cantidad' => (int) $bebida->cantidad]);
        }

        return $nuevo;
    }

    private static function cantidad(ProductoXFactura $item): string
    {
        return bcadd((string) $item->getRawOriginal('cantidad'), '0', 2);
    }

    /**
     * Total del pedido desde sus ítems registrados (precio guardado x cantidad),
     * en centavos. Las mesas administrativas siempre valen 0.
     */
    public static function totalCentavos(Factura $factura, ?Mesa $mesa): int
    {
        if ($mesa?->es_admin) {
            return 0;
        }

        $total = 0;
        foreach (ProductoXFactura::where('factura_id', $factura->id)->get(['cantidad', 'precio_unitario']) as $item) {
            $total += Dinero::subtotalLinea($item->getRawOriginal('precio_unitario'), $item->getRawOriginal('cantidad'));
        }

        return $total;
    }

    /**
     * Huella del contenido registrado del pedido: ítems (id, producto, cantidad,
     * precio guardado) y bebidas de cada petaco. Cambia si se agrega, retira o
     * modifica cualquier línea, aunque el total quede igual (p. ej. cambiar las
     * bebidas de un petaco o un producto por otro del mismo precio). El cobro la
     * compara con la que el cajero estaba viendo.
     */
    public static function huella(Factura $factura): string
    {
        $items = ProductoXFactura::where('factura_id', $factura->id)->orderBy('id')
            ->get(['id', 'producto_id', 'cantidad', 'precio_unitario']);
        $componentes = PetacoProducto::whereIn('productosxfactura_id', $items->pluck('id'))
            ->orderBy('productosxfactura_id')->orderBy('id')
            ->get(['productosxfactura_id', 'producto_id', 'cantidad'])
            ->groupBy('productosxfactura_id');

        $contenido = $items->map(fn (ProductoXFactura $item) => [
            (int) $item->id,
            $item->producto_id !== null ? (int) $item->producto_id : null,
            (string) Dinero::desdeBaseDeDatos($item->getRawOriginal('cantidad')),
            (string) Dinero::desdeBaseDeDatos($item->getRawOriginal('precio_unitario')),
            ($componentes[$item->id] ?? collect())->map(fn ($c) => [(int) $c->producto_id, (int) $c->cantidad])->values()->all(),
        ])->all();

        return hash('sha256', json_encode([(int) $factura->id, $contenido]));
    }

    public static function recalcularTotal(Factura $factura, ?Mesa $mesa): int
    {
        $total = self::totalCentavos($factura, $mesa);
        if ($total < 0 || $total > Dinero::MAXIMO_CENTAVOS) {
            throw new OperacionRechazada('El total del pedido queda fuera del rango permitido ('.Dinero::formato($total).'). No se registró el cambio.', 422);
        }
        $factura->monto_total = Dinero::aDecimal($total);
        $factura->save();

        return $total;
    }

    /**
     * Un producto solo se vende si está activo y su precio es válido. Los datos
     * históricos no se corrigen: se rechaza la venta con un mensaje claro.
     */
    public static function exigirVendible(Producto $producto, bool $conflicto = false): void
    {
        $mensaje = null;
        if ($producto->estaArchivado()) {
            $mensaje = "El producto {$producto->nombre} ya no está disponible (archivado).";
        } elseif (! ValidacionProducto::precioVendible($producto->getRawOriginal('precio'))) {
            $mensaje = "El producto {$producto->nombre} tiene un precio inválido (".$producto->getRawOriginal('precio')."). Corrígelo en el catálogo antes de venderlo.";
        }
        if ($mensaje !== null) {
            throw $conflicto ? OperacionRechazada::conflicto($mensaje)->conCodigo('producto_no_disponible') : ValidationException::withMessages(['products' => $mensaje]);
        }
    }

    /** Las mesas archivadas no reciben pedidos nuevos (mesa ya bloqueada). */
    public static function exigirMesaActiva(?Mesa $mesa): void
    {
        if ($mesa && $mesa->archivado_at !== null) {
            throw OperacionRechazada::conflicto("La mesa {$mesa->nombre} está archivada y no admite pedidos nuevos.");
        }
    }

    private static function esEntero(mixed $valor): bool
    {
        return is_int($valor) || (is_string($valor) && preg_match('/^\d{1,9}$/', trim($valor)));
    }

    private static function exigirTransaccion(): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Las operaciones de pedido deben ejecutarse dentro de una transacción.');
        }
    }

    /** Rechazo uniforme cuando el pedido cambió mientras el usuario lo veía. */
    public static function pedidoCambiado(string $detalle = ''): OperacionRechazada
    {
        return OperacionRechazada::conflicto(trim('El pedido de la mesa cambió mientras realizabas la operación. Recarga la pantalla y verifica antes de continuar. '.$detalle))->conCodigo('pedido_cambiado');
    }
}
