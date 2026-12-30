<?php

namespace App\Support\Ventas;

use App\Exceptions\OperacionRechazada;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\PetacoProducto;
use App\Models\Producto;
use App\Models\ProductoXFactura;
use App\Observers\PetacoProductoObserver;
use App\Support\Inventario\Existencias;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edición segura de las bebidas de un petaco ya pedido, mediante identificadores
 * persistentes (petaco_productos.id). Antes se eliminaban todas las bebidas y se
 * creaban de nuevo: se devolvía y se volvía a descontar toda la composición
 * aunque nada cambiara, y las bebidas históricas sin movimientos trazados se
 * volvían a descontar.
 *
 * Con la mesa, la factura y el ítem bloqueados (ver $modificarPedido en
 * routes/web.php):
 *  - El formulario envía la versión de la composición que se estaba viendo; si
 *    otro trabajador la cambió (bebidas o cantidad de petacos), 409 sin cambios.
 *  - Cada bebida enviada con id debe pertenecer a ESTE petaco (si no, 422) y no
 *    puede repetirse.
 *  - Bebida sin cambios: no se toca (ni su id, ni sus movimientos, ni su estado).
 *  - Cantidad por petaco distinta: se descuenta solo el aumento, o se devuelve
 *    solo la disminución según el libro de movimientos de ESA bebida
 *    (Existencias::devolver: lotes con su factor registrado, nunca el factor
 *    vigente; las unidades sin trazabilidad se concilian, no se devuelven).
 *  - Bebida cambiada por otra (mismo id, otro producto): se retira la anterior
 *    y se agrega la nueva. Bebidas no enviadas: se retiran. Sin id: se agregan.
 *  - Productos: deben existir y no ser petacos; las bebidas NUEVAS o aumentadas
 *    no pueden estar archivadas (una archivada se puede conservar o disminuir).
 *  - Orden: retiros y disminuciones primero (lo devuelto queda disponible),
 *    después aumentos y altas. Si alguna bebida no tiene existencias, la
 *    transacción completa se revierte.
 *  - Cantidad de petacos (opcional, en la misma operación): se aplica después de
 *    las bebidas (PedidoPos::aumentar o disminución proporcional del observer).
 *  - El precio del petaco no cambia: lo fija el catálogo al pedirlo.
 *
 * Estado de preparación (leído con el ítem ya bloqueado; la cocina cambia estados
 * bloqueando el mismo ítem, así que ambas operaciones se ordenan):
 *  - PENDIENTE: se editan libremente las bebidas y la cantidad de petacos.
 *  - EN PREPARACIÓN o ENTREGADO: la composición queda fija. No se cambian,
 *    agregan ni retiran bebidas (tampoco retirándolas todas y creándolas de nuevo:
 *    cualquier diferencia en la composición se rechaza), no se disminuye la
 *    cantidad de petacos ni se elimina la línea, y el estado nunca vuelve
 *    a pendiente. Los petacos adicionales forman una línea nueva PENDIENTE con la
 *    misma composición (PedidoPos::aumentar). Las anulaciones y rectificaciones de
 *    lo ya preparado o entregado requieren el procedimiento formal (etapa 05.4).
 *    En preparación se trata igual que entregado: la cocina ya sirvió o está
 *    sirviendo esas bebidas y su estado no puede retroceder.
 */
final class EdicionPetaco
{
    public const MAX_COMPONENTES = 50;

    public const CODIGO_PREPARADO = 'petaco_preparado';

    /** ¿La línea es un petaco (producto petaco o con bebidas registradas)? */
    public static function esPetaco(ProductoXFactura $item): bool
    {
        return ($item->producto && $item->producto->esPetaco())
            || PetacoProducto::where('productosxfactura_id', $item->id)->exists();
    }

    /**
     * Un petaco cuya composición ya no se puede modificar (en preparación o
     * entregado); en cualquier otro caso, false. Llamar con el ítem bloqueado.
     */
    public static function composicionFija(ProductoXFactura $item): bool
    {
        return self::esPetaco($item) && PedidoPos::estadoPreparacion($item) !== \App\Support\Cocina\PedidosCocina::PENDIENTE;
    }

