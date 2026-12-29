@extends('layouts.admin')

@section('title', 'Esencia Retro - Caja')

@push('styles')
    @vite('resources/css/alquiler.css')
    <style>
        /* Reglas de una sola clase: capa "components", por debajo de las utilidades de Tailwind
           (que las sobrescriben, como cuando Tailwind venía del CDN). */
        @layer components {
            .caja-top { display:flex; gap:1rem; align-items:center; justify-content:space-between; }
            .caja-logo { display:flex; gap:1rem; align-items:center; }
            .caja-summary { display:flex; gap:1rem; align-items:center; }
            .summary-box { background:rgba(255,255,255,0.03); padding:1rem; border-radius:.75rem; min-width:160px; }
            .payments { display:flex; gap:.75rem; flex-direction:column;  }
            .remove-row { background: transparent; color: #fff; border: 1px solid rgba(255,255,255,0.08); padding: .2rem .5rem; border-radius: .375rem; font-size: .9rem; }
            .payment-method, .payment-amount { color: #ffffff !important; }
            .payments-legend { color: #ffffff; font-size: 0.85rem; margin-bottom: .25rem; opacity: .9; }
            .caja-dd { position: absolute; background: #0b1220; border: 1px solid rgba(255,255,255,0.06); color: #fff; z-index: 1200; max-height: 220px; overflow-y: auto; border-radius: .375rem; box-shadow: 0 6px 18px rgba(0,0,0,0.6); }
            .caja-table-wrap { max-height: calc(100vh - 360px); overflow-y: auto; }
            .caja-btn { color:#fff; background: rgba(255,255,255,0.04); border: 1px solid rgba(255,255,255,0.10); padding: .35rem .6rem; border-radius: .5rem; font-weight: 700; line-height: 1; }
            .caja-resultados { position:absolute; left:0; right:0; top:100%; margin-top:.25rem; background:#0b1220; border:1px solid rgba(255,255,255,0.10); border-radius:.75rem; max-height: 320px; overflow-y:auto; z-index: 40; box-shadow: 0 12px 30px rgba(0,0,0,.6); }
        }
        .payments input { width:180px; }
        /* Table inputs: high-contrast for dark background */
        table.caja-table { width:100%; border-collapse: separate; border-spacing: 0; }
        table.caja-table thead th { background: rgba(255,255,255,0.04) !important; color: #ffffff !important; padding: .75rem; text-align: left; border-bottom: 1px solid rgba(255,255,255,0.06); }
        table.caja-table thead th:first-child { padding-left: .75rem; }
        table.caja-table tbody tr { background: rgba(255,255,255,0.01); border-bottom: 1px solid rgba(255,255,255,0.03); }
        table.caja-table tbody tr:nth-child(odd) { background: rgba(255,255,255,0.015); }
        table.caja-table tbody tr:hover { background: rgba(255,255,255,0.03); }
        table.caja-table th, table.caja-table td { color: #ffffff !important; }

        table.caja-table input, table.caja-table select {
            color: #ffffff !important;
            background: rgba(255,255,255,0.03) !important;
            border: 1px solid rgba(255,255,255,0.08) !important;
            padding: .45rem .5rem !important;
            border-radius: .375rem !important;
            box-shadow: inset 0 1px 0 rgba(255,255,255,0.01);
        }
        table.caja-table input::placeholder { color: rgba(255,255,255,0.55) !important; }
        table.caja-table input[type="number"] { text-align: right; }
        table.caja-table .caja-sub { color: #ffffff !important; font-weight: 700; }

        /* Make remove button visible and consistent */
        .remove-row.hidden { display: none !important; }
        /* Ensure payment controls are readable on dark background */
        .payment-method option { color: #000000; }
        .payment-amount::placeholder { color: rgba(255,255,255,0.6); }
        /* Small legend for available payment methods */
        table.caja-table td, table.caja-table th { padding:.5rem; }
        /* Autocomplete dropdown */
        .caja-dd .item { padding: .45rem .6rem; cursor: pointer; border-bottom: 1px solid rgba(255,255,255,0.02); }
        .caja-table thead th { position: sticky; top: 0; z-index: 5; }
        /* Venta directa */
        .caja-btn:hover { background: rgba(255,255,255,0.08); }
        .caja-btn:disabled { opacity: .5; cursor: not-allowed; }
        .caja-resultados .caja-resultado + .caja-resultado { border-top: 1px solid rgba(255,255,255,0.04); }
        #caja-aviso[data-tipo="info"] { background: rgba(56,189,248,.08); border-color: rgba(56,189,248,.3); color: #bae6fd; }
        .caja-pago input { width: 100%; text-align: right; font-weight: 800; font-size: 1.05rem; }
        table.caja-table .caja-componentes td { background: rgba(251,191,36,0.03); }
        table.caja-table select option { color: #000; }
        @media (max-width: 640px) {
            table.caja-table td, table.caja-table th { padding: .35rem; font-size: .8rem; }
            .caja-table-wrap { max-height: none; }
        }
    </style>
@endpush


@section('content')
<div class="p-6 lg:p-8 flex-1">
    
    @if(!$activeCaja)
        <!-- APERTURA DE CAJA (Bloqueante si no hay caja abierta) -->
        <div class="max-w-lg mx-auto my-12 bg-surface-container-low border border-white/5 rounded-3xl p-8 shadow-2xl relative overflow-hidden">
            <div class="absolute -right-10 -top-10 w-40 h-40 bg-primary/5 rounded-full blur-3xl"></div>
            
            <div class="text-center mb-8">
                <div class="w-16 h-16 bg-primary/10 text-primary rounded-2xl flex items-center justify-center mx-auto mb-4 border border-primary/20 shadow-lg shadow-primary/5">
                    <span class="material-symbols-outlined text-3xl">point_of_sale</span>
                </div>
                @can('caja.abrir_cerrar')
                <h3 class="text-2xl font-black text-white">Apertura de Caja</h3>
                <p class="text-sm text-slate-400 mt-2">Registra el monto inicial en caja y asigna el trabajador responsable</p>
                @else
                <h3 class="text-2xl font-black text-white">Caja Cerrada</h3>
                <p class="text-sm text-slate-400 mt-2">Solo el administrador puede abrir la caja e iniciar el turno.</p>
                @endcan
            </div>

            @if(session('error'))
                <div class="mb-5 p-4 rounded-xl bg-error/10 border border-error/20 text-error text-sm font-semibold flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">error</span>
                    {{ session('error') }}
                </div>
            @endif

            @can('caja.abrir_cerrar')
            <form action="{{ route('admin.caja.apertura') }}" method="POST" class="space-y-6">
                @csrf
                <div>
                    <label class="block text-xs uppercase tracking-widest font-bold text-slate-400 mb-2">Trabajador Responsable</label>
                    <input type="text" name="trabajador" required placeholder="Escribe el nombre del trabajador..." class="w-full bg-surface-container-highest border border-white/10 rounded-xl px-4 py-3 text-white focus:outline-none focus:border-primary transition-all text-sm">
                </div>

                <div>
                    <label class="block text-xs uppercase tracking-widest font-bold text-slate-400 mb-2">Monto Inicial en Efectivo ($)</label>
                    <input type="number" name="monto_inicial" min="0" step="0.01" required placeholder="0.00" class="w-full bg-surface-container-highest border border-white/10 rounded-xl px-4 py-3 text-white focus:outline-none focus:border-primary transition-all font-bold text-lg">
                </div>

                <div>
                    <label class="block text-xs uppercase tracking-widest font-bold text-slate-400 mb-2">Notas / Observaciones (Opcional)</label>
                    <textarea name="notas" placeholder="Escribe observaciones iniciales si las hay..." class="w-full bg-surface-container-highest border border-white/10 rounded-xl px-4 py-3 text-white focus:outline-none focus:border-primary transition-all text-sm h-24 resize-none"></textarea>
                </div>

                <button type="submit" class="w-full py-4 rounded-xl bg-gradient-to-br from-primary to-primary-container text-on-primary-container font-black shadow-lg shadow-primary/10 hover:scale-[0.98] transition-all flex items-center justify-center gap-2 text-sm uppercase tracking-wider">
                    <span class="material-symbols-outlined text-lg">lock_open</span>
                    Abrir Caja e Iniciar Turno
                </button>
            </form>
            @endcan
        </div>
    @else
        <!-- CAJA POS (con caja abierta): venta directa, cobro de pedidos de mesa y, para administración, arqueo -->
        <header class="mb-6 no-print flex flex-col md:flex-row md:items-center md:justify-between gap-4">
            <div>
                <h2 class="text-2xl font-extrabold text-white">Caja POS</h2>
                <div class="flex items-center gap-2 mt-2">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                    <p class="text-xs text-slate-400">
                        Turno #{{ $activeCaja->id }} asignado a: <strong class="text-white">{{ $activeCaja->trabajador }}</strong> |
                        @can('ventas.consultar')
                        Monto inicial: <strong class="text-primary">${{ number_format($activeCaja->monto_inicial, 2) }}</strong> |
                        @endcan
                        Apertura: <span class="text-slate-300">{{ $activeCaja->fecha_apertura->format('d/m/Y H:i') }}</span>
                    </p>
                </div>
            </div>
            <nav class="flex flex-wrap gap-2" aria-label="Acciones de caja">
                <a href="#venta-directa" data-enfocar-busqueda class="px-4 py-2.5 rounded-xl bg-primary/10 border border-primary/20 text-primary hover:bg-primary hover:text-on-primary transition-all flex items-center gap-2 text-sm font-bold">
                    <span class="material-symbols-outlined text-sm">add_shopping_cart</span> Nueva venta
                </a>
                <a href="#por-cobrar" class="px-4 py-2.5 rounded-xl bg-surface-container-highest border border-white/10 text-white hover:bg-white/10 transition-all flex items-center gap-2 text-sm font-bold">
                    <span class="material-symbols-outlined text-sm">table_restaurant</span> Cobrar mesas
                    <span class="px-2 py-0.5 rounded-full bg-white/10 text-xs">{{ $pedidosPorCobrar->count() }}</span>
                </a>
                @can('ventas.consultar')
                <a href="#arqueo" class="px-4 py-2.5 rounded-xl bg-surface-container-highest border border-white/10 text-white hover:bg-white/10 transition-all flex items-center gap-2 text-sm font-bold">
                    <span class="material-symbols-outlined text-sm">summarize</span> Arqueo
                </a>
                @endcan
                @can('caja.abrir_cerrar')
                <button onclick="openModal('modal-cierre-caja')" class="px-4 py-2.5 rounded-xl bg-error/10 border border-error/20 text-error hover:bg-error hover:text-white transition-all flex items-center gap-2 text-sm font-bold shadow-lg shadow-error/5">
                    <span class="material-symbols-outlined text-sm">lock</span>
                    Cerrar Turno / Caja
                </button>
                @endcan
            </nav>
        </header>

        @if(session('success'))
            <div class="mb-5 p-4 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-emerald-400 text-sm font-semibold flex items-center gap-2">
                <span class="material-symbols-outlined text-base">check_circle</span>
                {{ session('success') }}
            </div>
        @endif
        @if(session('error'))
            <div class="mb-5 p-4 rounded-xl bg-error/10 border border-error/20 text-error text-sm font-semibold flex items-center gap-2">
                <span class="material-symbols-outlined text-base">error</span>
                {{ session('error') }}
            </div>
        @endif

        <!-- VENTA DIRECTA (sin pedido de mesa) -->
        <section id="venta-directa" class="bg-surface-container-low border border-white/5 rounded-2xl shadow-2xl p-4 sm:p-6 mb-8 scroll-mt-24" aria-labelledby="titulo-venta">
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-4">
                <div class="flex items-center gap-3">
                    <img src="{{ asset('img/optimizadas/logo-612.webp') }}" alt="Esencia Retro" class="w-12 h-12 object-contain">
                    <div>
                        <h3 id="titulo-venta" class="text-white font-black text-lg">Nueva venta</h3>
                        <p class="text-on-surface-variant text-xs">Venta directa sin abrir pedido en una mesa. Precios autorizados del catálogo; el servidor los confirma al cobrar.</p>
                    </div>
                </div>
                <div id="caja-ultima" class="hidden flex items-center gap-2 text-xs text-slate-300">
                    <span id="caja-ultima-texto"></span>
                    <button type="button" id="btn-reimprimir-ultima" class="caja-btn text-xs">Reimprimir</button>
                </div>
            </div>

            <div id="caja-pendiente" class="hidden mb-4 p-4 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-200 text-sm font-semibold" role="alert" aria-live="assertive">
                <p id="caja-pendiente-texto"></p>
                <button type="button" id="btn-verificar-pendiente" class="mt-3 px-4 py-2 rounded-lg bg-amber-500 text-black font-black text-sm">Verificar venta</button>
            </div>

            {{-- Cobros de mesa del usuario de esta sesión cuyo resultado no se confirmó --}}
            <div id="caja-cobros-mesa" class="hidden mb-4 p-4 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-200 text-sm font-semibold" role="alert" aria-live="polite">
                <p class="font-black mb-2">Cobros de mesa sin confirmar</p>
                <p class="text-xs mb-3">Verifícalos antes de volver a cobrar esas mesas: se reenvían con los mismos datos y, si ya se registraron, no se cobran dos veces.</p>
                <ul id="caja-cobros-mesa-lista" class="space-y-2"></ul>
            </div>

            <div id="caja-aviso" class="hidden mb-4 p-4 rounded-xl bg-error/10 border border-error/30 text-red-300 text-sm font-semibold" role="alert" aria-live="assertive"></div>

            <!-- Resultado confirmado por el servidor -->
            <div id="caja-resultado" class="hidden p-6 rounded-2xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-100 space-y-4" role="status" aria-live="polite">
                <h4 class="text-lg font-black text-emerald-300" data-campo="titulo">Venta registrada</h4>
                <dl class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-sm">
                    <div><dt class="text-xs text-emerald-200/70">Orden</dt><dd class="font-black text-white text-lg" data-campo="orden"></dd></div>
                    <div><dt class="text-xs text-emerald-200/70">Total</dt><dd class="font-black text-white text-lg" data-campo="total"></dd></div>
                    <div><dt class="text-xs text-emerald-200/70">Recibido</dt><dd class="font-black text-white text-lg" data-campo="recibido"></dd></div>
                    <div><dt class="text-xs text-emerald-200/70">Cambio a entregar</dt><dd class="font-black text-white text-lg" data-campo="cambio"></dd></div>
                </dl>
                <p class="text-xs text-emerald-200/80" data-campo="nota"></p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" id="btn-imprimir" class="px-4 py-2.5 rounded-xl bg-primary text-on-primary font-black text-sm flex items-center gap-2"><span class="material-symbols-outlined text-sm">print</span> Imprimir recibo</button>
                    <button type="button" id="btn-consultar" class="px-4 py-2.5 rounded-xl bg-surface-container-highest border border-white/10 text-white font-bold text-sm flex items-center gap-2"><span class="material-symbols-outlined text-sm">receipt_long</span> Consultar recibo</button>
                    <button type="button" id="btn-nueva-venta" class="px-4 py-2.5 rounded-xl bg-emerald-500 text-black font-black text-sm flex items-center gap-2"><span class="material-symbols-outlined text-sm">add</span> Iniciar otra venta</button>
                </div>
            </div>

            <div id="caja-formulario" class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                <div class="lg:col-span-2 space-y-3">
                    <div id="caja-mesa" class="hidden flex items-center gap-2 text-sm text-white bg-white/5 border border-white/10 rounded-xl px-3 py-2">
                        <span class="material-symbols-outlined text-sm text-primary">table_restaurant</span>
                        Venta para la mesa <strong id="caja-mesa-nombre"></strong>
                        <button type="button" id="btn-quitar-mesa" class="caja-btn text-xs ml-auto">Vender sin mesa</button>
                    </div>
                    <div class="relative">
                        <label for="caja-buscar" class="sr-only">Buscar productos</label>
                        <span class="material-symbols-outlined absolute left-3 top-1/2 -translate-y-1/2 text-slate-400 pointer-events-none">search</span>
                        <input id="caja-buscar" type="search" autocomplete="off" placeholder="Buscar productos por nombre o código y presionar Enter…"
                               class="w-full bg-surface-container-highest border border-white/10 rounded-xl pl-10 pr-4 py-3 text-white focus:outline-none focus:border-primary text-sm">
                        <div id="caja-resultados" class="caja-resultados hidden" role="listbox" aria-label="Productos encontrados"></div>
                    </div>
                    <div class="overflow-x-auto caja-table-wrap">
                        <table class="w-full text-sm caja-table">
                            <thead>
                                <tr>
                                    <th>Producto</th>
                                    <th>Cantidad</th>
                                    <th class="text-right">Precio</th>
                                    <th class="text-right">Subtotal</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody id="caja-body"></tbody>
                        </table>
                        <p id="caja-vacio" class="p-6 text-center text-slate-500 italic text-sm">Busca un producto para agregarlo a la venta.</p>
                    </div>
                </div>

                <aside class="space-y-3" aria-label="Pago">
                    <div class="grid grid-cols-2 gap-2">
                        <div class="summary-box col-span-2"><div class="text-on-surface-variant text-xs">Total de la venta</div><div id="caja-total" class="text-white text-3xl font-black">$0</div></div>
                        <div class="summary-box"><div class="text-on-surface-variant text-xs">Total recibido</div><div id="caja-recibido" class="text-white text-lg font-black">$0</div></div>
                        <div class="summary-box" data-resumen><div class="text-on-surface-variant text-xs">Falta</div><div id="caja-falta" class="text-lg font-black">$0</div></div>
                        <div class="summary-box"><div class="text-on-surface-variant text-xs">Cambio a entregar</div><div id="caja-cambio" class="text-primary text-lg font-black">$0</div></div>
                        <div class="summary-box"><div class="text-on-surface-variant text-xs">Efectivo neto</div><div id="caja-neto" class="text-white text-lg font-black">$0</div></div>
                    </div>

                    <div class="space-y-2 caja-pago">
                        <div class="payments-legend">Métodos de pago (pago mixto permitido)</div>
                        @foreach(['efectivo' => 'Efectivo recibido', 'tarjeta' => 'Tarjeta', 'qr' => 'QR / Transferencia'] as $metodo => $etiqueta)
                            <div class="flex items-center gap-2">
                                <label for="p-{{ $metodo }}" class="text-on-surface-variant text-sm w-36 shrink-0">{{ $etiqueta }}</label>
                                <input id="p-{{ $metodo }}" type="text" inputmode="decimal" autocomplete="off" placeholder="0" class="px-3 py-2 rounded-lg bg-surface-container-highest border border-white/10 text-white focus:outline-none focus:border-primary">
                                <button type="button" data-exacto="{{ $metodo }}" class="caja-btn text-xs whitespace-nowrap" title="Pago exacto por {{ strtolower($etiqueta) }}">Exacto</button>
                            </div>
                        @endforeach
                        <p class="text-[11px] text-slate-500">El cambio solo se entrega en efectivo: tarjeta y QR no pueden superar el total.</p>
                    </div>

                    <div class="flex flex-wrap items-center gap-3 text-xs text-slate-300">
                        <label class="flex items-center gap-2"><input type="checkbox" id="chk-abrir-recibo" checked> Abrir recibo al confirmar</label>
                        <label class="flex items-center gap-2">Rollo
                            <select id="sel-ancho" class="bg-surface-container-highest border border-white/10 rounded-lg px-2 py-1 text-white">
                                <option value="58">58 mm</option>
                                <option value="80">80 mm</option>
                            </select>
                        </label>
                    </div>

                    <button type="button" id="btn-cobrar" class="w-full py-4 rounded-xl bg-gradient-to-br from-primary to-primary-container text-on-primary-container font-black shadow-lg shadow-primary/10 hover:scale-[0.99] transition-all flex items-center justify-center gap-2 text-sm uppercase tracking-wider">
                        <span class="material-symbols-outlined text-lg">payments</span> Cobrar
                    </button>
                    <button type="button" id="btn-vaciar" class="w-full py-2.5 rounded-xl border border-white/10 text-slate-300 hover:bg-white/5 text-xs font-bold">Vaciar venta</button>
                </aside>
            </div>
        </section>

        <!-- COBRO DE PEDIDOS EXISTENTES DE MESAS (se cobran con su factura y sus precios registrados) -->
        <section id="por-cobrar" class="bg-surface-container-low border border-white/5 rounded-2xl p-6 shadow-2xl mb-8 scroll-mt-24">
            <h3 class="text-xl font-black text-white flex items-center gap-2">
                <span class="material-symbols-outlined text-primary">table_restaurant</span> Pedidos de mesas por cobrar
            </h3>
            <p class="text-xs text-slate-400 mt-1 mb-4">Cada cobro identifica su factura y usa los productos y precios registrados en el pedido (no se vuelve a descontar inventario).</p>
            @if($pedidosPorCobrar->isEmpty())
                <p class="text-sm text-slate-500 italic">No hay pedidos de mesa pendientes de cobro.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm caja-table">
                        <thead><tr><th>Mesa</th><th>Orden</th><th>Desde</th><th class="text-right">Total registrado</th><th></th></tr></thead>
                        <tbody>
                            @foreach($pedidosPorCobrar as $pedido)
                                <tr>
                                    <td class="font-bold">{{ $pedido->mesa->nombre ?? 'Mesa #'.$pedido->mesa_id }}</td>
                                    <td>#{{ $pedido->numero_orden ?? $pedido->id }}</td>
                                    <td class="text-slate-300">{{ $pedido->created_at?->format('d/m H:i') ?? '—' }}</td>
                                    <td class="text-right font-black">{{ \App\Support\Dinero::formato(\App\Support\Dinero::desdeBaseDeDatos($pedido->getRawOriginal('monto_total'))) }}</td>
                                    <td class="text-right">
                                        <a href="{{ route('admin.checkout', ['id' => $pedido->mesa_id]) }}" class="inline-flex items-center gap-1 px-3 py-1.5 rounded-lg bg-primary/10 border border-primary/20 text-primary text-xs font-bold uppercase tracking-wider hover:bg-primary hover:text-on-primary transition-all">
                                            <span class="material-symbols-outlined text-sm">payments</span> Cobrar
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        @can('ventas.consultar')
        <!-- ARQUEO DEL TURNO ACTIVO (solo administración) -->
        <section id="arqueo" class="scroll-mt-24">
            @include('alquiler.partials.arqueo', ['arqueo' => $arqueo, 'titulo' => 'Arqueo del turno en curso'])
            <div class="bg-surface-container-low border border-white/5 rounded-2xl p-6 shadow-2xl mb-8">
                <div class="mb-5 flex flex-col sm:flex-row justify-between sm:items-center gap-4 border-b border-white/5 pb-4">
                    <div>
                        <h3 class="text-xl font-black text-white flex items-center gap-2">
                            <span class="material-symbols-outlined text-primary">receipt_long</span>
                            Productos Vendidos en el Turno
                        </h3>
                        <p class="text-xs text-slate-400 mt-1">Listado consolidado de todos los productos vendidos desde la apertura de caja</p>
                    </div>
                    <div class="p-3 bg-surface-container-high border border-white/5 rounded-xl text-right text-xs">
                        <span class="text-slate-400">Efectivo esperado en caja:</span>
                        <strong class="text-primary font-black text-sm ml-1">{{ \App\Support\Dinero::formato($arqueo['efectivo_esperado'] ?? 0) }}</strong>
                    </div>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-sm caja-table">
                        <thead>
                            <tr class="bg-surface-container-high border-b border-white/10 text-left">
                                <th class="p-3">ID</th>
                                <th class="p-3">Nombre</th>
                                <th class="p-3 text-right">Cantidad</th>
                                <th class="p-3 text-right">Precio Unitario Promedio</th>
                                <th class="p-3 text-right">Subtotal Recaudado</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse($productosVendidos as $prod)
                                <tr class="border-b border-white/5 hover:bg-white/5 transition-colors">
                                    <td class="p-3 font-semibold text-slate-300">#{{ $prod->producto_id ?? 'N/A' }}</td>
                                    <td class="p-3 text-white font-bold">{{ $prod->producto_nombre }}</td>
                                    <td class="p-3 text-right text-slate-300 font-semibold">{{ (int)$prod->cantidad_total }}</td>
                                    <td class="p-3 text-right text-slate-300">${{ number_format($prod->total_valor / max(1, $prod->cantidad_total), 2) }}</td>
                                    <td class="p-3 text-right text-primary font-black">${{ number_format($prod->total_valor, 2) }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="p-6 text-center text-slate-500 italic">No se han vendido productos en este turno.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
        @endcan
    @endif
</div>
@endsection

@push('modals')
    @if($activeCaja && auth()->user()->can('caja.abrir_cerrar'))
        <!-- MODAL DE CIERRE DE CAJA -->
        <div id="modal-cierre-caja" class="modal-content hidden bg-surface-container-low border border-white/10 p-8 rounded-3xl w-full max-w-md shadow-2xl transform scale-95 transition-transform duration-300">
            <h3 class="text-2xl font-black text-white mb-2">Cierre de Caja</h3>
            <p class="text-sm text-slate-400 mb-6">Revisa el arqueo del turno actual antes de confirmar el cierre.</p>
            
            <div class="p-4 rounded-xl bg-surface-container-high border border-white/5 space-y-3 mb-6">
                <div class="flex justify-between text-xs">
                    <span class="text-slate-400">Trabajador asignado:</span>
                    <span class="font-bold text-white">{{ $activeCaja->trabajador }}</span>
                </div>
                <div class="flex justify-between text-xs">
                    <span class="text-slate-400">Apertura:</span>
                    <span class="text-white">{{ $activeCaja->fecha_apertura->format('d/m/Y H:i') }}</span>
                </div>
                <hr class="border-white/5">
                @php $d = fn ($c) => \App\Support\Dinero::formato($arqueo[$c] ?? 0); @endphp
                <div class="flex justify-between text-sm"><span class="text-slate-400">Monto inicial:</span><span class="font-bold text-white">{{ $d('monto_inicial') }}</span></div>
                <div class="flex justify-between text-xs"><span class="text-slate-400">Efectivo recibido:</span><span class="font-semibold text-white">{{ $d('efectivo_recibido') }}</span></div>
                <div class="flex justify-between text-xs"><span class="text-slate-400">Cambio entregado:</span><span class="font-semibold text-white">-{{ $d('cambio_entregado') }}</span></div>
                <div class="flex justify-between text-xs"><span class="text-slate-400">Ventas netas en efectivo:</span><span class="font-semibold text-white">{{ $d('ventas_netas_efectivo') }}</span></div>
                <div class="flex justify-between text-xs"><span class="text-slate-400">Ventas por tarjeta:</span><span class="font-semibold text-white">{{ $d('ventas_tarjeta') }}</span></div>
                <div class="flex justify-between text-xs"><span class="text-slate-400">Ventas por QR:</span><span class="font-semibold text-white">{{ $d('ventas_qr') }}</span></div>
                <hr class="border-white/5">
                <div class="flex justify-between text-sm">
                    <span class="text-primary font-bold">Efectivo esperado en caja:</span>
                    <span class="text-primary font-black">{{ $d('efectivo_esperado') }}</span>
                </div>
                <p class="text-[11px] text-slate-500">La diferencia (efectivo contado − esperado) se calcula y guarda al confirmar el cierre.</p>
            </div>

            <!-- Listado de Productos Vendidos -->
            <div class="mb-6 p-4 rounded-xl bg-surface-container-high border border-white/5">
                <h4 class="text-xs uppercase tracking-widest font-bold text-slate-400 mb-3 flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">receipt_long</span>
                    Productos Vendidos
                </h4>
                <div class="max-h-36 overflow-y-auto pr-1 space-y-2 custom-scrollbar">
                    @forelse($productosVendidos as $prod)
                        <div class="flex justify-between text-xs py-1 border-b border-white/5">
                            <span class="text-slate-300">{{ $prod->producto_nombre }} <span class="text-slate-500 font-semibold">x{{ $prod->cantidad_total }}</span></span>
                            <span class="font-bold text-white">${{ number_format($prod->total_valor, 2) }}</span>
                        </div>
                    @empty
                        <div class="text-xs text-slate-500 italic text-center py-2">No se vendieron productos en este turno.</div>
                    @endforelse
                </div>
            </div>

            <form action="{{ route('admin.caja.cierre') }}" method="POST" class="space-y-4">
                @csrf
                {{-- Turno que se está viendo: si ya se cerró y se abrió otro, el cierre se rechaza --}}
                <input type="hidden" name="turno_id" value="{{ $activeCaja?->id }}">
                <div>
                    <label class="block text-xs uppercase tracking-widest font-bold text-slate-400 mb-2">Monto Real en Caja ($)</label>
                    <input type="number" name="monto_final" min="0" step="0.01" required placeholder="0.00" class="w-full bg-surface-container-highest border border-white/10 rounded-xl px-4 py-3 text-white focus:outline-none focus:border-primary transition-all font-bold text-lg">
                </div>
                <div>
                    <label class="block text-xs uppercase tracking-widest font-bold text-slate-400 mb-2">Notas / Novedades</label>
                    <textarea name="notas" placeholder="Escribe diferencias o notas sobre el cierre..." class="w-full bg-surface-container-highest border border-white/10 rounded-xl px-4 py-3 text-white focus:outline-none focus:border-primary transition-all text-sm h-20 resize-none"></textarea>
                </div>

                <div class="flex gap-3 pt-4 border-t border-white/10">
                    <button type="button" onclick="closeModals()" class="flex-1 py-3 rounded-xl border border-white/10 hover:bg-white/5 transition-colors font-bold text-sm text-white">Cancelar</button>
                    <button type="submit" class="flex-1 py-3 rounded-xl bg-error text-on-error hover:bg-error-container transition-all font-bold text-sm">Cerrar Turno</button>
                </div>
            </form>
        </div>
    @endif
@endpush

@push('scripts')
    @if($activeCaja)
        {{-- Datos del formulario como JSON (escapado por @json, nunca como HTML) --}}
        @php
            $cajaConfig = [
                'urlVenta' => route('admin.caja.ventas'),
                'urlRecibo' => route('admin.pos.receipt', ['id' => '__FACTURA__']),
                'turnoId' => $activeCaja->id,
                'usuarioId' => auth()->id(),
                'catalogo' => $catalogo,
                'precarga' => $cajaPreload,
                'avisoPrecarga' => $avisoPrecarga,
            ];
        @endphp
        <script type="application/json" id="caja-config">@json($cajaConfig)</script>
        @vite('resources/js/pages/caja.js')
    @endif
@endpush
