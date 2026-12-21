<?php

namespace App\Support\Reportes;

use App\Models\AperturaCaja;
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
 *    informan aparte y no se mezclan con las cifras POS ni con el arqueo.
 *  - Fecha de referencia = fecha de cobro (pagada_at). Para facturas históricas
 *    sin fecha de cobro registrada se usa la fecha de creación, y se marca
 *    "no disponible" en el detalle (no se usa updated_at ni se inventa).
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
    public const FECHA_SQL = 'COALESCE(facturas.pagada_at, facturas.created_at)';

    public const PERIODOS = ['diario', 'semanal', 'mensual', 'anual'];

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

    /** Facturas del tipo indicado, pagadas, dentro del filtro. */
    public function facturas(string $tipo = 'pos'): Builder
    {
        $consulta = DB::table('facturas')
            ->where('facturas.tipo', $tipo)
            ->whereIn(DB::raw(EstadoFactura::SQL_FACTURAS), EstadoFactura::PAGADA);

        if ($this->turno) {
            return $consulta->where('facturas.apertura_caja_id', $this->turno->id);
        }

        return $consulta->whereBetween(DB::raw(self::FECHA_SQL), [
            $this->desde->format('Y-m-d H:i:s'),
            $this->hasta->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Resumen POS en centavos.
     *
     * @return array{ventas:int, pedidos:int, ticket_promedio:int, productos:int,
     *   efectivo_recibido:int, cambio:int, efectivo_neto:int, tarjeta:int, qr:int, total_metodos:int}
     */
    public function resumen(): array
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

    /** Alquileres pagados en el mismo filtro (informativo, separado de POS). */
    public function alquileres(): array
    {
        if ($this->turno) {
            return ['total' => 0, 'cantidad' => 0, 'aplica' => false];
        }
        $fila = $this->facturas('evento')->selectRaw('COALESCE(SUM(facturas.monto_total), 0) as total, COUNT(*) as cantidad')->first();

        return ['total' => Dinero::desdeBaseDeDatos($fila->total), 'cantidad' => (int) $fila->cantidad, 'aplica' => true];
    }

    /** Productos vendidos (POS) con cantidad e ingreso en centavos. */
    public function productos(): \Illuminate\Support\Collection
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
        $conteo = $this->facturas()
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

    /** Fecha legible o "No disponible". */
    public static function fechaODato(?string $valor): string
    {
        return $valor ? Carbon::parse($valor)->format('Y-m-d H:i:s') : self::NO_DISPONIBLE;
    }
}