    /**
     * Rechaza (409, sin cambios) disminuir, eliminar o cambiar las bebidas de un
     * petaco en preparación o entregado. Llamar con el ítem bloqueado.
     */
    public static function exigirComposicionEditable(ProductoXFactura $item, string $accion): void
    {
        if (! self::composicionFija($item)) {
            return;
        }
        $estado = PedidoPos::estadoPreparacion($item) === \App\Support\Cocina\PedidosCocina::ENTREGADO ? 'ya fue entregado' : 'ya está en preparación';

        throw OperacionRechazada::conflicto("Este petaco {$estado}: no se puede {$accion}. Para más petacos aumenta la cantidad (se crea una línea nueva pendiente) o agrega un petaco nuevo; las anulaciones de lo preparado o entregado requieren el procedimiento formal.")
            ->conCodigo(self::CODIGO_PREPARADO);
    }

    /**
     * Formato de las filas del formulario: [{id?, producto_id, cantidad}].
     *
     * @return array<int, array{id:?int, producto_id:int, cantidad:int}>
     */
    public static function validarFormato(mixed $filas): array
    {
        if (! is_array($filas)) {
            throw ValidationException::withMessages(['components' => 'Bebidas del petaco inválidas.']);
        }
        if (count($filas) > self::MAX_COMPONENTES) {
            throw ValidationException::withMessages(['components' => 'Demasiadas bebidas en el petaco.']);
        }

        $validas = [];
        foreach ($filas as $fila) {
            if (! is_array($fila)) {
                throw ValidationException::withMessages(['components' => 'Bebidas del petaco inválidas.']);
            }
            $id = $fila['id'] ?? null;
            $producto = $fila['producto_id'] ?? null;
            $cantidad = $fila['cantidad'] ?? null;
            $vacio = fn ($v) => $v === null || (is_string($v) && trim($v) === '');
            if ($vacio($id) && $vacio($producto) && ($vacio($cantidad) || (string) $cantidad === '0')) {
                continue; // fila vacía del formulario
            }
            if (! $vacio($id) && ! self::entero($id)) {
                throw ValidationException::withMessages(['components' => 'Identificador de bebida inválido.']);
            }
            if (! self::entero($producto) || ! self::entero($cantidad) || (int) $cantidad < 1 || (int) $cantidad > PedidoPos::MAX_CANTIDAD) {
                throw ValidationException::withMessages(['components' => 'Cada bebida del petaco necesita un producto y una cantidad entre 1 y '.PedidoPos::MAX_CANTIDAD.'.']);
            }
            $validas[] = ['id' => $vacio($id) ? null : (int) $id, 'producto_id' => (int) $producto, 'cantidad' => (int) $cantidad];
        }

        return $validas;
    }

    /** Versión de la composición: ítem, cantidad de petacos y cada bebida (id, producto, cantidad). */
    public static function version(ProductoXFactura $item): string
    {
        return self::huella($item, PetacoProducto::where('productosxfactura_id', $item->id)->orderBy('id')->get(['id', 'producto_id', 'cantidad']));
    }

    /**
     * La misma versión calculada con las bebidas ya cargadas en la relación petacoItems
     * (vista del pedido: evita una consulta por petaco). Solo para mostrar el formulario:
     * al guardar, aplicar() vuelve a calcular version() desde la base con el ítem bloqueado.
     */
    public static function versionCargada(ProductoXFactura $item): string
    {
        if (! $item->relationLoaded('petacoItems')) {
            return self::version($item);
        }

        return self::huella($item, $item->petacoItems->sortBy('id')->values());
    }

    private static function huella(ProductoXFactura $item, \Illuminate\Support\Collection $bebidas): string
    {
        $bebidas = $bebidas->map(fn ($b) => [(int) $b->id, (int) $b->producto_id, (int) $b->cantidad])->values()->all();

        return substr(hash('sha256', json_encode([(int) $item->id, bcadd((string) $item->getRawOriginal('cantidad'), '0', 2), $bebidas])), 0, 20);
    }

