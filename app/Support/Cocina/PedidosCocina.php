<?php

namespace App\Support\Cocina;

use App\Exceptions\OperacionRechazada;
use App\Models\EstatusXFactura;
use App\Models\Factura;
use App\Models\Mesa;
use App\Models\ProductoXFactura;
use App\Support\AccesoFacturas;
use App\Support\Notificar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pedidos de cocina: fuente única para la pantalla web (/admin/cocina) y la API
 * (/api/kitchen/*). Lee los pedidos reales de MySQL; nunca genera pedidos.
 *
 * Alcance (AccesoFacturas::pedidosDeCocina): facturas POS pendientes de cobro,
 * para todos los roles (también administración: la cocina no ve alquileres) y,
 * sin "mesas.administrativas", nunca de mesas administrativas.
 *
 * Estados de preparación por ítem: pendiente -> en preparacion -> entregado (se
 * permite pasar directamente de pendiente a entregado). Nunca se retrocede:
 *  - una petición antigua (otra pestaña, otro cocinero, una red lenta) que pide un
 *    estado anterior al registrado se rechaza (409) y no revierte el más reciente;
 *  - repetir el estado actual no cambia nada ni notifica (idempotente);
 *  - si el ítem cambió de cantidad desde que se vio (cantidad_esperada), se
 *    rechaza para no marcar como preparadas unidades que nadie vio.
 * Las facturas cobradas no se modifican desde cocina (el cobro deja todo
 * "entregado", regla de CobroPos que no cambia aquí).
 *
 * Bloqueos, en el mismo orden que pedidos y cobros: mesa -> factura -> ítems (por
 * id). La notificación en tiempo real se envía después del commit y solo si algo
 * cambió.
 */
final class PedidosCocina
{
    public const PENDIENTE = 'pendiente';

    public const EN_PREPARACION = 'en preparacion';

    public const ENTREGADO = 'entregado';

    public const ESTADOS = [self::PENDIENTE, self::EN_PREPARACION, self::ENTREGADO];

    private const ORDEN = [self::PENDIENTE => 0, self::EN_PREPARACION => 1, self::ENTREGADO => 2];

    /** Variantes históricas o de la API anterior aceptadas al leer o pedir un estado. */
    private const ALIAS = [
        'pendiente' => self::PENDIENTE,
        'pending' => self::PENDIENTE,
        'en preparacion' => self::EN_PREPARACION,
        'en preparación' => self::EN_PREPARACION,
        'en_preparacion' => self::EN_PREPARACION,
        'preparando' => self::EN_PREPARACION,
        'preparing' => self::EN_PREPARACION,
        'entregado' => self::ENTREGADO,
        'entregada' => self::ENTREGADO,
        'delivered' => self::ENTREGADO,
    ];

    /** Un ítem agregado este tiempo después del primero del pedido se marca como "agregado después". */
    public const SEGUNDOS_AGREGADO_DESPUES = 60;

    public static function consulta(): Builder
    {
        return AccesoFacturas::pedidosDeCocina();
    }

    /** Pedidos de cocina con todo lo necesario para mostrarlos (sin datos financieros). */
    public static function pedidos(): Collection
    {
        return self::consulta()
            ->with(['productos' => fn ($q) => $q->orderBy('id'), 'productos.producto', 'productos.estatusTracking', 'productos.petacoItems' => fn ($q) => $q->orderBy('id'), 'productos.petacoItems.producto', 'mesa'])
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Factura $f) => $f->productos->isNotEmpty())
            ->values();
    }

    /** Estado canónico de un valor guardado o pedido (null si no es reconocible). */
    public static function normalizar(?string $estatus): ?string
    {
        $clave = mb_strtolower(trim((string) $estatus));

        return self::ALIAS[$clave] ?? null;
    }

    /** Estado de un ítem: sin registro o con un valor no reconocible, pendiente. */
    public static function estadoDe(ProductoXFactura $item): string
    {
        return self::normalizar($item->estatusTracking?->estatus) ?? self::PENDIENTE;
    }

    /**
     * Representación de un pedido para la pantalla y la API. Solo datos operativos:
     * sin precios, totales ni pagos.
     */
    public static function presentar(Factura $factura): array
    {
        $productos = $factura->productos->sortBy('id')->values();
        $primero = $productos->min(fn ($i) => $i->created_at?->getTimestamp()) ?? $factura->created_at?->getTimestamp();

        $items = $productos->map(function (ProductoXFactura $item) use ($primero) {
            $cantidad = self::entero($item->getRawOriginal('cantidad'));
            $creado = $item->created_at;
            $despues = $creado && $primero !== null && $creado->getTimestamp() - $primero >= self::SEGUNDOS_AGREGADO_DESPUES;
            $componentes = $item->petacoItems->sortBy('id')->values()->map(fn ($c) => [
                'id' => (int) $c->id,
                'producto_id' => (int) $c->producto_id,
                'nombre' => $c->producto->nombre ?? 'Bebida',
                'cantidad_por_petaco' => (int) $c->cantidad,
                'total' => (int) $c->cantidad * $cantidad,
            ])->all();
            $esPetaco = $componentes !== [] || ($item->producto && $item->producto->esPetaco());
            $nombre = $item->producto->nombre ?? ($item->descripcion ?: 'Producto');

            return [
                'item_id' => (int) $item->id,
                'producto_id' => $item->producto_id !== null ? (int) $item->producto_id : null,
                'nombre' => $nombre,
                'cantidad' => $cantidad,
                'estatus' => self::estadoDe($item),
                'es_petaco' => $esPetaco,
                'componentes' => $componentes,
                'agregado_at' => $creado?->toIso8601String(),
                'agregado_despues' => $despues,
                // Compatibilidad con el contrato anterior de /api/kitchen/orders
                'name' => $nombre,
                'qty' => $cantidad,
            ];
        })->all();

        $estado = self::estadoDelPedido(array_column($items, 'estatus'));
        $mesa = $factura->mesa;

        return [
            'id' => (int) $factura->id,
            'factura_id' => (int) $factura->id,
            'numero_orden' => $factura->numero_orden,
            'mesa' => $mesa ? ['id' => (int) $mesa->id, 'nombre' => $mesa->nombre] : null,
            'table' => self::nombreMesa($factura),
            'created_at' => ($factura->created_at ?? Carbon::parse($factura->fecha))->toIso8601String(),
            'status' => $estado,
            'estatus' => $estado,
            'version' => self::version($items),
            'items' => $items,
        ];
    }

    public static function nombreMesa(Factura $factura): string
    {
        $nombre = $factura->mesa->nombre ?? null;
        if ($nombre === null || $nombre === '') {
            return $factura->mesa_id ? 'Mesa '.$factura->mesa_id : 'Sin mesa';
        }

        return str_contains(mb_strtolower($nombre), 'mesa') ? $nombre : 'Mesa '.$nombre;
    }

    /** Estado del pedido: el del ítem más atrasado. */
    public static function estadoDelPedido(array $estados): string
    {
        if ($estados === []) {
            return self::PENDIENTE;
        }
        $minimo = min(array_map(fn ($e) => self::ORDEN[$e] ?? 0, $estados));

        return array_search($minimo, self::ORDEN, true);
    }

    /**
     * Versión del pedido tal como lo ve la cocina: ítems, cantidades, estados y
     * bebidas. Cambia si se agrega, retira o modifica algo, o si cambia un estado.
     */
    public static function version(array $items): string
    {
        $base = array_map(fn ($i) => [$i['item_id'], $i['cantidad'], $i['estatus'],
            array_map(fn ($c) => [$c['id'], $c['producto_id'], $c['cantidad_por_petaco']], $i['componentes'])], $items);

        return substr(hash('sha256', json_encode($base)), 0, 20);
    }

    /** Valida el estado pedido (acepta los alias de la API anterior). */
    public static function estadoPedido(mixed $valor, string $campo = 'estatus'): string
    {
        $estado = is_string($valor) ? self::normalizar($valor) : null;
        if ($estado === null) {
            throw ValidationException::withMessages([$campo => 'Estado inválido. Valores permitidos: pendiente, en preparacion, entregado.']);
        }

        return $estado;
    }

    /**
     * Cambia el estado de UN ítem. $cantidadEsperada (opcional): las unidades que
     * se estaban viendo; si el ítem cambió, se rechaza.
     *
     * @return array{cambio: bool, estatus: string, anterior: string, item_id: int, factura_id: int, mesa_id: ?int}
     */
    public static function cambiarEstadoItem(int $itemId, string $estado, ?int $cantidadEsperada = null): array
    {
        $item = ProductoXFactura::with('factura')->find($itemId);
        // Fuera del alcance de cocina (cobrado, alquiler, mesa administrativa sin permiso): como inexistente
        if (! $item || ! AccesoFacturas::esPedidoDeCocina($item->factura)) {
            abort(404, 'El producto no está en ningún pedido de cocina.');
        }
        $mesaId = $item->factura->mesa_id ? (int) $item->factura->mesa_id : null;

        $resultado = DB::transaction(function () use ($item, $mesaId, $estado, $cantidadEsperada) {
            [$factura] = self::bloquear($item->factura_id, $mesaId);
            $actual = ProductoXFactura::whereKey($item->id)->lockForUpdate()->first();
            if (! $actual || (int) $actual->factura_id !== (int) $factura->id) {
                throw self::cambiado('El producto ya no está en el pedido (se retiró o se cobró).');
            }
            if ($cantidadEsperada !== null && self::entero($actual->getRawOriginal('cantidad')) !== $cantidadEsperada) {
                throw self::cambiado('La cantidad del producto cambió (ahora '.self::entero($actual->getRawOriginal('cantidad')).') mientras lo veías. Revisa el pedido actualizado.');
            }

            $cambio = self::aplicar($actual, $estado);

            return $cambio + ['item_id' => (int) $actual->id, 'factura_id' => (int) $factura->id, 'mesa_id' => $mesaId];
        }, 3);

        if ($resultado['cambio']) {
            Notificar::pedido($mesaId, null, 'estado');
        }

        return $resultado;
    }

    /**
     * Cambia el estado de TODO un pedido (factura): avanza cada ítem que esté en un
     * estado anterior y deja igual los que ya están en ese estado o más adelante.
     * Exige la versión que se estaba viendo: si se agregaron, retiraron o
     * cambiaron productos desde entonces, se rechaza (409) sin cambios.
     *
     * @return array{cambios: int, estatus: string, factura_id: int, mesa_id: ?int}
     */
    public static function cambiarEstadoPedido(int $facturaId, string $estado, string $version): array
    {
        $factura = Factura::find($facturaId);
        if (! $factura || ! AccesoFacturas::esPedidoDeCocina($factura)) {
            abort(404, 'El pedido no está en cocina (no existe, ya se cobró o no es un pedido POS).');
        }
        if ($estado === self::PENDIENTE) {
            throw ValidationException::withMessages(['status' => 'Un pedido no se puede devolver a pendiente desde cocina.']);
        }
        $mesaId = $factura->mesa_id ? (int) $factura->mesa_id : null;

        $resultado = DB::transaction(function () use ($facturaId, $mesaId, $estado, $version) {
            [$bloqueada] = self::bloquear($facturaId, $mesaId);
            $items = ProductoXFactura::where('factura_id', $bloqueada->id)->orderBy('id')->lockForUpdate()->get();
            $bloqueada->setRelation('productos', $items->load(['producto', 'estatusTracking', 'petacoItems.producto']));
            $vista = self::presentar($bloqueada);
            if (! hash_equals($vista['version'], $version)) {
                throw self::cambiado('El pedido cambió mientras lo veías (se agregaron, retiraron o actualizaron productos). Revisa el pedido actualizado.');
            }

            $cambios = 0;
            foreach ($items as $item) {
                if (self::ORDEN[self::estadoDe($item)] < self::ORDEN[$estado]) {
                    $cambios += self::aplicar($item, $estado)['cambio'] ? 1 : 0;
                }
            }

            return ['cambios' => $cambios, 'estatus' => $estado, 'factura_id' => (int) $bloqueada->id, 'mesa_id' => $mesaId];
        }, 3);

        if ($resultado['cambios'] > 0) {
            Notificar::pedido($mesaId, null, 'estado');
        }

        return $resultado;
    }

    /** Pedido actual (para responder con el estado más reciente). */
    public static function pedido(int $facturaId): ?array
    {
        $factura = self::consulta()->whereKey($facturaId)
            ->with(['productos.producto', 'productos.estatusTracking', 'productos.petacoItems.producto', 'mesa'])->first();

        return $factura ? self::presentar($factura) : null;
    }

    /**
     * Bloquea mesa -> factura y comprueba (con la fila bloqueada) que sigue siendo
     * un pedido de cocina: un cobro confirmado mientras tanto la saca del alcance.
     *
     * @return array{0: Factura}
     */
    private static function bloquear(int $facturaId, ?int $mesaId): array
    {
        if ($mesaId) {
            Mesa::whereKey($mesaId)->lockForUpdate()->first();
        }
        $factura = Factura::whereKey($facturaId)->lockForUpdate()->first();
        if (! $factura || ! AccesoFacturas::esPedidoDeCocina($factura) || (int) $factura->mesa_id !== (int) $mesaId) {
            throw self::cambiado('El pedido ya fue cobrado o modificado; no se cambió el estado.');
        }

        return [$factura];
    }

    /** @return array{cambio: bool, estatus: string, anterior: string} */
    private static function aplicar(ProductoXFactura $item, string $estado): array
    {
        $registros = EstatusXFactura::where('productosxfactura_id', $item->id)->orderBy('id')->lockForUpdate()->get();
        $anterior = self::normalizar($registros->last()?->estatus) ?? self::PENDIENTE;

        if ($anterior === $estado) {
            return ['cambio' => false, 'estatus' => $estado, 'anterior' => $anterior];
        }
        if (self::ORDEN[$estado] < self::ORDEN[$anterior]) {
            throw (new OperacionRechazada(
                "El producto ya está \"{$anterior}\"; no se puede volver a \"{$estado}\". Es posible que otra persona lo haya actualizado: revisa el pedido.",
                409,
                route('admin.cocina')
            ))->conCodigo('estado_mas_reciente');
        }

        if ($registros->isEmpty()) {
            EstatusXFactura::create(['productosxfactura_id' => $item->id, 'estatus' => $estado]);
        } else {
            EstatusXFactura::whereKey($registros->last()->id)->update(['estatus' => $estado, 'updated_at' => now()]);
        }

        return ['cambio' => true, 'estatus' => $estado, 'anterior' => $anterior];
    }

    private static function cambiado(string $mensaje): OperacionRechazada
    {
        return OperacionRechazada::conflicto($mensaje, route('admin.cocina'))->conCodigo('pedido_cambiado');
    }

    private static function entero(mixed $cantidad): int
    {
        return (int) round((float) $cantidad);
    }
}
