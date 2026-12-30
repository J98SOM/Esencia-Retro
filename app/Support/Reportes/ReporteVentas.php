<?php

namespace App\Support\Reportes;

use App\Models\AperturaCaja;
use App\Support\Alquiler\CuentaAlquiler;
use App\Support\Alquiler\PagosAlquiler;
use App\Support\Caja\MetodosPago;
use App\Support\Dinero;
use App\Support\EstadoFactura;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Fuente única de cifras de ventas para el dashboard, la pantalla de reportes y
 * la exportación CSV (las tres deben coincidir entre sí y con los cierres).
 *
 * Reglas (etapa 04):
 *  - Ventas POS = facturas tipo "pos" pagadas. Los alquileres (eventos) se
 *    informan aparte (alquileres(): registrado, recibido por fecha real de
 *    pago, saldo e históricos) y no se mezclan con POS ni con el arqueo.
 *  - Fecha de referencia = fecha de cobro (pagada_at). Para facturas históricas
 *    sin fecha de cobro registrada se usa la fecha de creación y, si tampoco
 *    existe, la fecha del pedido (sin hora). El origen de la fecha se informa en
 *    pantalla y en el CSV: una fecha estimada nunca se presenta como fecha de
 *    cobro real (no se usa updated_at ni se inventa). Ninguna venta pagada queda
 *    fuera de los reportes por no tener fecha de cobro.
 *  - Inconsistencias previas entre total, métodos de pago y cambio se informan
 *    (no se corrigen).
 *  - Filtro por turno: facturas cobradas en ese turno (apertura_caja_id), útil
 *    para turnos nocturnos que cruzan la medianoche.
 *  - Rangos en la zona horaria de la aplicación (America/Bogota), con el día
 *    final incluido completo cuando el filtro es por fecha.
 *  - Métodos de pago netos: el cambio sale del efectivo (efectivo neto =
 *    efectivo recibido - cambio), igual que en el arqueo. La suma de los
 *    métodos netos coincide con el total vendido.
 *  - Personal: "tomado por" (creado_por) y "cobrado por" (cobrado_por); los
 *    registros históricos sin ese dato se agrupan como "No disponible".
 */
final class ReporteVentas
{
    public const NO_DISPONIBLE = 'No disponible';

    /** SQL de la fecha de referencia (cobro, o creación si no hay registro). */
    public const FECHA_SQL = 'COALESCE(facturas.pagada_at, facturas.created_at, CAST(facturas.fecha AS DATETIME))';

    /** Origen de la fecha de referencia. */
    public const ORIGEN_COBRO = 'Cobro registrado';

    public const ORIGEN_CREACION = 'Estimada: creación del pedido (cobro sin fecha registrada)';

    public const ORIGEN_FECHA = 'Estimada: fecha del pedido sin hora (cobro sin fecha registrada)';

    public const PERIODOS = ['diario', 'semanal', 'mensual', 'anual'];

    /**
     * Resultados ya calculados para este filtro (etapa 05.4). Un reporte se crea
     * para una petición con un filtro fijo: descuentos(), categorias() y
     * calidadDatos() reutilizan resumen(), productos() e inconsistencias() en lugar
     * de repetir sus consultas. No es caché persistente: vive lo que vive el objeto.
     */
    private ?array $resumenCalculado = null;

    private ?\Illuminate\Support\Collection $productosCalculados = null;

    /** @var array<string, array<int, string>> por tipo de factura */
    private array $inconsistenciasCalculadas = [];

    private function __construct(
        public readonly string $periodo,
        public readonly ?CarbonImmutable $desde,
        public readonly ?CarbonImmutable $hasta,
        public readonly ?AperturaCaja $turno,
        public readonly string $etiqueta,
    ) {}