    /**
     * @param  array<int, array{id:?int, producto_id:int, cantidad:int}>  $filas
     * @return array{retiradas:int, ajustadas:int, creadas:int, sin_cambios:int, petacos_antes:int, petacos:int, item_nuevo:?int}
     */
    public static function aplicar(ProductoXFactura $item, Factura $factura, ?Mesa $mesa, array $filas, ?string $version, ?int $cantidadPetacos = null): array
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('La edición de un petaco debe ejecutarse dentro de una transacción.');
        }
        if (! is_string($version) || $version === '') {
            throw ValidationException::withMessages(['version' => 'Falta la versión del petaco (formulario desactualizado). Recarga la pantalla y vuelve a editarlo.']);
        }
        if (! hash_equals(self::version($item), $version)) {
            throw PedidoPos::pedidoCambiado('Las bebidas o la cantidad de este petaco cambiaron (otro trabajador lo modificó); no se guardó nada.');
        }

        $actuales = PetacoProducto::where('productosxfactura_id', $item->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        // Identificadores: de ESTE petaco y sin repetir
        $vistos = [];
        foreach ($filas as $i => $fila) {
            if ($fila['id'] === null) {
                continue;
            }
            if (! $actuales->has($fila['id'])) {
                throw ValidationException::withMessages(['components' => 'Bebida '.($i + 1).': el registro #'.$fila['id'].' no pertenece a este petaco.']);
            }
            if (isset($vistos[$fila['id']])) {
                throw ValidationException::withMessages(['components' => 'Bebida '.($i + 1).': el registro #'.$fila['id'].' está repetido.']);
            }
            $vistos[$fila['id']] = true;
        }

        // Plan de cambios
        $retirar = [];
        $disminuir = [];
        $aumentar = [];
        $crear = [];
        $sinCambios = 0;
        foreach ($filas as $fila) {
            $actual = $fila['id'] !== null ? $actuales[$fila['id']] : null;
            if (! $actual) {
                $crear[] = $fila;
            } elseif ((int) $actual->producto_id !== $fila['producto_id']) {
                $retirar[] = $actual;
                $crear[] = $fila;
            } elseif ((int) $actual->cantidad === $fila['cantidad']) {
                $sinCambios++;
            } elseif ($fila['cantidad'] < (int) $actual->cantidad) {
                $disminuir[] = [$actual, $fila['cantidad']];
            } else {
                $aumentar[] = [$actual, $fila['cantidad']];
            }
        }
        foreach ($actuales as $id => $actual) {
            if (! isset($vistos[$id])) {
                $retirar[] = $actual;
            }
        }

        $petacos = bcadd((string) $item->getRawOriginal('cantidad'), '0', 2);

        // Petaco en preparación o entregado: composición fija y sin disminuir petacos.
        // Se evalúa sobre el plan completo (retirar todo y crear de nuevo también es
        // un cambio) antes de mover inventario.
        if ($retirar || $disminuir || $aumentar || $crear) {
            self::exigirComposicionEditable($item, 'cambiar sus bebidas');
        }
        if ($cantidadPetacos !== null && $cantidadPetacos < (int) round((float) $petacos)) {
            self::exigirComposicionEditable($item, 'disminuir la cantidad de petacos');
        }

        self::validarProductos($filas, $aumentar, $crear);

        foreach ($retirar as $bebida) {
            $bebida->delete(); // el observer devuelve según el libro y concilia lo no trazado
        }
        foreach ($disminuir as [$bebida, $nueva]) {
            self::ajustar($bebida, $item, $nueva, $petacos);
        }
        foreach ($aumentar as [$bebida, $nueva]) {
            self::ajustar($bebida, $item, $nueva, $petacos);
        }
        foreach ($crear as $fila) {
            PetacoProducto::create(['productosxfactura_id' => $item->id, 'producto_id' => $fila['producto_id'], 'cantidad' => $fila['cantidad']]);
        }

        // Cantidad de petacos (después de la composición)
        $antes = (int) round((float) $petacos);
        $itemNuevo = null;
        if ($cantidadPetacos !== null && $cantidadPetacos !== $antes) {
            $item->refresh();
            if ($cantidadPetacos > $antes) {
                $destino = PedidoPos::aumentar($item, $factura, $mesa, $cantidadPetacos - $antes);
                $itemNuevo = (int) $destino->id !== (int) $item->id ? (int) $destino->id : null;
            } else {
                $item->cantidad = $cantidadPetacos; // el observer devuelve la parte de cada bebida
                $item->save();
            }
        }

        return [
            'retiradas' => count($retirar),
            'ajustadas' => count($disminuir) + count($aumentar),
            'creadas' => count($crear),
            'sin_cambios' => $sinCambios,
            'petacos_antes' => $antes,
            'petacos' => $cantidadPetacos ?? $antes,
            'item_nuevo' => $itemNuevo,
        ];
    }

    /**
     * Ajusta la cantidad por petaco de UNA bebida moviendo solo la diferencia
     * (x cantidad de petacos), con su propia referencia en el libro.
     */
    private static function ajustar(PetacoProducto $bebida, ProductoXFactura $item, int $nueva, string $petacos): void
    {
        $antes = (string) (int) $bebida->cantidad;
        $diferencia = $nueva - (int) $bebida->cantidad;
        $estado = PetacoProductoObserver::estado($bebida);
        $referencia = PetacoProductoObserver::referencia($bebida, $item);

        if ($diferencia > 0) {
            Existencias::descontar($bebida->producto_id, bcmul((string) $diferencia, $petacos, 2), $referencia, 'Bebida de petaco aumentada');
            $restante = PetacoProductoObserver::sinTraza($bebida);
        } else {
            $restante = Existencias::devolver($bebida->producto_id, bcmul((string) -$diferencia, $petacos, 2), bcmul($antes, $petacos, 2),
                PetacoProductoObserver::sinTraza($bebida), $referencia, 'Bebida de petaco disminuida', $estado);
        }

        DB::table('petaco_productos')->where('id', $bebida->id)->update(['cantidad' => $nueva, 'updated_at' => now()]);
        PetacoProductoObserver::actualizarTrazabilidad($bebida, $estado, $restante, $item);
    }

    /**
     * Productos de la composición final: existen y no son petacos; las bebidas
     * nuevas o aumentadas no pueden estar archivadas. Bloqueo compartido en orden
     * de id (archivar un producto espera a esta edición, igual que en una venta).
     */
    private static function validarProductos(array $filas, array $aumentar, array $crear): void
    {
        $ids = array_values(array_unique(array_column($filas, 'producto_id')));
        sort($ids);
        $productos = Producto::whereIn('id', $ids)->orderBy('id')->sharedLock()->get()->keyBy('id');

        foreach ($ids as $id) {
            if (! isset($productos[$id])) {
                throw ValidationException::withMessages(['components' => 'Una de las bebidas del petaco no existe.']);
            }
            if ($productos[$id]->esPetaco()) {
                throw ValidationException::withMessages(['components' => 'Un petaco no puede contener otro petaco.']);
            }
        }

        $nuevas = array_merge(array_column($crear, 'producto_id'), array_map(fn ($a) => (int) $a[0]->producto_id, $aumentar));
        foreach (array_unique($nuevas) as $id) {
            if ($productos[$id]->estaArchivado()) {
                throw OperacionRechazada::conflicto("La bebida {$productos[$id]->nombre} ya no está disponible (producto archivado): se puede conservar o disminuir, pero no agregar más.")
                    ->conCodigo('producto_no_disponible');
            }
        }
    }

    private static function entero(mixed $valor): bool
    {
        return is_int($valor) || (is_string($valor) && preg_match('/^\d{1,9}$/', trim($valor)));
    }
}
