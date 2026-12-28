{{--
    Factura de alquiler guardada: misma plantilla para la pantalla de impresión
    (modo html) y el PDF (modo pdf, DomPDF). Solo estilos en línea compatibles
    con DomPDF (tablas, sin flex/grid), sin Vite ni recursos externos. Todos los
    valores llegan calculados desde el servidor (App\Support\Alquiler\DocumentoAlquiler).
--}}
@php
    $logo = $modo === 'pdf' ? \App\Support\Alquiler\DocumentoAlquiler::logoDataUri() : asset('img/logo.png');
    $colorEstado = match ($doc['estado']) {
        'pagado', 'historico_pagado' => '#166534',
        'parcial' => '#92400e',
        default => '#991b1b',
    };
    $fondoEstado = match ($doc['estado']) {
        'pagado', 'historico_pagado' => '#dcfce7',
        'parcial' => '#fef3c7',
        default => '#fee2e2',
    };
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Alquiler {{ $doc['numero'] }} - Esencia Retro</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 9pt; color: #111827; margin: 0; background: #fff; }
        .hoja { max-width: 186mm; margin: 0 auto; }
        table { border-collapse: collapse; width: 100%; }
        td, th { vertical-align: top; }
        .empresa { font-size: 13pt; font-weight: bold; letter-spacing: 0.5pt; }
        .meta { font-size: 8pt; color: #4b5563; }
        .titulo { font-size: 13pt; font-weight: bold; color: #8a6d1f; letter-spacing: 1pt; text-align: right; }
        .etiqueta { font-size: 7pt; color: #6b7280; text-transform: uppercase; letter-spacing: 0.5pt; }
        .caja { border: 1px solid #d1d5db; padding: 6pt 8pt; }
        .items th { background: #f3f4f6; font-size: 8pt; text-transform: uppercase; color: #374151; padding: 5pt 6pt; border-bottom: 1px solid #d1d5db; text-align: left; }
        .items td { padding: 5pt 6pt; border-bottom: 1px solid #e5e7eb; }
        .der { text-align: right; }
        .centro { text-align: center; }
        .totales td { padding: 3pt 6pt; }
        .total-final { font-size: 12pt; font-weight: bold; }
        .estado { padding: 6pt 8pt; font-weight: bold; font-size: 9pt; }
        .aviso { border: 1px solid #f59e0b; background: #fffbeb; color: #78350f; padding: 6pt 8pt; font-size: 8pt; }
        .pagos th { font-size: 7.5pt; text-transform: uppercase; color: #374151; padding: 4pt 5pt; border-bottom: 1px solid #d1d5db; text-align: left; }
        .pagos td { font-size: 8pt; padding: 4pt 5pt; border-bottom: 1px solid #f3f4f6; }
        .pie { font-size: 7pt; color: #6b7280; margin-top: 10pt; text-align: center; }
        @media print { .no-print { display: none; } body { padding: 0; } }
        @media screen { body { padding: 12mm; background: #f3f4f6; } .hoja { background: #fff; padding: 10mm; box-shadow: 0 1px 6px rgba(0,0,0,.15); } }
    </style>
</head>
<body>
<div class="hoja">
    @if($modo === 'html')
        <div class="no-print" style="text-align:right;margin-bottom:8pt;">
            <button type="button" onclick="window.print()" style="padding:6px 14px;cursor:pointer;">Imprimir</button>
            <a href="{{ route('admin.alquiler.pdf', $doc['id']) }}" style="margin-left:8px;">Descargar PDF</a>
        </div>
    @endif

    {{-- Encabezado --}}
    <table>
        <tr>
            <td style="width:70pt;">
                @if($logo)
                    <img src="{{ $logo }}" alt="Esencia Retro" style="width:62pt;height:auto;">
                @endif
            </td>
            <td style="padding-left:8pt;">
                <div class="empresa">{{ $doc['empresa']['nombre'] }}</div>
                <div class="meta">NIT: {{ $doc['empresa']['nit'] }}</div>
                <div class="meta">Tel: {{ $doc['empresa']['telefono'] }}</div>
                <div class="meta">Ciudad: {{ $doc['empresa']['ciudad'] }}</div>
                <div class="meta">Correo: {{ $doc['empresa']['correo'] }}</div>
            </td>
            <td style="width:170pt;">
                <div class="titulo">FACTURA DE VENTA</div>
                <div class="meta der" style="margin-top:4pt;">Alquiler / evento</div>
                <table style="margin-top:6pt;">
                    <tr><td class="etiqueta der">No.</td><td class="der" style="font-weight:bold;font-size:11pt;">{{ $doc['numero'] }}</td></tr>
                    <tr><td class="etiqueta der">Fecha</td><td class="der">{{ $doc['fecha'] }}</td></tr>
                    <tr><td class="etiqueta der">Orden de compra</td><td class="der">{{ $doc['orden_compra'] ?: '—' }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    {{-- Estado --}}
    <div class="estado" style="margin-top:8pt;color:{{ $colorEstado }};background:{{ $fondoEstado }};">
        Estado: {{ $doc['estado_etiqueta'] }} — {{ $doc['leyenda'] }}
    </div>
    @if($doc['aviso'])
        <div class="aviso" style="margin-top:4pt;">{{ $doc['aviso'] }}</div>
    @endif

    {{-- Cliente --}}
    <table class="caja" style="margin-top:8pt;">
        <tr>
            <td style="width:50%;">
                <div class="etiqueta">Señores</div>
                <div style="font-weight:bold;">{{ $doc['cliente']['nombre'] ?: '—' }}</div>
                <div class="etiqueta" style="margin-top:3pt;">NIT / Cédula</div>
                <div>{{ $doc['cliente']['nit'] ?: '—' }}</div>
                <div class="etiqueta" style="margin-top:3pt;">Dirección</div>
                <div>{{ $doc['cliente']['direccion'] ?: '—' }}</div>
            </td>
            <td style="width:50%;">
                <div class="etiqueta">Teléfono</div>
                <div>{{ $doc['cliente']['telefono'] ?: '—' }}</div>
                <div class="etiqueta" style="margin-top:3pt;">Ciudad</div>
                <div>{{ $doc['cliente']['ciudad'] ?: '—' }}</div>
            </td>
        </tr>
    </table>

    {{-- Conceptos --}}
    <table class="items" style="margin-top:8pt;">
        <thead>
            <tr>
                <th class="centro" style="width:24pt;">Ítem</th>
                <th>Descripción</th>
                <th class="centro" style="width:50pt;">Cant.</th>
                <th class="der" style="width:80pt;">Vr. unitario</th>
                <th class="der" style="width:85pt;">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach($doc['lineas'] as $l)
                <tr>
                    <td class="centro">{{ $l['n'] }}</td>
                    <td>{{ $l['descripcion'] }}</td>
                    <td class="centro">{{ $l['cantidad'] }}</td>
                    <td class="der">{{ $l['precio'] }}</td>
                    <td class="der">{{ $l['subtotal'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    {{-- Totales y observaciones --}}
    <table style="margin-top:8pt;">
        <tr>
            <td style="width:55%;padding-right:10pt;">
                <div class="etiqueta">Observaciones</div>
                <div style="white-space:pre-wrap;">{{ $doc['observaciones'] ?: '—' }}</div>
            </td>
            <td style="width:45%;">
                <table class="totales caja">
                    <tr><td>Total</td><td class="der total-final">{{ $doc['total'] }}</td></tr>
                    <tr><td>Pagos confirmados</td><td class="der">{{ $doc['pagado'] }}</td></tr>
                    <tr><td style="font-weight:bold;">Saldo pendiente</td><td class="der" style="font-weight:bold;">{{ $doc['saldo'] }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    {{-- Pagos confirmados --}}
    <div class="etiqueta" style="margin-top:10pt;">Pagos confirmados</div>
    @if(count($doc['pagos']))
        <table class="pagos">
            <thead><tr><th>Fecha y hora</th><th>Método</th><th>Recibido por</th><th>Referencia</th><th class="der">Valor</th></tr></thead>
            <tbody>
                @foreach($doc['pagos'] as $p)
                    <tr>
                        <td>{{ $p['fecha'] }}</td>
                        <td>{{ $p['metodo'] }}</td>
                        <td>{{ $p['usuario'] }}</td>
                        <td>{{ $p['referencia'] ?: '—' }}</td>
                        <td class="der">{{ $p['valor'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <div style="font-size:8pt;color:#6b7280;">No hay pagos registrados.</div>
    @endif

    @if(count($doc['metodos_historicos']))
        <div class="etiqueta" style="margin-top:8pt;">Medios de pago registrados antes del registro individual de pagos (informativo)</div>
        <table class="pagos">
            @foreach($doc['metodos_historicos'] as $m)
                <tr><td>{{ $m['metodo'] }}</td><td class="der">{{ $m['valor'] }}</td></tr>
            @endforeach
        </table>
    @endif

    <div class="pie">Documento generado con la información registrada en Esencia Retro.</div>
</div>
@if($modo === 'html' && $autoimprimir)
    <script>window.addEventListener('load', function () { window.print(); });</script>
@endif
</body>
</html>