    /**
     * Interpreta los filtros: turno_id, fecha_inicio + fecha_fin (fecha o
     * fecha-hora), fecha, o periodo (diario, semanal, mensual, anual).
     */
    public static function desdeRequest(Request $request): self
    {
        $periodo = in_array($request->input('periodo'), self::PERIODOS, true) ? $request->input('periodo') : 'diario';

        if ($request->filled('turno_id')) {
            $turno = AperturaCaja::find($request->input('turno_id'));
            if (! $turno) {
                throw ValidationException::withMessages(['turno_id' => 'El turno de caja indicado no existe.']);
            }
            $etiqueta = 'Turno #'.$turno->id.' ('.($turno->fecha_apertura?->format('d/m/Y H:i') ?? '?')
                .' - '.($turno->fecha_cierre?->format('d/m/Y H:i') ?? 'abierto').')';

            return new self('turno', null, null, $turno, $etiqueta);
        }

        $hoy = CarbonImmutable::now()->startOfDay();

        if ($request->filled('fecha_inicio') || $request->filled('fecha_fin')) {
            if (! $request->filled('fecha_inicio') || ! $request->filled('fecha_fin')) {
                throw ValidationException::withMessages(['fecha_fin' => 'Indica la fecha inicial y la final del rango.']);
            }
            $desde = self::fecha($request->input('fecha_inicio'), 'fecha_inicio', false);
            $hasta = self::fecha($request->input('fecha_fin'), 'fecha_fin', true);
            if ($desde->greaterThan($hasta)) {
                throw ValidationException::withMessages(['fecha_fin' => 'La fecha final debe ser posterior a la inicial.']);
            }

            return new self('rango', $desde, $hasta, null, $desde->format('d/m/Y H:i').' - '.$hasta->format('d/m/Y H:i'));
        }

        if ($request->filled('fecha')) {
            $dia = self::fecha($request->input('fecha'), 'fecha', false)->startOfDay();

            return new self('fecha', $dia, $dia->endOfDay(), null, 'Día '.$dia->format('d/m/Y'));
        }

        return match ($periodo) {
            'semanal' => new self($periodo, $hoy->subDays(6), $hoy->endOfDay(), null, 'Últimos 7 días'),
            'mensual' => new self($periodo, $hoy->subDays(29), $hoy->endOfDay(), null, 'Últimos 30 días'),
            'anual' => new self($periodo, $hoy->startOfYear(), $hoy->endOfYear(), null, 'Año '.$hoy->year),
            default => new self('diario', $hoy, $hoy->endOfDay(), null, 'Hoy '.$hoy->format('d/m/Y')),
        };
    }

