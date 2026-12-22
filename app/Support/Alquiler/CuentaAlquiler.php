<?php

namespace App\Support\Alquiler;

use App\Exceptions\OperacionRechazada;
use App\Models\Factura;
use App\Support\Dinero;
use App\Support\EstadoFactura;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Estado financiero de un alquiler (factura tipo "evento"), derivado SIEMPRE de
 * los pagos confirmados (pagos_alquiler), nunca de una selección del usuario.
 *
 * Estados:
 *  - pendiente: sin pagos registrados (saldo = total).
 *  - parcial:   pagos registrados por menos del total.
 *  - pagado:    pagos registrados que cubren el total (o total 0).
 *  - historico_pagado: factura anterior al registro individual de pagos marcada
 *    como pagada (estatus) sin pagos registrados. Se conserva como pagada: no se
 *    convierte en pendiente ni admite nuevos cobros. Si faltan valor, fecha o
 *    usuario del pago se muestra un aviso de información histórica incompleta.
 *  - historico_indeterminado: factura no pagada con valores en metodos_pago
 *    anteriores a esta etapa (posibles anticipos sin fecha ni usuario). No se
 *    inventa si fueron recibidos: requiere revisión administrativa y no admite
 *    nuevos pagos ni eliminación hasta entonces.
 *
 * Una factura histórica pendiente SIN valores registrados se trata como
 * pendiente normal (no hay nada que interpretar).
 */
final class CuentaAlquiler
{
    public const PENDIENTE = 'pendiente';

    public const PARCIAL = 'parcial';

    public const PAGADO = 'pagado';

    public const HISTORICO_PAGADO = 'historico_pagado';

    public const HISTORICO_INDETERMINADO = 'historico_indeterminado';

    public const ETIQUETAS = [
        self::PENDIENTE => 'Pendiente',
        self::PARCIAL => 'Parcialmente pagado',
        self::PAGADO => 'Pagado',
        self::HISTORICO_PAGADO => 'Pagado (histórico)',
        self::HISTORICO_INDETERMINADO => 'Revisión histórica',
    ];

    private function __construct(
        public readonly int $total,
        public readonly int $pagado,
        public readonly int $pagos,
        public readonly string $estado,
        public readonly int $valoresHistoricos,
        public readonly ?string $aviso,
    ) {}

    /** Estado de una factura leyendo sus pagos (usar con la factura bloqueada si se va a modificar). */
    public static function para(Factura $factura): self
    {
        $pagos = DB::table('pagos_alquiler')->where('factura_id', $factura->id)
            ->selectRaw('COALESCE(SUM(valor), 0) as total, COUNT(*) as cantidad')->first();
        $metodos = DB::table('metodos_pago')->where('factura_id', $factura->id)
            ->selectRaw('COALESCE(SUM(valor), 0) as valor, COUNT(*) as cantidad, SUM(CASE WHEN valor IS NULL THEN 1 ELSE 0 END) as nulos')->first();

        return self::calcular(
            Dinero::desdeBaseDeDatos($factura->getRawOriginal('monto_total') ?? $factura->monto_total),
            $factura->estatus,
            Dinero::desdeBaseDeDatos($pagos->total),
            (int) $pagos->cantidad,
            Dinero::desdeBaseDeDatos($metodos->valor),
            (int) $metodos->cantidad,
            (int) $metodos->nulos,
            $factura->pagada_at !== null,
            $factura->cobrado_por !== null,
        );
    }

    /** Agrega a una consulta de facturas las columnas que necesita desdeFila(). */
    public static function conResumen(Builder|EloquentBuilder $consulta): Builder|EloquentBuilder
    {
        return $consulta->addSelect([
            'pagos_registrados_valor' => DB::table('pagos_alquiler')->selectRaw('COALESCE(SUM(valor), 0)')->whereColumn('pagos_alquiler.factura_id', 'facturas.id'),
            'pagos_registrados_cantidad' => DB::table('pagos_alquiler')->selectRaw('COUNT(*)')->whereColumn('pagos_alquiler.factura_id', 'facturas.id'),
            'metodos_historicos_valor' => DB::table('metodos_pago')->selectRaw('COALESCE(SUM(valor), 0)')->whereColumn('metodos_pago.factura_id', 'facturas.id'),
            'metodos_historicos_cantidad' => DB::table('metodos_pago')->selectRaw('COUNT(*)')->whereColumn('metodos_pago.factura_id', 'facturas.id'),
            'metodos_historicos_nulos' => DB::table('metodos_pago')->selectRaw('COUNT(*)')->whereColumn('metodos_pago.factura_id', 'facturas.id')->whereNull('valor'),
        ]);
    }

    /** Estado a partir de una fila obtenida con conResumen() (modelo o stdClass). */
    public static function desdeFila(object $fila): self
    {
        $crudo = fn (string $c) => $fila instanceof Factura ? $fila->getRawOriginal($c) : ($fila->{$c} ?? null);

        return self::calcular(
            Dinero::desdeBaseDeDatos($crudo('monto_total')),
            $crudo('estatus'),
            Dinero::desdeBaseDeDatos($crudo('pagos_registrados_valor')),
            (int) $crudo('pagos_registrados_cantidad'),
            Dinero::desdeBaseDeDatos($crudo('metodos_historicos_valor')),
            (int) $crudo('metodos_historicos_cantidad'),
            (int) $crudo('metodos_historicos_nulos'),
            $crudo('pagada_at') !== null,
            $crudo('cobrado_por') !== null,
        );
    }

