@php
    use App\Support\AccesoFacturas;
    use App\Support\Caja\MetodosPago;
    use App\Support\Dinero;

    // Ancho del rollo térmico: 58 mm (predeterminado) o 80 mm. El área imprimible
    // real depende de la impresora; estos márgenes son los habituales (48 / 72 mm).
    $ancho = in_array((string) request('ancho'), ['58', '80'], true) ? (int) request('ancho') : 58;
    $areaMm = $ancho === 80 ? 72 : 48;
    $esPagada = AccesoFacturas::estaPagada($factura);
    $pesos = fn ($centavos) => '$'.number_format(intdiv($centavos, 100), 0, ',', '.').($centavos % 100 ? ','.str_pad((string) ($centavos % 100), 2, '0', STR_PAD_LEFT) : '');

    $pagosPorMetodo = [MetodosPago::EFECTIVO => 0, MetodosPago::TARJETA => 0, MetodosPago::QR => 0];
    foreach ($factura->metodosPago as $mp) {
        $pagosPorMetodo[MetodosPago::clasificar($mp->metodo)] += Dinero::desdeBaseDeDatos($mp->getRawOriginal('valor'));
    }
    $cambio = Dinero::desdeBaseDeDatos($factura->getRawOriginal('cambio'));
    $total = Dinero::desdeBaseDeDatos($factura->getRawOriginal('monto_total'));
    // Descuentos registrados en cada línea al venderla (las ventas anteriores no tienen)
    $resumenDescuentos = \App\Support\Descuentos\PreciosPromocionales::resumen($factura->productos);

    $logoPath = public_path('img/logo-bw.png');
    $logoBase64 = file_exists($logoPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath)) : '';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ticket #{{ $factura->numero_orden ?? str_pad($factura->id, 4, '0', STR_PAD_LEFT) }}</title>
    <style>
        /* Impresoras térmicas: rollo de {{ $ancho }} mm, alto según contenido */
        @page { size: {{ $ancho }}mm auto; margin: 0; }
        * { box-sizing: border-box; }
        body {
            font-family: 'Courier New', Courier, monospace;
            font-size: {{ $ancho === 80 ? '12px' : '10px' }};
            line-height: 1.25;
            color: #000;
            background: #fff;
            margin: 0 auto;
            padding: 2mm;
            width: {{ $areaMm }}mm;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .text-center { text-align: center; }
        .text-right { text-align: right; }
        .text-left { text-align: left; }
        .font-bold { font-weight: bold; }
        .uppercase { text-transform: uppercase; }
        .mb-1 { margin-bottom: 1mm; }
        .mb-2 { margin-bottom: 2mm; }
        .mt-2 { margin-top: 2mm; }
        .small { font-size: 0.9em; }
        .divider { border-bottom: 1px dashed #000; margin: 1.5mm 0; }
        .logo { max-width: {{ $ancho === 80 ? 50 : 38 }}mm; width: 100%; height: auto; margin: 0 auto 1mm; display: block; object-fit: contain; }
        table { width: 100%; border-collapse: collapse; }
        table th, table td { padding: 0.5mm 0; vertical-align: top; word-break: break-word; }
        .col-qty { width: 14%; }
        .col-desc { width: 56%; }
        .col-total { width: 30%; text-align: right; white-space: nowrap; }
        .componente { padding-left: 2mm; }
        .aviso { border: 2px solid #000; padding: 1mm; }
        .acciones { margin: 3mm 0; display: flex; gap: 2mm; justify-content: center; flex-wrap: wrap; }
        .acciones a, .acciones button { font: inherit; padding: 2mm 3mm; cursor: pointer; background: #000; color: #fff; border: none; border-radius: 1mm; text-decoration: none; }
        .acciones a.inactivo { background: #fff; color: #000; border: 1px solid #000; }

        @media screen {
            html { background: #e5e5e5; }
            body { margin: 4mm auto; box-shadow: 0 0 4px rgba(0,0,0,.3); }
        }
        @media print {
            html, body { background: #fff; }
            body { margin: 0; box-shadow: none; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>

    <div class="text-center mb-2">
        @if($logoBase64)
            <img src="{{ $logoBase64 }}" class="logo" alt="Esencia Retro">
        @endif
        <div class="font-bold uppercase">ESENCIA RETRO</div>
        <div>NIT: 1,007,450,540</div>
        <div>Tel: 3162218491 - 3209180085</div>
        <div>Ciudad Soacha San Mateo</div>
        <div>Correo: esenciaretro10@gmail.com</div>
    </div>

    @unless($esPagada)
        <div class="text-center font-bold uppercase mb-2 aviso">
            Pedido {{ $factura->estatus ?: 'sin cobrar' }}<br>No es comprobante de pago
        </div>
    @endunless

    <div class="divider"></div>

    <div class="mb-2">
        <div><span class="font-bold">Ticket:</span> #{{ $factura->numero_orden ?? str_pad($factura->id, 4, '0', STR_PAD_LEFT) }}</div>
        {{-- Fecha real registrada: cobro si existe; si no, la del pedido (nunca la hora actual) --}}
        @if($factura->pagada_at)
            <div><span class="font-bold">Cobro:</span> {{ $factura->pagada_at->format('d/m/Y H:i') }}</div>
        @elseif($factura->created_at)
            <div><span class="font-bold">Pedido:</span> {{ $factura->created_at->format('d/m/Y H:i') }}</div>
        @elseif($factura->fecha)
            <div><span class="font-bold">Pedido:</span> {{ \Illuminate\Support\Carbon::parse($factura->fecha)->format('d/m/Y') }}</div>
        @endif
        <div><span class="font-bold">Mesa:</span> {{ $factura->mesa->nombre ?? 'Venta directa' }}</div>
    </div>

    <div class="divider"></div>

    <table class="mb-2">
        <thead>
            <tr>
                <th class="text-left col-qty">Cant</th>
                <th class="text-left col-desc">Producto</th>
                <th class="text-right col-total">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach($factura->productos as $pxf)
                @php
                    // Nombre y precio registrados en la venta (no los actuales del catálogo)
                    $nombre = $pxf->descripcion ?: ($pxf->producto->nombre ?? 'Producto');
                    $precio = Dinero::desdeBaseDeDatos($pxf->getRawOriginal('precio_unitario'));
                    $subtotal = Dinero::subtotalLinea($pxf->getRawOriginal('precio_unitario'), $pxf->getRawOriginal('cantidad'));
                    $cantidad = rtrim(rtrim((string) $pxf->getRawOriginal('cantidad'), '0'), '.');
                @endphp
                <tr>
                    <td class="col-qty">{{ $cantidad }}</td>
                    <td class="col-desc">
                        {{ $nombre }}
                        @php $comercialRecibo = \App\Support\Descuentos\PrecioComercial::desdeLinea($pxf); @endphp
                        @if($comercialRecibo->tienePromocion())
                            <div class="small">{{ $cantidad }} x <s>{{ $pesos($comercialRecibo->originalCentavos) }}</s> {{ $pesos($precio) }}</div>
                            <div class="small descuento">Desc. {{ \App\Support\Descuentos\PreciosPromocionales::porcentajeCorto($comercialRecibo->porcentajeCentesimas) }}% {{ $comercialRecibo->promocionNombre }}: -{{ $pesos(Dinero::subtotalLinea(Dinero::aDecimal($comercialRecibo->descuentoCentavos), $pxf->getRawOriginal('cantidad'))) }}</div>
                        @else
                            <div class="small">{{ $cantidad }} x {{ $pesos($precio) }}</div>
                        @endif
                        @foreach($pxf->petacoItems as $componente)
                            <div class="small componente">+ {{ $componente->cantidad }} {{ $componente->producto->nombre ?? 'Bebida #'.$componente->producto_id }}</div>
                        @endforeach
                    </td>
                    <td class="col-total">{{ $pesos($subtotal) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="divider"></div>

    @if($resumenDescuentos['descuento'] > 0)
        <table class="mb-2">
            <tr><td class="text-left">Subtotal antes de descuentos</td><td class="text-right">{{ $pesos($resumenDescuentos['bruto']) }}</td></tr>
            <tr><td class="text-left">Total ahorrado</td><td class="text-right">-{{ $pesos($resumenDescuentos['descuento']) }}</td></tr>
        </table>
    @endif

    <table class="mb-2 font-bold">
        <tr>
            <td class="text-left uppercase">Total</td>
            <td class="text-right">{{ $pesos($total) }}</td>
        </tr>
    </table>

    @if($esPagada)
        <div class="divider"></div>

        <table class="mb-2">
            @if($pagosPorMetodo[MetodosPago::EFECTIVO] > 0)
                <tr><td class="text-left">Efectivo recibido</td><td class="text-right">{{ $pesos($pagosPorMetodo[MetodosPago::EFECTIVO]) }}</td></tr>
            @endif
            @if($pagosPorMetodo[MetodosPago::TARJETA] > 0)
                <tr><td class="text-left">Tarjeta</td><td class="text-right">{{ $pesos($pagosPorMetodo[MetodosPago::TARJETA]) }}</td></tr>
            @endif
            @if($pagosPorMetodo[MetodosPago::QR] > 0)
                <tr><td class="text-left">QR / Transferencia</td><td class="text-right">{{ $pesos($pagosPorMetodo[MetodosPago::QR]) }}</td></tr>
            @endif
            <tr class="font-bold"><td class="text-left">Total recibido</td><td class="text-right">{{ $pesos(array_sum($pagosPorMetodo)) }}</td></tr>
            <tr class="font-bold"><td class="text-left">Cambio entregado</td><td class="text-right">{{ $pesos($cambio) }}</td></tr>
            @if($pagosPorMetodo[MetodosPago::EFECTIVO] > 0 && $cambio > 0)
                <tr class="small"><td class="text-left">Efectivo neto</td><td class="text-right">{{ $pesos($pagosPorMetodo[MetodosPago::EFECTIVO] - $cambio) }}</td></tr>
            @endif
        </table>
    @endif

    <div class="divider"></div>

    <div class="text-center mt-2">
        <div class="font-bold uppercase mb-1">¡Gracias por su visita!</div>
        <div>Vuelva pronto</div>
    </div>

    <div class="acciones no-print">
        <button type="button" id="btn-imprimir-recibo">{{ $esPagada ? 'Imprimir copia' : 'Imprimir' }}</button>
        <a href="{{ request()->fullUrlWithQuery(['ancho' => 58, 'imprimir' => 0]) }}" class="{{ $ancho === 58 ? '' : 'inactivo' }}">58 mm</a>
        <a href="{{ request()->fullUrlWithQuery(['ancho' => 80, 'imprimir' => 0]) }}" class="{{ $ancho === 80 ? '' : 'inactivo' }}">80 mm</a>
    </div>

    <script>
        // Consultar o imprimir el recibo solo lee la factura: nunca registra otra venta.
        // Si la impresión se cancela o falla, el cobro ya quedó registrado.
        document.getElementById('btn-imprimir-recibo').addEventListener('click', function () {
            try { window.print(); } catch (e) {}
        });
        // Impresión automática solo de cobros confirmados (se desactiva con ?imprimir=0)
        window.addEventListener('load', function () {
            if (!@json($esPagada)) return;
            if (@json(request('imprimir') === '0')) return;
            setTimeout(function () { try { window.print(); } catch (e) {} }, 400);
        });
    </script>
</body>
</html>