    /** Fecha "Y-m-d" (día completo) o fecha-hora; si es el final, se incluye completo. */
    private static function fecha(mixed $valor, string $campo, bool $esFinal): CarbonImmutable
    {
        $texto = trim((string) $valor);
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $texto)) {
                $dia = CarbonImmutable::createFromFormat('!Y-m-d', $texto);

                return $esFinal ? $dia->endOfDay() : $dia->startOfDay();
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $texto)) {
                $momento = CarbonImmutable::parse($texto);

                // Un "hasta 23:00" incluye todo el minuto 23:00
                return $esFinal && strlen($texto) <= 16 ? $momento->endOfMinute() : $momento;
            }
        } catch (Throwable) {
            // cae al error de validación
        }

        throw ValidationException::withMessages([$campo => 'Fecha inválida.']);
    }

    /**
     * Facturas indicadas por id, del tipo y pagadas (sin repetir el filtro de periodo).
     * Para lotes de ids que ya salieron de facturas() en la misma transacción: buscar por
     * clave primaria evita recorrer el rango de fechas completo en cada lote.
     *
     * @param  array<int, int>  $ids
     */
    public function facturasPorId(array $ids, string $tipo = 'pos'): Builder
    {
        return DB::table('facturas')
            ->whereIn('facturas.id', $ids)
            ->where('facturas.tipo', $tipo)
            ->whereIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);
    }

    /** Facturas del tipo indicado, pagadas, dentro del filtro. */
    public function facturas(string $tipo = 'pos'): Builder
    {
        $consulta = DB::table('facturas')
            ->where('facturas.tipo', $tipo)
            ->whereIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);

        if ($this->turno) {
            return $consulta->where('facturas.apertura_caja_id', $this->turno->id);
        }

        return self::filtrarPorFecha($consulta, $this->desde->format('Y-m-d H:i:s'), $this->hasta->format('Y-m-d H:i:s'));
    }

    /** Ventana de límites en la que filtrarPorFecha() usa la forma indexable (ver abajo). */
    public const VENTANA_INDICE_DESDE = '1970-01-03 00:00:00';

    public const VENTANA_INDICE_HASTA = '2038-01-17 00:00:00';

    /**
     * FECHA_SQL BETWEEN $desde AND $hasta, escrito como tres casos excluyentes para
     * que MySQL use el índice (pagada_at, created_at, fecha, tipo) en lugar de evaluar
     * el COALESCE en todas las facturas (etapa 05.4). Es la misma condición:
     *  - con fecha de cobro: pagada_at en el rango;
     *  - sin fecha de cobro: created_at en el rango;
     *  - sin ninguna de las dos: la fecha del pedido (00:00:00) en el rango.
     * created_at se compara en la zona horaria de la sesión igual que en el COALESCE
     * (ninguna zona usada tiene cambio de horario); FECHA_SQL sigue siendo la
     * referencia para mostrar la fecha y agrupar por hora.
     *
     * created_at es TIMESTAMP (1970-2038): con un límite fuera de ese rango MySQL no
     * puede convertir la constante y, al usar el índice, descarta filas que el COALESCE
     * sí incluye (comprobado con un rango 2000-2100). Por eso, si algún límite queda
     * fuera de la ventana segura, se usa la expresión original: exacta, sin índice.
     */
    public static function filtrarPorFecha(Builder $consulta, string $desde, string $hasta): Builder
    {
        if (strcmp($desde, self::VENTANA_INDICE_DESDE) < 0 || strcmp($hasta, self::VENTANA_INDICE_HASTA) > 0) {
            return $consulta->whereBetween(DB::raw(self::FECHA_SQL), [$desde, $hasta]);
        }

        return $consulta->where(function (Builder $q) use ($desde, $hasta) {
            $q->whereBetween('facturas.pagada_at', [$desde, $hasta])
                ->orWhere(fn (Builder $s) => $s->whereNull('facturas.pagada_at')->whereBetween('facturas.created_at', [$desde, $hasta]))
                ->orWhere(fn (Builder $s) => $s->whereNull('facturas.pagada_at')->whereNull('facturas.created_at')
                    ->whereBetween(DB::raw('CAST(facturas.fecha AS DATETIME)'), [$desde, $hasta]));
        });
    }

    /**
     * Resumen POS en centavos.
     *
     * @return array{ventas:int, pedidos:int, ticket_promedio:int, productos:int,
     *   efectivo_recibido:int, cambio:int, efectivo_neto:int, tarjeta:int, qr:int, total_metodos:int}
     */
    public function resumen(): array
    {
        return $this->resumenCalculado ??= $this->calcularResumen();
    }

    /**
     * Solo las ventas POS del filtro, en centavos (la misma cifra que resumen()['ventas']).
     * Para el dashboard, que no necesita métodos de pago ni productos: una consulta en
     * lugar de las tres del resumen completo.
     */
    public function ventas(): int
    {
        if ($this->resumenCalculado !== null) {
            return $this->resumenCalculado['ventas'];
        }

        return Dinero::desdeBaseDeDatos($this->facturas()->selectRaw('COALESCE(SUM(facturas.monto_total), 0) as total')->value('total'));
    }

    private function calcularResumen(): array
    {
        $fila = $this->facturas()
            ->selectRaw('COALESCE(SUM(facturas.monto_total), 0) as total, COALESCE(SUM(facturas.cambio), 0) as cambio, COUNT(*) as pedidos')
            ->first();
        $ventas = Dinero::desdeBaseDeDatos($fila->total);
        $pedidos = (int) $fila->pedidos;
        $cambio = Dinero::desdeBaseDeDatos($fila->cambio);

        $metodos = [MetodosPago::EFECTIVO => 0, MetodosPago::TARJETA => 0, MetodosPago::QR => 0];
        $pagos = $this->facturas()
            ->join('metodos_pago', 'metodos_pago.factura_id', '=', 'facturas.id')
            ->select('metodos_pago.metodo', DB::raw('SUM(metodos_pago.valor) as total'))
            ->groupBy('metodos_pago.metodo')
            ->get();
        foreach ($pagos as $pago) {
            $metodos[MetodosPago::clasificar($pago->metodo)] += Dinero::desdeBaseDeDatos($pago->total);
        }

        $productos = (int) $this->facturas()
            ->join('productosxfactura', 'productosxfactura.factura_id', '=', 'facturas.id')
            ->sum('productosxfactura.cantidad');

        $efectivoNeto = $metodos[MetodosPago::EFECTIVO] - $cambio;

        return [
            'ventas' => $ventas,
            'pedidos' => $pedidos,
            'ticket_promedio' => $pedidos > 0 ? intdiv($ventas + intdiv($pedidos, 2), $pedidos) : 0,
            'productos' => $productos,
            'efectivo_recibido' => $metodos[MetodosPago::EFECTIVO],
            'cambio' => $cambio,
            'efectivo_neto' => $efectivoNeto,
            'tarjeta' => $metodos[MetodosPago::TARJETA],
            'qr' => $metodos[MetodosPago::QR],
            'total_metodos' => $efectivoNeto + $metodos[MetodosPago::TARJETA] + $metodos[MetodosPago::QR],
        ];
    }

    /**
     * Descuentos comerciales de las ventas POS pagadas del filtro (etapa 05.3.1).
     *
     * - Ventas netas = lo vendido (la misma cifra de "ventas" del resumen y de los
     *   cierres: suma de monto_total). Los pagos no cambian.
     * - Total de descuentos = suma de descuento_unitario x cantidad registrados en
     *   cada línea al venderla. Ventas brutas = netas + descuentos.
     * - El descuento no es devolución, método de pago ni movimiento de inventario.
     * - Las ventas anteriores a la etapa no tienen descuentos (no se inventan).
     *
     * @return array{brutas:int, descuentos:int, netas:int, lineas:int, promociones: array<int, array{promocion_id:int|null, nombre:string, porcentaje:string, unidades:string, lineas:int, facturas:int, descuento:int}>}
     */
    public function descuentos(): array
    {
        $netas = $this->resumen()['ventas'];
        $filas = $this->facturas()
            ->join('productosxfactura', 'productosxfactura.factura_id', '=', 'facturas.id')
            ->whereNotNull('productosxfactura.promocion_id')
            ->where('productosxfactura.descuento_unitario', '>', 0)
            ->groupBy('productosxfactura.promocion_id', 'productosxfactura.promocion_nombre', 'productosxfactura.descuento_porcentaje')
            ->orderByDesc(DB::raw('SUM(productosxfactura.cantidad * productosxfactura.descuento_unitario)'))
            // desempate fijo (antes dependía del plan de ejecución)
            ->orderBy('productosxfactura.promocion_id')->orderBy('productosxfactura.descuento_porcentaje')->orderBy('productosxfactura.promocion_nombre')
            ->get([
                'productosxfactura.promocion_id',
                'productosxfactura.promocion_nombre',
                'productosxfactura.descuento_porcentaje',
                DB::raw('SUM(productosxfactura.cantidad) as unidades'),
                DB::raw('COUNT(*) as lineas'),
                DB::raw('COUNT(DISTINCT facturas.id) as facturas'),
                DB::raw('SUM(productosxfactura.cantidad * productosxfactura.descuento_unitario) as descuento'),
            ]);

        $total = 0;
        $lineas = 0;
        $promociones = [];
        foreach ($filas as $fila) {
            $descuento = Dinero::desdeBaseDeDatos($fila->descuento);
            $total += $descuento;
            $lineas += (int) $fila->lineas;
            $promociones[] = [
                'promocion_id' => $fila->promocion_id !== null ? (int) $fila->promocion_id : null,
                'nombre' => (string) $fila->promocion_nombre,
                'porcentaje' => (string) $fila->descuento_porcentaje,
                'unidades' => rtrim(rtrim((string) $fila->unidades, '0'), '.'),
                'lineas' => (int) $fila->lineas,
                'facturas' => (int) $fila->facturas,
                'descuento' => $descuento,
            ];
        }

        return ['brutas' => $netas + $total, 'descuentos' => $total, 'netas' => $netas, 'lineas' => $lineas, 'promociones' => $promociones];
    }

    /**
     * Alquileres (aparte de POS y del arqueo), en centavos (etapa 05.1):
     *  - registrados: facturas de alquiler registradas en el periodo (fecha de
     *    registro) y su valor total facturado, pagado o no.
     *  - recibido: dinero efectivamente recibido en el periodo según la fecha
     *    real de cada pago (pagos_alquiler.recibido_at). Anticipos y abonos son
     *    registros distintos: cada peso se cuenta una sola vez.
     *  - saldo_pendiente: saldo actual de los alquileres registrados en el
     *    periodo que siguen pendientes o parcialmente pagados.
     *  - historicos: alquileres registrados en el periodo con información de
     *    pago histórica (marcados pagados sin pagos registrados, o con valores
     *    sin confirmar). Su importe NO se suma como dinero recibido.
     *  - pagos: detalle de los pagos recibidos en el periodo.
     * El filtro por turno de caja no aplica a los alquileres.
     */
    public function alquileres(): array
    {
        $vacio = ['cantidad' => 0, 'total' => 0];
        if ($this->turno) {
            return ['aplica' => false, 'registrados' => $vacio, 'recibido' => $vacio, 'saldo_pendiente' => $vacio, 'historicos' => $vacio, 'pagos' => collect()];
        }
        $desde = $this->desde->format('Y-m-d H:i:s');
        $hasta = $this->hasta->format('Y-m-d H:i:s');

        $facturas = CuentaAlquiler::conResumen(
            DB::table('facturas')->where('facturas.tipo', 'evento')
                ->select('facturas.id', 'facturas.monto_total', 'facturas.estatus', 'facturas.pagada_at', 'facturas.cobrado_por')
                ->whereBetween(DB::raw('COALESCE(facturas.created_at, CAST(facturas.fecha AS DATETIME))'), [$desde, $hasta])
        )->get();

        $registrados = $saldo = $historicos = $vacio;
        foreach ($facturas as $fila) {
            $cuenta = CuentaAlquiler::desdeFila($fila);
            $registrados['cantidad']++;
            $registrados['total'] += $cuenta->total;
            if ($cuenta->esHistorico()) {
                $historicos['cantidad']++;
                $historicos['total'] += $cuenta->total;
            } elseif ($cuenta->saldo() > 0) {
                $saldo['cantidad']++;
                $saldo['total'] += $cuenta->saldo();
            }
        }

        $pagos = DB::table('pagos_alquiler')
            ->join('facturas', 'facturas.id', '=', 'pagos_alquiler.factura_id')
            ->leftJoin('users', 'users.id', '=', 'pagos_alquiler.user_id')
            ->where('facturas.tipo', 'evento')
            ->whereBetween('pagos_alquiler.recibido_at', [$desde, $hasta])
            ->orderBy('pagos_alquiler.recibido_at')->orderBy('pagos_alquiler.id')
            ->get(['pagos_alquiler.id', 'pagos_alquiler.factura_id', 'facturas.numero_orden', 'facturas.persona', 'pagos_alquiler.metodo',
                'pagos_alquiler.valor', 'pagos_alquiler.recibido_at', 'pagos_alquiler.referencia', 'users.name as usuario'])
            ->map(function ($p) {
                $p->valor = Dinero::desdeBaseDeDatos($p->valor);
                $p->metodo_etiqueta = PagosAlquiler::METODOS[$p->metodo] ?? $p->metodo;
                $p->usuario ??= self::NO_DISPONIBLE;

                return $p;
            });

        return [
            'aplica' => true,
            'registrados' => $registrados,
            'recibido' => ['cantidad' => $pagos->count(), 'total' => (int) $pagos->sum('valor')],
            'saldo_pendiente' => $saldo,
            'historicos' => $historicos,
            'pagos' => $pagos,
        ];
    }

    /** Productos vendidos (POS) con cantidad e ingreso en centavos. */
    public function productos(): \Illuminate\Support\Collection
    {
        return $this->productosCalculados ??= $this->calcularProductos();
    }

    private function calcularProductos(): \Illuminate\Support\Collection
    {
        return $this->facturas()
            ->join('productosxfactura', 'productosxfactura.factura_id', '=', 'facturas.id')
            ->leftJoin('productos', 'productos.id', '=', 'productosxfactura.producto_id')
            ->select(
                DB::raw("COALESCE(productos.nombre, MAX(productosxfactura.descripcion), 'Producto') as nombre"),
                DB::raw("COALESCE(productos.categoria, 'sin categoría') as categoria"),
                DB::raw('SUM(productosxfactura.cantidad) as total_qty'),
                DB::raw('SUM(productosxfactura.cantidad * productosxfactura.precio_unitario) as total_revenue')
            )
            ->groupBy('productosxfactura.producto_id', 'productos.nombre', 'productos.categoria')
            ->orderByDesc('total_qty')
            ->orderBy('productosxfactura.producto_id') // desempate fijo (antes dependía del plan de ejecución)
            ->get()
            ->map(function ($fila) {
                $fila->total_revenue = Dinero::desdeBaseDeDatos($fila->total_revenue) / 100;

                return $fila;
            });
    }

    /** Ventas POS por categoría (pesos). */
    public function categorias(): \Illuminate\Support\Collection
    {
        return $this->productos()
            ->groupBy('categoria')
            ->map(fn ($filas, $categoria) => (object) ['categoria' => $categoria, 'total' => $filas->sum('total_revenue')])
            ->sortByDesc('total')
            ->values();
    }

    /**
     * Afluencia de cobros por hora en 24 horas, ordenada desde las 6:00 para que
     * la noche y la madrugada queden contiguas.
     *
     * @return array<int, int>
     */
    public function afluencia(): array
    {
        // Solo registros con hora real (cobro o creación); los que solo tienen fecha no se ubican en una hora
        $conteo = $this->facturas()
            ->where(fn ($q) => $q->whereNotNull('facturas.pagada_at')->orWhereNotNull('facturas.created_at'))
            ->select(DB::raw('HOUR('.self::FECHA_SQL.') as hora'), DB::raw('COUNT(*) as cantidad'))
            ->groupBy(DB::raw('HOUR('.self::FECHA_SQL.')'))
            ->pluck('cantidad', 'hora')
            ->all();

        $horas = [];
        foreach ([...range(6, 23), ...range(0, 5)] as $h) {
            $horas[$h] = (int) ($conteo[$h] ?? 0);
        }

        return $horas;
    }

    /**
     * Desempeño del personal según datos registrados (sin asignaciones
     * ficticias). Importes en centavos.
     *
     * @return array{tomados: array<int, array>, cobrados: array<int, array>}
     */
    public function personal(): array
    {
        $agrupar = function (string $columna) {
            return $this->facturas()
                ->leftJoin('users', 'users.id', '=', 'facturas.'.$columna)
                ->select('users.name', DB::raw('COUNT(*) as pedidos'), DB::raw('COALESCE(SUM(facturas.monto_total), 0) as total'))
                ->groupBy('facturas.'.$columna, 'users.name')
                ->orderBy('facturas.'.$columna) // orden de base fijo para los empates de sortByDesc (estable)
                ->get()
                ->map(fn ($f) => [
                    'nombre' => $f->name ?? self::NO_DISPONIBLE,
                    'pedidos' => (int) $f->pedidos,
                    'total' => Dinero::desdeBaseDeDatos($f->total),
                ])
                ->sortByDesc('total')
                ->values()
                ->all();
        };

        return ['tomados' => $agrupar('creado_por'), 'cobrados' => $agrupar('cobrado_por')];
    }

    /** Cierres de caja del filtro (por fecha de cierre, o el turno indicado). */
    public function cierres(): \Illuminate\Support\Collection
    {
        $consulta = AperturaCaja::where('estado', 'cerrada');
        if ($this->turno) {
            $consulta->whereKey($this->turno->id);
        } else {
            $consulta->whereBetween('fecha_cierre', [$this->desde, $this->hasta]);
        }

        return $consulta->orderByDesc('fecha_cierre')->get();
    }

    /** Parámetros de consulta para enlaces (exportar con el mismo filtro). */
    public static function parametros(Request $request): array
    {
        return array_filter($request->only(['periodo', 'fecha', 'fecha_inicio', 'fecha_fin', 'turno_id']), fn ($v) => $v !== null && $v !== '');
    }

    /** Neutraliza fórmulas en celdas de texto del CSV (=, +, -, @). */
    public static function celdaCsv(mixed $valor): mixed
    {
        if (is_string($valor) && $valor !== '' && in_array($valor[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$valor;
        }

        return $valor;
    }

    /** Origen de la fecha de referencia de una factura. */
    public static function origenFecha(object $factura): string
    {
        return $factura->pagada_at ? self::ORIGEN_COBRO : ($factura->created_at ? self::ORIGEN_CREACION : self::ORIGEN_FECHA);
    }

    /** Fecha de referencia (cobro, creación o fecha del pedido) en texto. */
    public static function fechaReferencia(object $factura): string
    {
        if ($factura->pagada_at || $factura->created_at) {
            return self::fechaODato($factura->pagada_at ?: $factura->created_at);
        }

        return $factura->fecha ? Carbon::parse($factura->fecha)->format('Y-m-d').' (sin hora)' : self::NO_DISPONIBLE;
    }

    /**
     * Inconsistencias registradas (no se corrigen) por factura del filtro:
     * métodos sin valor, sin métodos, o pagos - cambio distinto del total.
     *
     * @return array<int, string> factura_id => descripción
     */
    public function inconsistencias(string $tipo = 'pos'): array
    {
        return $this->inconsistenciasCalculadas[$tipo] ??= $this->calcularInconsistencias($tipo);
    }

    /**
     * Las mismas observaciones que inconsistencias(), solo para las facturas indicadas,
     * que deben haber salido de facturas() en la misma transacción (exportación por lotes:
     * no se carga el mapa de todo el periodo).
     *
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    public function inconsistenciasDe(array $ids, string $tipo = 'pos'): array
    {
        return $ids === [] ? [] : $this->calcularInconsistencias($tipo, $ids);
    }

    private function calcularInconsistencias(string $tipo, ?array $ids = null): array
    {
        $facturas = fn () => $ids === null ? $this->facturas($tipo) : $this->facturasPorId($ids, $tipo);
        // Solo los pagos de las facturas del filtro (antes se agrupaban todos los pagos de la
        // historia para unirlos después con las del filtro: mismo resultado, mucho más trabajo).
        $pagos = DB::table('metodos_pago')
            ->select('factura_id', DB::raw('COALESCE(SUM(valor), 0) as pagado'), DB::raw('SUM(CASE WHEN valor IS NULL THEN 1 ELSE 0 END) as nulos'), DB::raw('COUNT(*) as metodos'))
            ->whereIn('metodos_pago.factura_id', $ids ?? $facturas()->select('facturas.id'))
            ->groupBy('factura_id');

        $resultado = [];
        foreach ($facturas()->leftJoinSub($pagos, 'p', 'p.factura_id', '=', 'facturas.id')->orderBy('facturas.id') // orden fijo
            ->get(['facturas.id', 'facturas.monto_total', 'facturas.cambio', 'p.pagado', 'p.nulos', 'p.metodos']) as $f) {
            $total = Dinero::desdeBaseDeDatos($f->monto_total);
            $cambio = Dinero::desdeBaseDeDatos($f->cambio);
            $pagado = Dinero::desdeBaseDeDatos($f->pagado);
            $notas = [];
            if ((int) $f->metodos === 0) {
                if ($total > 0) {
                    $notas[] = 'Sin métodos de pago registrados';
                }
            } else {
                if ((int) $f->nulos > 0) {
                    $notas[] = 'Método de pago sin valor registrado';
                }
                if ($pagado - $cambio !== $total) {
                    $notas[] = 'Pagos - cambio ('.Dinero::formato($pagado - $cambio).') distinto del total ('.Dinero::formato($total).')';
                }
            }
            if ($notas !== []) {
                $resultado[(int) $f->id] = implode('; ', $notas);
            }
        }

        return $resultado;
    }

    /**
     * Calidad de los datos del filtro: registros históricos sin datos comprobados.
     *
     * @return array{sin_fecha_cobro:int, sin_hora:int, sin_turno:int, sin_cajero:int, inconsistentes:int}
     */
    public function calidadDatos(): array
    {
        $fila = $this->facturas()->selectRaw('SUM(CASE WHEN facturas.pagada_at IS NULL THEN 1 ELSE 0 END) as sin_fecha_cobro,
            SUM(CASE WHEN facturas.pagada_at IS NULL AND facturas.created_at IS NULL THEN 1 ELSE 0 END) as sin_hora,
            SUM(CASE WHEN facturas.apertura_caja_id IS NULL THEN 1 ELSE 0 END) as sin_turno,
            SUM(CASE WHEN facturas.cobrado_por IS NULL THEN 1 ELSE 0 END) as sin_cajero')->first();

        return [
            'sin_fecha_cobro' => (int) ($fila->sin_fecha_cobro ?? 0),
            'sin_hora' => (int) ($fila->sin_hora ?? 0),
            'sin_turno' => (int) ($fila->sin_turno ?? 0),
            'sin_cajero' => (int) ($fila->sin_cajero ?? 0),
            'inconsistentes' => count($this->inconsistencias()),
        ];
    }

    /** Fecha legible o "No disponible". */
    public static function fechaODato(?string $valor): string
    {
        return $valor ? Carbon::parse($valor)->format('Y-m-d H:i:s') : self::NO_DISPONIBLE;
    }
}
