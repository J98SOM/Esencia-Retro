<!DOCTYPE html>
<html class="dark" lang="es">
<head>
    <meta charset="utf-8"/>
    <meta content="width=device-width, initial-scale=1.0" name="viewport"/>
    <title>Checkout - Esencia Retro</title>
    <link rel="icon" type="image/png" href="{{ asset('img/icon.png') }}">
    {{-- Recibos POS: ancho de rollo preferido (58/80 mm) y apertura segura de la ventana --}}
    @vite(['resources/js/pos-printer.js', 'resources/js/cobros-pendientes.js', 'resources/js/dialogo.js'])
    <script src="https://cdn.tailwindcss.com?plugins=forms,container-queries"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet"/>
    <link href="https://fonts.googleapis.com/css2?family=Material+Symbols+Outlined:wght,FILL@100..700,0..1&display=swap" rel="stylesheet"/>
    <script id="tailwind-config">
          tailwind.config = {
            darkMode: "class",
            theme: {
              extend: {
                "colors": {
                    "primary": "#eabc4e",
                    "on-primary": "#3a2b00",
                    "primary-container": "#554100",
                    "on-primary-container": "#ffdea2",
                    "secondary": "#d0c5a0",
                    "on-secondary": "#353020",
                    "secondary-container": "#4c4634",
                    "on-secondary-container": "#ece5c0",
                    "tertiary": "#a1d0ba",
                    "on-tertiary": "#043725",
                    "tertiary-container": "#234e3b",
                    "on-tertiary-container": "#bceccf",
                    "error": "#ffb4ab",
                    "on-error": "#690005",
                    "error-container": "#93000a",
                    "on-error-container": "#ffdad6",
                    "background": "#000000",
                    "on-background": "#e4e2de",
                    "surface": "#000000",
                    "on-surface": "#e4e2de",
                    "surface-variant": "#1c2026",
                    "on-surface-variant": "#c8c6c0",
                    "outline": "#919089",
                    "outline-variant": "#46453f",
                    "surface-container-lowest": "#000000",
                    "surface-container-low": "#0a0a0a",
                    "surface-container": "#111111",
                    "surface-container-high": "#1a1a1a",
                    "surface-container-highest": "#242424",
                    "inverse-surface": "#e4e2de",
                    "inverse-on-surface": "#000000",
                    "inverse-primary": "#735c00"
                },
                "borderRadius": {
                    "DEFAULT": "0.5rem",
                    "lg": "0.75rem",
                    "xl": "1rem",
                    "2xl": "1.5rem",
                    "3xl": "2rem",
                    "full": "9999px"
                },
                "fontFamily": {
                    "headline": ["Inter"],
                    "body": ["Inter"],
                    "label": ["Inter"]
                }
              },
            },
          }
    </script>
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #000000; color: #e4e2de; }
        .glass-card {
            background: #111111;
            border: 1px solid rgba(255, 255, 255, 0.05);
            backdrop-filter: blur(10px);
        }
        .material-symbols-outlined {
            font-variation-settings: 'FILL' 1, 'wght' 400, 'GRAD' 0, 'opsz' 48;
        }
        .primary-gradient {
            background: linear-gradient(135deg, #eabc4e 0%, #8a6c1c 100%);
        }
        .keypad-btn {
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.1);
            transition: all 0.2s;
        }
        .keypad-btn:hover {
            background: rgba(234, 188, 78, 0.1);
            border-color: rgba(234, 188, 78, 0.2);
        }
        .keypad-btn:active {
            transform: scale(0.95);
            background: rgba(234, 188, 78, 0.2);
        }
        .custom-scrollbar::-webkit-scrollbar {
            width: 4px;
        }
        .custom-scrollbar::-webkit-scrollbar-track {
            background: rgba(255, 255, 255, 0.02);
        }
        .custom-scrollbar::-webkit-scrollbar-thumb {
            background: rgba(234, 188, 78, 0.2);
            border-radius: 10px;
        }
        ::-webkit-scrollbar { width: 6px; }
        ::-webkit-scrollbar-track { background: #000000; }
        ::-webkit-scrollbar-thumb { background: #1a1a1a; border-radius: 10px; }
    </style>
</head>
<body class="min-h-screen bg-surface flex flex-col">
    <!-- Header -->
    <header class="p-6 flex items-center justify-between border-b border-white/5 bg-[#050505] sticky top-0 z-50">
        <div class="flex items-center gap-5">
            <a href="{{ route('admin.pedido', ['id' => $mesaId ?? '0']) }}" class="w-11 h-11 rounded-full border border-outline-variant/30 flex items-center justify-center hover:bg-surface-container-high transition-all hover:scale-105 active:scale-95 text-white hover:border-primary/40">
                <span class="material-symbols-outlined text-base">arrow_back</span>
            </a>
            <div class="flex items-center gap-3">
                <img src="{{ asset('img/icon.png') }}" class="w-8 h-8 mix-blend-screen" alt="App Icon">
                <div class="flex flex-col">
                    <span class="text-xs font-black text-primary uppercase tracking-[0.2em] mb-0.5">Esencia Retro • Orden #{{ $factura->numero_orden ?? 'Pendiente' }}</span>
                    <span class="text-sm font-semibold text-white/90">Volver a Pedido</span>
                </div>
            </div>
        </div>
        <div class="flex items-center gap-6">
            <div class="text-right">
                <p class="text-[10px] text-on-surface-variant uppercase font-black tracking-widest mb-0.5">Cajero en Turno</p>
                <p class="text-base font-bold text-white">{{ auth()->user()->name ?? 'Cajero' }}</p>
            </div>
            <div class="flex items-center gap-2">
                <div class="w-11 h-11 rounded-2xl bg-primary/10 border border-primary/20 flex items-center justify-center">
                    <span class="material-symbols-outlined text-primary text-2xl">account_circle</span>
                </div>
                <!-- Logout Button -->
                <a href="{{ route('login') }}" class="w-11 h-11 rounded-2xl bg-error/10 border border-error/20 flex items-center justify-center text-error hover:bg-error hover:text-on-error transition-all group shadow-lg shadow-error/5" title="Cerrar Sesión">
                    <span class="material-symbols-outlined text-xl group-hover:scale-110 transition-transform">logout</span>
                </a>
            </div>
        </div>
    </header>

    <main class="flex-1 max-w-[1200px] mx-auto w-full px-6 py-8 flex flex-col gap-8">
        
        <!-- Payment Section (Top) -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
            <!-- Payment Inputs -->
            <section class="glass-card rounded-2xl p-8 shadow-xl flex flex-col gap-6">
                <div>
                    <h2 class="text-xl font-black text-white mb-1 tracking-tight">Método de Pago</h2>
                    <p class="text-slate-500 text-sm font-medium">Ingresa el monto recibido por cada método</p>
                </div>
                
                <div class="space-y-4">
                    <!-- Efectivo -->
                    <div class="flex items-center gap-4 bg-surface-container-highest/50 p-4 rounded-xl border border-white/5 focus-within:border-primary/50 transition-all">
                        <div class="w-12 h-12 bg-white/20 rounded-xl flex items-center justify-center shadow-inner flex-shrink-0">
                            <span class="material-symbols-outlined text-white text-2xl">payments</span>
                        </div>
                        <div class="flex-1">
                            <label class="text-[10px] font-black text-on-surface-variant uppercase tracking-widest block mb-1">Efectivo</label>
                            <div class="relative flex items-center">
                                <span class="text-white font-bold mr-2">$</span>
                                <input id="input-efectivo" type="text" inputmode="numeric" class="w-full bg-transparent text-xl font-black text-white border-none outline-none focus:ring-0 p-0 payment-input" placeholder="0.00" value="">
                            </div>
                        </div>
                    </div>

                    <!-- Tarjeta -->
                    <div class="flex items-center gap-4 bg-surface-container-highest/50 p-4 rounded-xl border border-white/5 focus-within:border-blue-400/50 transition-all">
                        <div class="w-12 h-12 bg-blue-500/20 rounded-xl flex items-center justify-center shadow-inner flex-shrink-0">
                            <span class="material-symbols-outlined text-blue-400 text-2xl">credit_card</span>
                        </div>
                        <div class="flex-1">
                            <label class="text-[10px] font-black text-on-surface-variant uppercase tracking-widest block mb-1">Tarjeta</label>
                            <div class="relative flex items-center">
                                <span class="text-white font-bold mr-2">$</span>
                                <input id="input-tarjeta" type="text" inputmode="numeric" class="w-full bg-transparent text-xl font-black text-white border-none outline-none focus:ring-0 p-0 payment-input" placeholder="0.00" value="">
                            </div>
                        </div>
                    </div>

                    <!-- QR / Transferencia -->
                    <div class="flex items-center gap-4 bg-surface-container-highest/50 p-4 rounded-xl border border-white/5 focus-within:border-purple-400/50 transition-all">
                        <div class="w-12 h-12 bg-purple-500/20 rounded-xl flex items-center justify-center shadow-inner flex-shrink-0">
                            <span class="material-symbols-outlined text-purple-400 text-2xl">qr_code_scanner</span>
                        </div>
                        <div class="flex-1">
                            <label class="text-[10px] font-black text-on-surface-variant uppercase tracking-widest block mb-1">QR / Transferencia</label>
                            <div class="relative flex items-center">
                                <span class="text-white font-bold mr-2">$</span>
                                <input id="input-qr" type="text" inputmode="numeric" class="w-full bg-transparent text-xl font-black text-white border-none outline-none focus:ring-0 p-0 payment-input" placeholder="0.00" value="">
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Summary -->
            <section class="glass-card rounded-2xl p-8 shadow-xl relative overflow-hidden flex flex-col justify-between">
                <div class="absolute -right-8 -top-8 w-32 h-32 bg-primary/10 blur-3xl rounded-full"></div>
                <div class="relative z-10 space-y-2">
                    <!-- Total -->
                    <div class="flex justify-between items-center pb-4 border-b border-white/10">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-primary/10 border border-primary/20 flex items-center justify-center">
                                <span class="material-symbols-outlined text-primary text-xl">receipt_long</span>
                            </div>
                            <div>
                                <p class="text-[10px] font-black text-on-surface-variant uppercase tracking-widest">Total a Pagar</p>
                                <p class="text-xs text-slate-500">{{ $mesa->nombre ?? ('Mesa ' . $mesaId) }}</p>
                            </div>
                        </div>
                        <span id="total-to-pay-el" class="text-3xl font-black text-white tracking-tighter" data-total="{{ $total }}">${{ number_format($total, 0, ',', '.') }}</span>
                    </div>
                    
                    <!-- Monto Recibido -->
                    <div class="flex justify-between items-center py-4 border-b border-white/10">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-emerald-500/10 border border-emerald-500/20 flex items-center justify-center">
                                <span class="material-symbols-outlined text-emerald-400 text-xl">payments</span>
                            </div>
                            <div>
                                <p class="text-[10px] font-black text-on-surface-variant uppercase tracking-widest">Monto Recibido</p>
                                <p class="text-xs text-slate-500">Total Ingresado</p>
                            </div>
                        </div>
                        <span id="received-amount-el" class="text-3xl font-black text-emerald-400 tracking-tighter">$0</span>
                    </div>

                    <!-- Cambio -->
                    <div class="flex justify-between items-center pt-4">
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-xl bg-primary/10 border border-primary/20 flex items-center justify-center">
                                <span class="material-symbols-outlined text-primary text-xl">currency_exchange</span>
                            </div>
                            <div>
                                <p class="text-[10px] font-black text-primary uppercase tracking-widest">Cambio a Entregar</p>
                                <p class="text-xs text-slate-500">Efectivo</p>
                            </div>
                        </div>
                        <span id="change-amount-el" class="text-4xl font-black text-primary tracking-tighter">$0</span>
                    </div>
                </div>

                <div class="mt-8 pt-4">
                    @if(session('error') || $errors->any())
                        <div class="mb-4 p-4 rounded-xl bg-red-500/10 border border-red-500/30 text-red-300 text-sm font-bold" role="alert">
                            {{ session('error') ?: $errors->first() }}
                        </div>
                    @endif
                    <form id="checkout-form" action="{{ route('admin.checkout.pay', ['id' => $mesaId]) }}" method="POST">
                        @csrf
                        {{-- El cobro identifica la factura y el total que se está viendo; la clave evita cobros duplicados --}}
                        <input type="hidden" name="factura_id" value="{{ $factura->id }}">
                        <input type="hidden" name="total_esperado" value="{{ $totalEsperado }}">
                        <input type="hidden" name="idempotency_key" value="{{ $claveCobro }}">
                        <input type="hidden" name="turno_id" value="{{ $turnoId }}">
                        <input type="hidden" name="huella_pedido" value="{{ $huellaPedido }}">
                        <input type="hidden" name="monto_efectivo" id="hidden-efectivo" value="0">
                        <input type="hidden" name="monto_tarjeta" id="hidden-tarjeta" value="0">
                        <input type="hidden" name="monto_qr" id="hidden-qr" value="0">
                        
                        <button type="submit" class="w-full flex items-center justify-center primary-gradient text-on-primary py-5 rounded-2xl font-black text-lg tracking-[0.2em] shadow-2xl shadow-primary/30 hover:shadow-primary/50 hover:-translate-y-0.5 active:translate-y-0.5 transition-all uppercase">
                            FINALIZAR PAGO
                        </button>
                    </form>
                    <div id="checkout-aviso" class="hidden mt-4 p-4 rounded-xl bg-red-500/10 border border-red-500/30 text-red-300 text-sm font-bold" role="alert" aria-live="assertive"></div>
                    {{-- Se muestra solo cuando el servidor confirmó el cobro --}}
                    <div id="checkout-resultado" class="hidden p-6 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-200 space-y-3" role="status" aria-live="polite">
                        <p class="text-lg font-black text-white" data-campo="titulo">Cobro registrado</p>
                        <div class="text-sm space-y-1">
                            <div>Factura: <span class="font-bold text-white" data-campo="factura"></span></div>
                            <div>Total cobrado: <span class="font-bold text-white" data-campo="total"></span></div>
                            <div>Cambio: <span class="font-bold text-white" data-campo="cambio"></span></div>
                        </div>
                        <p class="text-xs text-emerald-300" data-campo="nota"></p>
                        <div class="flex gap-3 pt-2">
                            <button type="button" data-accion="imprimir" class="flex-1 py-3 rounded-xl bg-primary text-on-primary font-bold text-sm">Imprimir recibo</button>
                            <a href="{{ route('admin.mesas') }}" class="flex-1 py-3 rounded-xl border border-white/10 text-white font-bold text-sm text-center hover:bg-white/5">Volver a mesas</a>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <!-- Order Items Table (Bottom) -->
        <section class="glass-card rounded-2xl p-8 shadow-xl">
            <h2 class="text-xl font-black text-white mb-6 tracking-tight">Productos Asignados a la Mesa</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="border-b border-white/10 text-slate-400 text-xs uppercase tracking-widest">
                            <th class="py-3 font-medium">Producto</th>
                            <th class="py-3 font-medium text-center">Cantidad</th>
                            <th class="py-3 font-medium text-right">Precio Unit.</th>
                            <th class="py-3 font-medium text-right">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody class="text-sm">
                        @foreach($items as $item)
                            @php
                                $prod = $item->producto;
                                $precioTotal = $item->cantidad * $item->precio_unitario;
                            @endphp
                            <tr class="border-b border-white/5 hover:bg-white/5 transition-colors">
                                <td class="py-4 font-bold text-white flex items-center gap-3">
                                    @if($prod && $prod->imagen_url)
                                        <div class="w-10 h-10 rounded-md bg-surface-container-highest overflow-hidden">
                                            <img src="{{ $prod->imagen_url }}" class="w-full h-full object-cover">
                                        </div>
                                    @endif
                                    {{ $prod->nombre ?? $item->descripcion }}
                                </td>
                                <td class="py-4 text-center text-slate-300 font-medium">{{ intval($item->cantidad) }}</td>
                                @php $comercialCobro = \App\Support\Descuentos\PrecioComercial::desdeLinea($item); @endphp
                                <td class="py-4 text-right text-slate-300" data-precio-linea="{{ $item->id }}">
                                    @if($comercialCobro->tienePromocion())
                                        <span class="block text-xs text-slate-500 line-through">{{ \App\Support\Dinero::formato($comercialCobro->originalCentavos) }}</span>
                                        <span class="block text-[10px] text-primary font-black">−{{ \App\Support\Descuentos\PreciosPromocionales::porcentajeCorto($comercialCobro->porcentajeCentesimas) }}% {{ $comercialCobro->promocionNombre }}</span>
                                    @endif
                                    ${{ number_format($item->precio_unitario, 0, ',', '.') }}
                                </td>
                                <td class="py-4 text-right font-bold text-white">${{ number_format($precioTotal, 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        @if(($resumenDescuentos['descuento'] ?? 0) > 0)
                            <tr class="text-sm" data-resumen="bruto">
                                <td colspan="3" class="py-2 text-right text-slate-400 font-medium">Subtotal antes de descuentos</td>
                                <td class="py-2 text-right text-slate-300">{{ \App\Support\Dinero::formato($resumenDescuentos['bruto']) }}</td>
                            </tr>
                            <tr class="text-sm" data-resumen="descuento">
                                <td colspan="3" class="py-2 text-right text-primary font-medium">Total ahorrado</td>
                                <td class="py-2 text-right text-primary font-bold">−{{ \App\Support\Dinero::formato($resumenDescuentos['descuento']) }}</td>
                            </tr>
                        @endif
                        <tr class="text-sm">
                            <td colspan="3" class="py-4 text-right text-slate-400 font-medium">Subtotal</td>
                            <td class="py-4 text-right font-bold text-white">${{ number_format($subtotal, 0, ',', '.') }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    </main>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const total = parseFloat(document.getElementById('total-to-pay-el').dataset.total);
            const inputEfectivo = document.getElementById('input-efectivo');
            const inputTarjeta = document.getElementById('input-tarjeta');
            const inputQr = document.getElementById('input-qr');
            
            const hiddenEfectivo = document.getElementById('hidden-efectivo');
            const hiddenTarjeta = document.getElementById('hidden-tarjeta');
            const hiddenQr = document.getElementById('hidden-qr');

            const receivedEl = document.getElementById('received-amount-el');
            const changeEl = document.getElementById('change-amount-el');

            function parseAmount(val) {
                if (!val) return 0;
                // Para evitar que "300.000" se convierta en 300, quitamos los puntos y comas.
                // En Colombia no se usan decimales en la caja, así que "300.000" es "300000".
                let clean = String(val).replace(/[.,]/g, '');
                return parseFloat(clean) || 0;
            }

            function updateChange() {
                const valEfectivo = parseAmount(inputEfectivo.value);
                const valTarjeta = parseAmount(inputTarjeta.value);
                const valQr = parseAmount(inputQr.value);
                
                const received = valEfectivo + valTarjeta + valQr;
                receivedEl.textContent = '$' + new Intl.NumberFormat('es-CO').format(received);
                
                // El cambio solo sale del efectivo (misma regla que valida el servidor)
                const change = Math.max(0, received - total);
                changeEl.textContent = '$' + new Intl.NumberFormat('es-CO').format(change);
                
                // Update hidden inputs
                hiddenEfectivo.value = valEfectivo;
                hiddenTarjeta.value = valTarjeta;
                hiddenQr.value = valQr;
            }

            function formatNumberInput(e) {
                let raw = String(e.target.value).replace(/[^\d]/g, '');
                if (raw === '') {
                    e.target.value = '';
                    return;
                }
                e.target.value = new Intl.NumberFormat('es-CO').format(parseInt(raw, 10));
            }

            [inputEfectivo, inputTarjeta, inputQr].forEach(input => {
                input.addEventListener('input', (e) => {
                    formatNumberInput(e);
                    updateChange();
                });
            });

            /*
             * Cobro: (a) se envía al servidor, (b) se espera su confirmación, (c) se toma
             * el ID de la factura confirmada y (d) el recibo se abre desde la ruta de
             * recibos POS con los datos guardados. Nunca se imprime un cobro rechazado.
             * Si la impresión falla, se bloquea la ventana emergente o se cancela, el
             * cobro ya quedó registrado: se puede reimprimir sin volver a cobrar.
             * Ante un corte de conexión se reintenta con la MISMA clave de idempotencia:
             * el servidor devuelve el cobro original en lugar de duplicarlo.
             */
            const checkoutForm = document.getElementById('checkout-form');
            const avisoCobro = document.getElementById('checkout-aviso');
            const panelResultado = document.getElementById('checkout-resultado');
            const urlRecibo = @json(route('admin.pos.receipt', ['id' => '__FACTURA__']));
            const formatoPesos = (v) => '$' + new Intl.NumberFormat('es-CO').format(Math.round(Number(v) || 0));

            function mostrarAviso(texto) {
                if (!avisoCobro) { window.EsenciaDialogo?.avisar({ tipo: 'error', titulo: 'Cobro', mensaje: texto }); return; }
                avisoCobro.textContent = texto;
                avisoCobro.classList.remove('hidden');
            }

            function abrirRecibo(facturaId, ventanaPrevia) {
                const url = window.PosPrinter
                    ? window.PosPrinter.urlRecibo(urlRecibo, facturaId)
                    : urlRecibo.replace('__FACTURA__', encodeURIComponent(facturaId));
                try {
                    if (ventanaPrevia && !ventanaPrevia.closed) {
                        ventanaPrevia.location.href = url;
                        return true;
                    }
                    return !!window.open(url, '_blank', 'width=400,height=600');
                } catch (e) {
                    return false;
                }
            }

            function mostrarCobroConfirmado(datos, quiereImprimir, reciboAbierto) {
                checkoutForm.classList.add('hidden');
                if (avisoCobro) avisoCobro.classList.add('hidden');
                if (!panelResultado) return;
                panelResultado.querySelector('[data-campo="titulo"]').textContent = datos.repetida
                    ? 'Este cobro ya estaba registrado (no se cobró dos veces)'
                    : 'Cobro registrado';
                panelResultado.querySelector('[data-campo="factura"]').textContent = '#' + datos.factura_id;
                panelResultado.querySelector('[data-campo="total"]').textContent = formatoPesos(datos.total);
                panelResultado.querySelector('[data-campo="cambio"]').textContent = formatoPesos(datos.cambio);
                const nota = panelResultado.querySelector('[data-campo="nota"]');
                nota.textContent = quiereImprimir && !reciboAbierto
                    ? 'El navegador bloqueó la ventana del recibo. El cobro ya está registrado: usa "Imprimir recibo".'
                    : 'Puedes imprimir o reimprimir el recibo cuantas veces necesites.';
                panelResultado.querySelector('[data-accion="imprimir"]').onclick = () => {
                    if (!abrirRecibo(datos.factura_id, null)) {
                        nota.textContent = 'Permite las ventanas emergentes de este sitio para imprimir el recibo.';
                    }
                };
                panelResultado.classList.remove('hidden');
            }

            /*
             * Cobro con resultado desconocido (sin respuesta del servidor): se guarda con su
             * clave y TODOS sus datos, asociado al usuario de la sesión y a esta factura
             * (resources/js/cobros-pendientes.js). Mientras no se conozca el resultado, los
             * montos quedan bloqueados y el reintento (incluso tras recargar o volver a
             * iniciar sesión) reenvía la MISMA clave y los MISMOS datos: si ya se había
             * registrado, no se duplica. Otro usuario en este navegador no lo ve ni lo
             * reenvía.
             */
            const CP = window.CobrosPendientes || null;
            const usuarioId = @json(auth()->id());
            const mesaNombre = @json($mesa->nombre);
            const campoClave = checkoutForm ? checkoutForm.querySelector('input[name="idempotency_key"]') : null;
            const campoFactura = checkoutForm ? checkoutForm.querySelector('input[name="factura_id"]') : null;
            const facturaId = campoFactura ? campoFactura.value : '';
            // Clave propia de esta pantalla (se repone si se descarta un cobro pendiente)
            const claveOriginal = campoClave ? campoClave.value : '';
            const tokenCsrf = () => (checkoutForm && checkoutForm.querySelector('input[name="_token"]')?.value)
                || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const fmt = (v) => v ? new Intl.NumberFormat('es-CO').format(v) : '';
            let pendiente = null;

            function bloquearMontos() {
                [inputEfectivo, inputTarjeta, inputQr].forEach(i => { i.readOnly = true; });
            }
            function olvidarPendiente() {
                if (CP) CP.olvidarCobroPendiente(usuarioId, facturaId);
                pendiente = null;
                if (campoClave) campoClave.value = claveOriginal;
                [inputEfectivo, inputTarjeta, inputQr].forEach(i => { i.readOnly = false; });
            }

            if (CP && CP.descartarCobrosAntiguos() > 0) {
                mostrarAviso('Se descartó, sin reenviarlo, un cobro sin confirmar guardado por una versión anterior de esta pantalla. Antes de cobrar, comprueba en Caja que esta mesa no figure ya como cobrada.');
            }
            pendiente = (CP && checkoutForm) ? CP.leerCobroPendiente(usuarioId, facturaId) : null;
            if (pendiente) {
                campoClave.value = pendiente.campos.idempotency_key;
                inputEfectivo.value = fmt(pendiente.montos?.efectivo);
                inputTarjeta.value = fmt(pendiente.montos?.tarjeta);
                inputQr.value = fmt(pendiente.montos?.qr);
                updateChange();
                bloquearMontos();
                mostrarAviso('Tienes un cobro de este pedido cuyo resultado no se pudo confirmar. Pulsa "Finalizar pago" para verificarlo con los mismos montos: si ya se registró, no se cobrará dos veces.');
            }

            if (checkoutForm) {
                checkoutForm.addEventListener('submit', async function(e) {
                    e.preventDefault();
                    if (!CP) {
                        mostrarAviso('No se cargó el módulo de cobro. Recarga la página antes de cobrar.');
                        return;
                    }

                    if (!pendiente) {
                        const valEfectivo = parseAmount(inputEfectivo.value);
                        const valTarjeta = parseAmount(inputTarjeta.value);
                        const valQr = parseAmount(inputQr.value);
                        const received = valEfectivo + valTarjeta + valQr;

                        if (received < total) {
                            mostrarAviso('El monto recibido es menor al total a pagar.');
                            return;
                        }
                        if (valTarjeta + valQr > total) {
                            mostrarAviso('Tarjeta y QR no pueden superar el total: el cambio solo se entrega en efectivo.');
                            return;
                        }
                    }
                    // Evita un segundo envío por doble clic (el servidor además es idempotente)
                    if (checkoutForm.dataset.enviando === '1') {
                        return;
                    }
                    checkoutForm.dataset.enviando = '1';
                    const botonPagar = checkoutForm.querySelector('button[type="submit"]');
                    if (botonPagar) botonPagar.disabled = true;
                    if (avisoCobro) avisoCobro.classList.add('hidden');

                    // La ventana se abre dentro del clic (evita el bloqueo de ventanas
                    // emergentes) pero solo muestra el recibo si el servidor confirma el cobro.
                    // "Imprimir" es un clic propio: la ventana se abre dentro de esa activación del usuario.
                    const quiereImprimir = !window.EsenciaDialogo ? false : await window.EsenciaDialogo.confirmar({
                        tipo: 'info',
                        titulo: 'Recibo',
                        mensaje: '¿Desea imprimir el recibo cuando el cobro quede confirmado?',
                        confirmar: 'Imprimir',
                        cancelar: 'No imprimir',
                    });
                    let ventanaRecibo = null;
                    if (quiereImprimir) {
                        try {
                            ventanaRecibo = window.open('', '_blank', 'width=400,height=600');
                            if (ventanaRecibo) {
                                ventanaRecibo.document.write('<p style="font-family:monospace;padding:16px">Confirmando el cobro con el servidor...</p>');
                            }
                        } catch (err) {
                            ventanaRecibo = null;
                        }
                    }
                    const cerrarVentana = () => { try { if (ventanaRecibo && !ventanaRecibo.closed) ventanaRecibo.close(); } catch (err) {} };
                    const reactivar = () => {
                        checkoutForm.dataset.enviando = '0';
                        if (botonPagar) botonPagar.disabled = false;
                    };

                    // El cobro se guarda ANTES de enviarlo (sin el token CSRF)
                    if (!pendiente) {
                        updateChange();
                        const campos = Object.fromEntries(new FormData(checkoutForm).entries());
                        pendiente = CP.guardarCobroPendiente(usuarioId, {
                            url: checkoutForm.action,
                            mesa: @json((int) $mesaId),
                            mesaNombre,
                            campos,
                            montos: { efectivo: parseAmount(inputEfectivo.value), tarjeta: parseAmount(inputTarjeta.value), qr: parseAmount(inputQr.value) },
                        });
                        if (!pendiente) {
                            cerrarVentana();
                            reactivar();
                            mostrarAviso('El navegador no permite guardar el cobro antes de enviarlo (almacenamiento local deshabilitado). No se envió nada: habilítalo o usa otro navegador.');
                            return;
                        }
                    }
                    bloquearMontos();
                    showLoader('Procesando pago...');
                    // Se reenvían EXACTAMENTE los datos guardados (misma clave), con el CSRF actual
                    const cuerpo = new FormData();
                    cuerpo.append('_token', tokenCsrf());
                    Object.entries(pendiente.campos).forEach(([k, v]) => cuerpo.append(k, v));
                    let respuesta = null;
                    let lectura = { datos: {}, jsonValido: false };
                    try {
                        respuesta = await fetch(checkoutForm.action, {
                            method: 'POST',
                            body: cuerpo,
                            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                            credentials: 'same-origin',
                        });
                        lectura = await CP.leerRespuesta(respuesta);
                    } catch (err) {
                        respuesta = null;
                    }
                    hideLoader();
                    const datos = lectura.datos;
                    // Solo una confirmación fiable (o un rechazo JSON explícito) resuelve el cobro;
                    // ver clasificarRespuesta en resources/js/cobros-pendientes.js
                    const resultado = CP.clasificarRespuesta(respuesta, datos, lectura.jsonValido);

                    if (resultado.estado === 'confirmado' && respuesta.ok && datos && datos.success && datos.factura_id) {
                        const abierto = quiereImprimir ? abrirRecibo(datos.factura_id, ventanaRecibo) : false;
                        olvidarPendiente();
                        mostrarCobroConfirmado(datos, quiereImprimir, abierto);
                        return;
                    }

                    cerrarVentana();
                    const estado = respuesta ? respuesta.status : 0;
                    // Sin confirmación fiable (red, 5xx, saturación, sesión, 403, redirección a una
                    // pantalla HTML, 200 sin datos de confirmación, JSON inválido): no prueba que el
                    // cobro no se registró; se conservan clave y datos.
                    if (resultado.estado !== 'rechazado') {
                        reactivar();
                        if (resultado.motivo === 'conexion') {
                            mostrarAviso('No se pudo confirmar el cobro por un problema de conexión. Los montos quedan bloqueados: vuelve a pulsar "Finalizar pago" para verificarlo. Si ya se había registrado, no se cobrará dos veces. Si el pedido deja de aparecer, verifícalo desde Caja.');
                        } else {
                            mostrarAviso(CP.mensajeDesconocido(resultado, 'el cobro', datos) + ' Vuelve a pulsar "Finalizar pago" para verificarlo con los mismos montos; si el pedido deja de aparecer, verifícalo desde Caja.');
                        }
                        return;
                    }

                    // Cobro rechazado: el servidor confirma que NO se registró; no se imprime nada
                    olvidarPendiente();
                    reactivar();
                    mostrarAviso(CP.mensajeDeRespuesta(datos, 'El cobro no se registró (error ' + estado + '). Revisa los datos e inténtalo de nuevo.'));
                });
            }
        });

        function hideLoader() {
            const loader = document.getElementById('global-loader');
            if (loader) {
                loader.classList.add('opacity-0', 'pointer-events-none');
                loader.classList.remove('opacity-100');
            }
        }

        // Global Loading Screen Functions for Checkout
        function showLoader(text = 'Procesando...') {
            const loader = document.getElementById('global-loader');
            const loaderText = document.getElementById('global-loader-text');
            if (loader) {
                if (loaderText) loaderText.textContent = text;
                loader.classList.remove('opacity-0', 'pointer-events-none');
                loader.classList.add('opacity-100');
            }
        }
    </script>

    <!-- Global Loading Screen Overlay -->
    <div id="global-loader" class="fixed inset-0 z-[99999] flex flex-col items-center justify-center bg-black/80 backdrop-blur-md opacity-0 pointer-events-none transition-all duration-300">
        <div class="flex flex-col items-center gap-6 p-8 rounded-3xl bg-[#0f0f0f]/95 border border-white/10 shadow-2xl relative overflow-hidden group max-w-xs w-full text-center">
            <!-- Background glow -->
            <div class="absolute -inset-10 bg-primary/5 rounded-full blur-2xl group-hover:bg-primary/10 transition-all duration-500"></div>
            
            <div class="relative">
                <!-- Dual spin rings -->
                <div class="w-16 h-16 border-4 border-primary/20 border-t-primary rounded-full animate-spin"></div>
                <div class="absolute inset-1 w-14 h-14 border-4 border-transparent border-t-[#8a6c1c] rounded-full animate-spin [animation-duration:0.8s] [animation-direction:reverse]"></div>
                <!-- Brand logo center or small dot -->
                <div class="absolute inset-0 m-auto w-3 h-3 bg-primary rounded-full animate-ping"></div>
            </div>
            
            <div class="space-y-1 relative z-10">
                <p id="global-loader-text" class="text-base font-black text-white tracking-tight">Procesando...</p>
                <p class="text-[10px] uppercase font-bold text-primary tracking-widest opacity-80">Esencia Retro</p>
            </div>
        </div>
    </div>

    <!-- Decorative Background Elements -->
    <div class="fixed top-[-10%] right-[-10%] w-[800px] h-[800px] bg-primary/5 rounded-full blur-[150px] -z-10"></div>
    <div class="fixed bottom-[-10%] left-[-10%] w-[700px] h-[700px] bg-primary/3 rounded-full blur-[150px] -z-10"></div>
</body>
</html>
