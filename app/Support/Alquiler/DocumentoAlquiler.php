<?php

namespace App\Support\Alquiler;

use App\Models\Factura;
use App\Support\Dinero;

/**
 * Datos del documento de un alquiler guardado (vista de impresión y PDF).
 *
 * Todo procede de la base de datos y se calcula en el servidor: líneas,
 * subtotales, total, pagos confirmados, saldo y estado. La pantalla de
 * impresión y el PDF usan la misma plantilla con estos mismos datos, por lo que
 * coinciden. No es facturación electrónica ni cambia la naturaleza tributaria
 * del documento; una factura pendiente se rotula como tal y nunca como
 * comprobante de pago completo.
 */
final class DocumentoAlquiler
{
    public const EMPRESA = [
        'nombre' => 'ESENCIA RETRO',
        'nit' => '1,007,450,540',
        'telefono' => '3162218491 - 3209180085',
        'ciudad' => 'Bogotá',
        'correo' => 'esenciaretro10@gmail.com',
    ];

    public static function datos(Factura $factura): array
    {
        $factura->loadMissing(['productos.producto', 'metodosPago', 'pagosAlquiler.usuario']);
        $cuenta = CuentaAlquiler::para($factura);

        $lineas = [];
        foreach ($factura->productos as $i => $it) {
            $lineas[] = [
                'n' => $i + 1,
                'descripcion' => $it->descripcion ?? ($it->producto?->nombre ?? 'Concepto'),
                'cantidad' => self::cantidad((string) $it->cantidad),
                'precio' => Dinero::formato(Dinero::desdeBaseDeDatos($it->precio_unitario)),
                'subtotal' => Dinero::formato(Dinero::subtotalLinea($it->precio_unitario, $it->cantidad)),
            ];
        }

        $pagos = [];
        foreach ($factura->pagosAlquiler as $pago) {
            $pagos[] = [
                'fecha' => $pago->recibido_at?->format('d/m/Y H:i'),
                'metodo' => PagosAlquiler::METODOS[$pago->metodo] ?? $pago->metodo,
                'valor' => Dinero::formato(Dinero::desdeBaseDeDatos($pago->valor)),
                'usuario' => $pago->usuario?->name ?? 'No disponible',
                'referencia' => $pago->referencia,
            ];
        }

        // Medios registrados antes del registro individual de pagos (solo informativos)
        $historicos = [];
        foreach ($factura->metodosPago as $m) {
            $historicos[] = [
                'metodo' => $m->metodo ?: 'Sin método',
                'valor' => $m->valor === null ? 'Sin valor registrado' : Dinero::formato(Dinero::desdeBaseDeDatos($m->valor)),
            ];
        }

        $saldo = $cuenta->saldo();

        return [
            'empresa' => self::EMPRESA,
            'id' => $factura->id,
            'numero' => $factura->numero_orden ?? (string) $factura->id,
            'fecha' => $factura->fecha ? \Carbon\Carbon::parse($factura->fecha)->format('d/m/Y') : '—',
            'orden_compra' => $factura->orden_compra,
            'cliente' => [
                'nombre' => $factura->persona,
                'nit' => $factura->nit,
                'direccion' => $factura->direccion,
                'telefono' => $factura->telefono,
                'ciudad' => $factura->ciudad,
            ],
            'lineas' => $lineas,
            'total' => Dinero::formato($cuenta->total),
            'pagado' => Dinero::formato($cuenta->pagado),
            'saldo' => $saldo === null ? 'No determinable (registro histórico)' : Dinero::formato($saldo),
            'estado' => $cuenta->estado,
            'estado_etiqueta' => $cuenta->etiqueta(),
            'leyenda' => self::leyenda($cuenta),
            'aviso' => $cuenta->aviso,
            'pagos' => $pagos,
            'metodos_historicos' => $historicos,
            'observaciones' => $factura->observaciones,
            'cuenta' => $cuenta,
        ];
    }

    /** Leyenda visible del estado: deja claro si el documento acredita o no el pago. */
    private static function leyenda(CuentaAlquiler $cuenta): string
    {
        return match ($cuenta->estado) {
            CuentaAlquiler::PAGADO => 'PAGADO: los pagos registrados cubren el total.',
            CuentaAlquiler::PARCIAL => 'PARCIALMENTE PAGADO: saldo pendiente '.Dinero::formato((int) $cuenta->saldo()).'. Este documento no acredita el pago total.',
            CuentaAlquiler::PENDIENTE => 'PENDIENTE DE PAGO: no se han registrado pagos. Este documento no es comprobante de pago.',
            CuentaAlquiler::HISTORICO_PAGADO => 'PAGADO (REGISTRO HISTÓRICO): marcado como pagado antes del registro individual de pagos.',
            default => 'EN REVISIÓN: información de pagos histórica pendiente de revisión administrativa. No es comprobante de pago.',
        };
    }

    private static function cantidad(string $valor): string
    {
        $texto = bcadd($valor, '0', 2);

        return str_ends_with($texto, '.00') ? substr($texto, 0, -3) : rtrim($texto, '0');
    }

    /** Logo embebido (data URI) para DomPDF: no depende de URL, servidor ni Vite. */
    public static function logoDataUri(): ?string
    {
        $ruta = public_path('img/logo.png');
        if (! is_file($ruta)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode((string) file_get_contents($ruta));
    }
}