    public static function calcular(int $total, ?string $estatus, int $pagado, int $pagos, int $metodosValor, int $metodos, int $metodosNulos, bool $conFechaCobro, bool $conCobrador): self
    {
        if ($pagos > 0) {
            $estado = $pagado >= $total ? self::PAGADO : self::PARCIAL;

            return new self($total, $pagado, $pagos, $estado, $metodosValor, null);
        }

        if ($total === 0) {
            // Nada que cobrar (p. ej. cortesía con precio 0)
            return new self(0, 0, 0, self::PAGADO, $metodosValor, null);
        }

        if (EstadoFactura::esPagada($estatus)) {
            $faltantes = [];
            if ($metodos === 0) {
                $faltantes[] = 'método y valor del pago';
            } elseif ($metodosNulos > 0) {
                $faltantes[] = 'valor del pago';
            } elseif ($metodosValor !== $total) {
                $faltantes[] = 'valores que coincidan con el total ('.Dinero::formato($metodosValor).' registrados)';
            }
            if (! $conFechaCobro) {
                $faltantes[] = 'fecha del pago';
            }
            if (! $conCobrador) {
                $faltantes[] = 'usuario que recibió el pago';
            }
            $aviso = $faltantes === [] ? null
                : 'Información histórica incompleta: marcada como pagada antes del registro individual de pagos; no se registró '
                    .implode(', ', $faltantes).'. Se conserva como pagada y no admite nuevos cobros.';

            return new self($total, 0, 0, self::HISTORICO_PAGADO, $metodosValor, $aviso);
        }

        if ($metodosValor > 0) {
            return new self($total, 0, 0, self::HISTORICO_INDETERMINADO, $metodosValor,
                'Información histórica incompleta: tiene valores de pago registrados antes del registro individual de pagos ('
                .Dinero::formato($metodosValor).') sin fecha ni usuario; no se puede confirmar si fueron anticipos recibidos. '
                .'Requiere revisión administrativa antes de registrar pagos o eliminarla.');
        }

        return new self($total, 0, 0, self::PENDIENTE, 0, null);
    }

    public function esHistorico(): bool
    {
        return in_array($this->estado, [self::HISTORICO_PAGADO, self::HISTORICO_INDETERMINADO], true);
    }

    /** Saldo pendiente en centavos (null si es histórico: no se puede determinar con los datos guardados). */
    public function saldo(): ?int
    {
        return $this->esHistorico() ? null : max(0, $this->total - $this->pagado);
    }

    public function etiqueta(): string
    {
        return self::ETIQUETAS[$this->estado];
    }

    public function aceptaPagos(): bool
    {
        return in_array($this->estado, [self::PENDIENTE, self::PARCIAL], true) && $this->saldo() > 0;
    }

    /** Cambios que alteran el total o los ítems facturados (cantidades, precios, productos, líneas). */
    public function bloqueaCambiosFinancieros(): bool
    {
        return $this->pagos > 0 || $this->esHistorico();
    }

    public function bloqueaEliminacion(): bool
    {
        return $this->pagos > 0 || $this->esHistorico();
    }

    public function motivoBloqueo(): string
    {
        return match (true) {
            $this->estado === self::HISTORICO_PAGADO => 'El alquiler figura como pagado (registro histórico).',
            $this->estado === self::HISTORICO_INDETERMINADO => 'El alquiler tiene valores de pago históricos pendientes de revisión.',
            default => 'El alquiler tiene pagos registrados ('.Dinero::formato($this->pagado).').',
        };
    }

    public function exigirCambiosFinancierosPermitidos(): void
    {
        if ($this->bloqueaCambiosFinancieros()) {
            throw OperacionRechazada::conflicto($this->motivoBloqueo().' No se pueden modificar cantidades, precios, productos ni líneas '
                .'porque alterarían el total o los pagos registrados. Las correcciones financieras requieren el procedimiento formal '
                .'de anulaciones (etapa 05.4). Sí puedes editar los datos del cliente, descripciones y observaciones.');
        }
    }

    /** Resumen para JSON y vistas (montos en pesos con 2 decimales). */
    public function resumen(): array
    {
        $saldo = $this->saldo();

        return [
            'estado' => $this->estado,
            'estado_etiqueta' => $this->etiqueta(),
            'total' => Dinero::aDecimal($this->total),
            'pagado' => Dinero::aDecimal($this->pagado),
            'saldo' => $saldo === null ? null : Dinero::aDecimal($saldo),
            'historico' => $this->esHistorico(),
            'aviso' => $this->aviso,
            'acepta_pagos' => $this->aceptaPagos(),
            'cambios_financieros_bloqueados' => $this->bloqueaCambiosFinancieros(),
        ];
    }

    /**
     * Sincroniza estatus/pagada_at/cobrado_por de la factura con sus pagos
     * registrados (solo alquileres con pagos o pendientes; los históricos no se
     * tocan). Debe llamarse con la factura bloqueada.
     */
    public static function sincronizar(Factura $factura): self
    {
        $cuenta = self::para($factura);
        if ($cuenta->esHistorico()) {
            return $cuenta;
        }

        // Solo pagos registrados marcan la factura como pagada (un total 0 sin
        // pagos se muestra pagado, pero su estatus queda pendiente para que, si
        // luego se agregan ítems, no se confunda con un histórico pagado).
        if ($cuenta->estado === self::PAGADO && $cuenta->pagos > 0) {
            $ultimo = DB::table('pagos_alquiler')->where('factura_id', $factura->id)->orderByDesc('recibido_at')->orderByDesc('id')->first();
            $factura->forceFill([
                'estatus' => 'pagada',
                'pagada_at' => $ultimo?->recibido_at ?? $factura->pagada_at ?? now(),
                'cobrado_por' => $ultimo?->user_id ?? $factura->cobrado_por,
            ])->save();
        } else {
            $factura->forceFill(['estatus' => 'pendiente', 'pagada_at' => null, 'cobrado_por' => null])->save();
        }

        return $cuenta;
    }
}
