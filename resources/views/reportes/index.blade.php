@extends('layouts.admin')

@section('title', 'Esencia Retro - Reportes')

@section('content')
<div class="p-8 flex-1">
    <!-- Header Section -->
    <header class="flex flex-col md:flex-row justify-between items-start md:items-center mb-12 gap-6">
        <div>
            <h1 class="text-4xl font-extrabold tracking-tight text-white mb-2">Reportes Analíticos</h1>
            <p class="text-on-surface-variant">Visualiza el rendimiento operativo y métricas reales de ventas de Esencia Retro.</p>
        </div>
        <div class="flex flex-wrap gap-4 items-center">
            <!-- Period Selector Form -->
            <form method="GET" action="{{ route('admin.reportes') }}" id="period-form" class="flex gap-1.5 bg-surface-container-low p-1.5 rounded-xl border border-white/5">
                <!-- If date is selected, clicking period clears the date -->
                <button type="submit" name="periodo" value="diario" class="px-4 py-2 rounded-lg text-xs font-bold transition-all {{ $periodo === 'diario' && !$fechaSelect && !$fechaInicio && !$fechaFin ? 'bg-primary text-on-primary shadow-lg shadow-primary/20' : 'text-slate-400 hover:text-white' }}">Diario</button>
                <button type="submit" name="periodo" value="semanal" class="px-4 py-2 rounded-lg text-xs font-bold transition-all {{ $periodo === 'semanal' && !$fechaSelect && !$fechaInicio && !$fechaFin ? 'bg-primary text-on-primary shadow-lg shadow-primary/20' : 'text-slate-400 hover:text-white' }}">Semanal</button>
                <button type="submit" name="periodo" value="mensual" class="px-4 py-2 rounded-lg text-xs font-bold transition-all {{ $periodo === 'mensual' && !$fechaSelect && !$fechaInicio && !$fechaFin ? 'bg-primary text-on-primary shadow-lg shadow-primary/20' : 'text-slate-400 hover:text-white' }}">Mensual</button>
                <button type="submit" name="periodo" value="anual" class="px-4 py-2 rounded-lg text-xs font-bold transition-all {{ $periodo === 'anual' && !$fechaSelect && !$fechaInicio && !$fechaFin ? 'bg-primary text-on-primary shadow-lg shadow-primary/20' : 'text-slate-400 hover:text-white' }}">Anual</button>
            </form>

            <!-- Date Range Selector Form -->
            <form method="GET" action="{{ route('admin.reportes') }}" id="date-range-form" class="flex items-center bg-surface-container-low rounded-xl px-4 py-2 border border-white/5 gap-2 hover:bg-white/5 transition-colors">
                <span class="material-symbols-outlined text-primary text-sm">date_range</span>
                <input type="datetime-local" name="fecha_inicio" value="{{ $fechaInicio }}" onchange="if(this.form.fecha_fin.value) this.form.submit()" onclick="event.stopPropagation(); this.showPicker();" class="bg-transparent border-0 p-0 text-sm font-semibold text-white focus:outline-none focus:ring-0 cursor-pointer w-40" placeholder="Desde">
                <span class="text-slate-500 text-xs font-bold">a</span>
                <input type="datetime-local" name="fecha_fin" value="{{ $fechaFin }}" onchange="if(this.form.fecha_inicio.value) this.form.submit()" onclick="event.stopPropagation(); this.showPicker();" class="bg-transparent border-0 p-0 text-sm font-semibold text-white focus:outline-none focus:ring-0 cursor-pointer w-40" placeholder="Hasta">
                @if($fechaInicio || $fechaFin)
                    <a href="{{ route('admin.reportes') }}" class="text-slate-500 hover:text-white flex items-center transition-colors ml-1">
                        <span class="material-symbols-outlined text-sm">close</span>
                    </a>
                @endif
            </form>

            <!-- Filtro por turno de caja (incluye turnos nocturnos que cruzan la medianoche) -->
            <form method="GET" action="{{ route('admin.reportes') }}" class="flex items-center bg-surface-container-low rounded-xl px-4 py-2 border border-white/5 gap-2">
                <span class="material-symbols-outlined text-primary text-sm">point_of_sale</span>
                <select name="turno_id" onchange="this.form.submit()" class="bg-surface-container-low border-0 p-0 text-sm font-semibold text-white focus:outline-none focus:ring-0 cursor-pointer">
                    <option value="">Por turno de caja…</option>
                    @foreach($turnosRecientes as $t)
                        <option value="{{ $t->id }}" @selected($turnoId === $t->id)>
                            #{{ $t->id }} · {{ $t->fecha_apertura?->format('d/m H:i') }} → {{ $t->fecha_cierre?->format('d/m H:i') ?? 'abierto' }}
                        </option>
                    @endforeach
                </select>
            </form>

            <div class="flex gap-2">
                <a href="{{ route('admin.reportes.exportar', $parametrosFiltro) }}" class="bg-surface-container-highest hover:bg-white/5 text-white font-semibold py-2.5 px-5 rounded-xl flex items-center gap-2 transition-all border border-white/5 text-sm">
                    <span class="material-symbols-outlined text-sm text-primary">download</span>
                    <span>Exportar CSV</span>
                </a>
            </div>
        </div>
    </header>

    @if($errors->any())
        <div class="mb-6 p-4 rounded-xl bg-error/10 border border-error/30 text-error text-sm">{{ $errors->first() }}</div>
    @endif
    <p class="mb-6 text-xs text-slate-400">
        Filtro: <span class="font-bold text-white">{{ $etiquetaFiltro }}</span>.
        Ventas POS por fecha de cobro. Las facturas antiguas sin fecha de cobro registrada se ubican por su fecha de creación
        (o por la fecha del pedido si tampoco la tienen) y se identifican como fecha estimada en el CSV.
        Los alquileres se informan aparte y no entran en el arqueo de caja.
    </p>
    @php $cd = $calidadDatos ?? []; @endphp
    @if(array_sum($cd) > 0)
        <div class="mb-6 p-4 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-200 text-xs space-y-1" role="note">
            <p class="font-bold text-amber-100">Datos históricos sin comprobar en este filtro (se informan, no se corrigen):</p>
            @if($cd['sin_fecha_cobro'] ?? 0)
                @php $detalleSinHora = ($cd['sin_hora'] ?? 0) ? '; '.$cd['sin_hora'].' solo con la fecha, sin hora, y no aparecen en la afluencia por hora' : ''; @endphp
                <p>{{ $cd['sin_fecha_cobro'] }} venta(s) sin fecha de cobro registrada: su fecha es estimada (creación del pedido{{ $detalleSinHora }}).</p>
            @endif
            @if($cd['sin_turno'] ?? 0)<p>{{ $cd['sin_turno'] }} venta(s) sin turno de caja registrado: no se asignan a ningún turno.</p>@endif
            @if($cd['sin_cajero'] ?? 0)<p>{{ $cd['sin_cajero'] }} venta(s) sin responsable del cobro registrado ("No disponible").</p>@endif
            @if($cd['inconsistentes'] ?? 0)<p>{{ $cd['inconsistentes'] }} venta(s) con diferencias entre el total y los métodos de pago registrados; el detalle está en la columna "Observaciones" del CSV.</p>@endif
        </div>
    @endif

    <!-- Key Metrics Bento Grid -->
    <section class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6 mb-10">
        <!-- Revenue Card -->
        <div class="bg-surface-container-low border border-white/5 p-6 rounded-xl relative overflow-hidden group hover:border-primary/30 transition-all">
            <div class="absolute top-0 right-0 w-32 h-32 bg-primary/5 rounded-full -mr-16 -mt-16 blur-2xl group-hover:bg-primary/20 transition-all"></div>
            <div class="flex justify-between items-start mb-4 relative z-10">
                <div class="p-2 bg-primary/10 rounded-lg border border-primary/20">
                    <span class="material-symbols-outlined text-primary">payments</span>
                </div>
                <span class="text-emerald-400 text-xs font-bold bg-emerald-400/10 border border-emerald-400/20 px-2 py-1 rounded-full">Real</span>
            </div>
            <p class="text-on-surface-variant text-xs font-bold uppercase tracking-widest mb-1 relative z-10">
                Ventas POS ({{ $etiquetaFiltro }})
            </p>
            <h3 class="text-3xl font-black text-white relative z-10">${{ number_format($ventasTotales, 2, '.', ',') }}</h3>
            @if($alquileres['aplica'])
                <p class="text-[11px] text-slate-400 mt-2 relative z-10">Alquileres: dinero recibido aparte, ver la sección Alquileres.</p>
            @endif
        </div>

        <!-- Orders Completed Card -->
        <div class="bg-surface-container-low border border-white/5 p-6 rounded-xl relative overflow-hidden group hover:border-emerald-500/30 transition-all">
            <div class="flex justify-between items-start mb-4 relative z-10">
                <div class="p-2 bg-emerald-500/10 rounded-lg border border-emerald-500/20">
                    <span class="material-symbols-outlined text-emerald-400">task_alt</span>
                </div>
                <span class="text-emerald-400 text-xs font-bold bg-emerald-400/10 border border-emerald-400/20 px-2 py-1 rounded-full">Real</span>
            </div>
            <p class="text-on-surface-variant text-xs font-bold uppercase tracking-widest mb-1 relative z-10">Pedidos Completados</p>
            <h3 class="text-3xl font-black text-white relative z-10">{{ $pedidosCompletados }}</h3>
        </div>

        <!-- Tickets Card -->
        <div class="bg-surface-container-low border border-white/5 p-6 rounded-xl relative overflow-hidden group hover:border-secondary/30 transition-all">
            <div class="flex justify-between items-start mb-4 relative z-10">
                <div class="p-2 bg-secondary/10 rounded-lg border border-secondary/20">
                    <span class="material-symbols-outlined text-secondary">receipt_long</span>
                </div>
                <span class="text-emerald-400 text-xs font-bold bg-emerald-400/10 border border-emerald-400/20 px-2 py-1 rounded-full">Real</span>
            </div>
            <p class="text-on-surface-variant text-xs font-bold uppercase tracking-widest mb-1 relative z-10">Ticket Promedio</p>
            <h3 class="text-3xl font-black text-white relative z-10">${{ number_format($ticketPromedio, 2, '.', ',') }}</h3>
        </div>

        <!-- Products Sold Card -->
        <div class="bg-surface-container-low border border-white/5 p-6 rounded-xl relative overflow-hidden group hover:border-error/30 transition-all">
            <div class="flex justify-between items-start mb-4 relative z-10">
                <div class="p-2 bg-error/10 rounded-lg border border-error/20">
                    <span class="material-symbols-outlined text-error">shopping_cart_checkout</span>
                </div>
                <span class="text-emerald-400 text-xs font-bold bg-emerald-400/10 border border-emerald-400/20 px-2 py-1 rounded-full">Real</span>
            </div>
            <p class="text-on-surface-variant text-xs font-bold uppercase tracking-widest mb-1 relative z-10">Productos Vendidos</p>
            <h3 class="text-3xl font-black text-white relative z-10">{{ intval($productosVendidos) }}</h3>
        </div>
    </section>

    {{-- Descuentos comerciales (etapa 05.3.1): brutas - descuentos = netas (lo cobrado) --}}
    <section class="bg-surface-container-low border border-white/5 rounded-xl p-6 mb-10" aria-labelledby="titulo-descuentos" id="reporte-descuentos">
        <div class="flex items-center gap-3 mb-4">
            <span class="material-symbols-outlined text-primary">sell</span>
            <h3 id="titulo-descuentos" class="text-lg font-black text-white">Descuentos y promociones ({{ $etiquetaFiltro }})</h3>
            <span class="text-[11px] text-slate-400">El descuento no es una devolución, un método de pago ni un movimiento de inventario.</span>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-4">
            <div class="p-4 rounded-lg bg-surface-container-high border border-white/5" data-reporte="brutas">
                <p class="text-[10px] font-bold uppercase tracking-widest text-on-surface-variant">Ventas brutas</p>
                <p class="text-xl font-black text-white">{{ \App\Support\Dinero::formato($descuentos['brutas']) }}</p>
            </div>
            <div class="p-4 rounded-lg bg-surface-container-high border border-primary/20" data-reporte="descuentos">
                <p class="text-[10px] font-bold uppercase tracking-widest text-primary">Total de descuentos</p>
                <p class="text-xl font-black text-primary">−{{ \App\Support\Dinero::formato($descuentos['descuentos']) }}</p>
            </div>
            <div class="p-4 rounded-lg bg-surface-container-high border border-emerald-500/20" data-reporte="netas">
                <p class="text-[10px] font-bold uppercase tracking-widest text-emerald-300">Ventas netas (cobradas)</p>
                <p class="text-xl font-black text-white">{{ \App\Support\Dinero::formato($descuentos['netas']) }}</p>
            </div>
        </div>
        @if($descuentos['promociones'])
            <table class="w-full text-left text-sm">
                <thead><tr class="border-b border-white/10 text-slate-400 text-xs uppercase tracking-widest">
                    <th class="py-2">Promoción utilizada</th><th class="py-2 text-right">%</th><th class="py-2 text-right">Unidades</th><th class="py-2 text-right">Facturas</th><th class="py-2 text-right">Descuento</th>
                </tr></thead>
                <tbody>
                @foreach($descuentos['promociones'] as $promo)
                    <tr class="border-b border-white/5" data-promocion-usada="{{ $promo['promocion_id'] }}">
                        <td class="py-2 text-white font-bold">{{ $promo['nombre'] }}</td>
                        <td class="py-2 text-right">{{ \App\Support\Descuentos\PreciosPromocionales::porcentajeCorto(\App\Support\Descuentos\PreciosPromocionales::centesimasDesdeTexto($promo['porcentaje'])) }}%</td>
                        <td class="py-2 text-right">{{ $promo['unidades'] }}</td>
                        <td class="py-2 text-right">{{ $promo['facturas'] }}</td>
                        <td class="py-2 text-right text-primary font-bold">−{{ \App\Support\Dinero::formato($promo['descuento']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @else
            <p class="text-sm text-slate-500">No se aplicaron promociones en las ventas de este periodo.</p>
        @endif
    </section>

    {{-- Alquileres: separados de POS y del arqueo (etapa 05.1) --}}
    @if($alquileres['aplica'])
    <section class="bg-surface-container-low border border-white/5 rounded-xl p-6 mb-10" aria-labelledby="titulo-alquileres">
        <div class="flex items-center gap-3 mb-4">
            <span class="material-symbols-outlined text-primary">celebration</span>
            <h3 id="titulo-alquileres" class="text-lg font-black text-white">Alquileres ({{ $etiquetaFiltro }})</h3>
            <span class="text-[11px] text-slate-400">Separados de las ventas POS y de los cierres de caja.</span>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4 mb-4">
            <div class="p-4 rounded-lg bg-surface-container-high border border-white/5">
                <p class="text-[10px] font-bold uppercase tracking-widest text-on-surface-variant">Valor registrado</p>
                <p class="text-xl font-black text-white">${{ number_format($alquileres['registrados']['total'] / 100, 2, '.', ',') }}</p>
                <p class="text-[11px] text-slate-400">{{ $alquileres['registrados']['cantidad'] }} alquiler(es) registrados en el periodo</p>
            </div>
            <div class="p-4 rounded-lg bg-surface-container-high border border-emerald-500/20">
                <p class="text-[10px] font-bold uppercase tracking-widest text-emerald-300">Dinero recibido</p>
                <p class="text-xl font-black text-emerald-300">${{ number_format($alquileres['recibido']['total'] / 100, 2, '.', ',') }}</p>
                <p class="text-[11px] text-slate-400">{{ $alquileres['recibido']['cantidad'] }} pago(s) por su fecha real de recepción</p>
            </div>
            <div class="p-4 rounded-lg bg-surface-container-high border border-amber-500/20">
                <p class="text-[10px] font-bold uppercase tracking-widest text-amber-300">Saldo pendiente</p>
                <p class="text-xl font-black text-amber-300">${{ number_format($alquileres['saldo_pendiente']['total'] / 100, 2, '.', ',') }}</p>
                <p class="text-[11px] text-slate-400">{{ $alquileres['saldo_pendiente']['cantidad'] }} alquiler(es) del periodo con saldo</p>
            </div>
            <div class="p-4 rounded-lg bg-surface-container-high border border-white/10">
                <p class="text-[10px] font-bold uppercase tracking-widest text-on-surface-variant">Datos históricos indeterminados</p>
                <p class="text-xl font-black text-white">{{ $alquileres['historicos']['cantidad'] }}</p>
                <p class="text-[11px] text-slate-400">Valor ${{ number_format($alquileres['historicos']['total'] / 100, 2, '.', ',') }} sin pagos individuales registrados (no se suma como recibido)</p>
            </div>
        </div>
        @if($alquileres['pagos']->count())
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead>
                        <tr class="border-b border-white/10 text-[10px] uppercase tracking-widest text-on-surface-variant">
                            <th class="p-2">Fecha y hora del pago</th><th class="p-2">Alquiler</th><th class="p-2">Cliente</th>
                            <th class="p-2">Método</th><th class="p-2">Recibido por</th><th class="p-2">Referencia</th><th class="p-2 text-right">Valor</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/5 text-slate-300">
                        @foreach($alquileres['pagos'] as $p)
                            <tr>
                                <td class="p-2">{{ \Carbon\Carbon::parse($p->recibido_at)->format('d/m/Y H:i') }}</td>
                                <td class="p-2">{{ $p->numero_orden }}</td>
                                <td class="p-2">{{ $p->persona }}</td>
                                <td class="p-2">{{ $p->metodo_etiqueta }}</td>
                                <td class="p-2">{{ $p->usuario }}</td>
                                <td class="p-2">{{ $p->referencia ?: '—' }}</td>
                                <td class="p-2 text-right text-white font-semibold">${{ number_format($p->valor / 100, 2, '.', ',') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="text-xs text-slate-400">No se recibieron pagos de alquiler en este periodo.</p>
        @endif
    </section>
    @endif

    <!-- Mid Section: Operations & Payments -->
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-10">
        
        <!-- Products Sold Details (Scrollable List) -->
        <div class="bg-surface-container-low border border-white/5 rounded-2xl p-6 lg:col-span-1 flex flex-col h-[400px]">
            <h4 class="text-lg font-bold text-white mb-4 flex items-center gap-2">
                <span class="material-symbols-outlined text-primary">inventory_2</span> Productos Vendidos
            </h4>
            
            <div class="flex-1 overflow-y-auto pr-1 space-y-3.5 scrollbar-thin">
                @forelse($productsSold as $ps)
                    <div class="flex items-center justify-between p-3 rounded-xl bg-surface-container border border-white/5 hover:border-white/10 transition-colors">
                        <div class="flex items-center gap-3">
                            <div class="w-8 h-8 rounded-lg bg-white/5 flex items-center justify-center font-black text-xs text-primary shadow-inner">
                                {{ intval($ps->total_qty) }}x
                            </div>
                            <div>
                                <span class="font-bold text-white text-sm block leading-tight tracking-tight">{{ $ps->nombre }}</span>
                                <span class="text-[9px] uppercase font-bold tracking-widest text-slate-500">{{ $ps->categoria }}</span>
                            </div>
                        </div>
                        <div class="text-right">
                            <span class="text-sm font-black text-emerald-400">${{ number_format($ps->total_revenue, 2, '.', ',') }}</span>
                        </div>
                    </div>
                @empty
                    <div class="h-full flex flex-col items-center justify-center text-center text-slate-500 py-12">
                        <span class="material-symbols-outlined text-4xl mb-2 text-slate-600">restaurant</span>
                        <p class="text-xs">No hay productos vendidos en este período.</p>
                    </div>
                @endforelse
            </div>
        </div>

        <!-- Payment Methods Breakdown -->
        <div class="bg-surface-container-low border border-white/5 rounded-2xl p-6 lg:col-span-1 h-[400px] flex flex-col justify-between">
            <h4 class="text-lg font-bold text-white mb-4 flex items-center gap-2">
                <span class="material-symbols-outlined text-primary">account_balance_wallet</span> Métodos de Pago
            </h4>
            
            <div class="flex justify-center mb-4">
                <div class="relative w-24 h-24 rounded-full border-[10px] border-surface-container-highest flex items-center justify-center border-t-primary border-r-secondary border-l-emerald-500 border-b-secondary">
                    <span class="text-[10px] font-black text-slate-400">Total</span>
                </div>
            </div>

            <div class="space-y-2.5">
                @php
                    $tarjetaPct = $totalMetodosSum > 0 ? ($metodosPago['tarjeta'] / $totalMetodosSum) * 100 : 0;
                    $efectivoPct = $totalMetodosSum > 0 ? ($metodosPago['efectivo'] / $totalMetodosSum) * 100 : 0;
                    $qrPct = $totalMetodosSum > 0 ? ($metodosPago['qr'] / $totalMetodosSum) * 100 : 0;
                @endphp
                <div class="flex items-center justify-between p-3 rounded-xl bg-surface-container border border-white/5">
                    <div class="flex items-center gap-3">
                        <span class="w-3 h-3 rounded-full bg-primary shadow-[0_0_8px_rgba(234,188,78,0.5)]"></span>
                        <span class="text-sm text-white font-bold">Tarjeta</span>
                    </div>
                    <div class="text-right">
                        <span class="text-sm font-black text-white">{{ number_format($tarjetaPct, 0) }}%</span>
                        <p class="text-[10px] text-slate-500">${{ number_format($metodosPago['tarjeta'], 2, '.', ',') }}</p>
                    </div>
                </div>
                <div class="flex items-center justify-between p-3 rounded-xl bg-surface-container border border-white/5">
                    <div class="flex items-center gap-3">
                        <span class="w-3 h-3 rounded-full bg-secondary"></span>
                        <span class="text-sm text-white font-bold">Efectivo neto</span>
                    </div>
                    <div class="text-right">
                        <span class="text-sm font-black text-white">{{ number_format($efectivoPct, 0) }}%</span>
                        <p class="text-[10px] text-slate-500">${{ number_format($metodosPago['efectivo'], 2, '.', ',') }}</p>
                        <p class="text-[9px] text-slate-600">recibido ${{ number_format($metodosPago['efectivo_recibido'], 2, '.', ',') }} − cambio ${{ number_format($metodosPago['cambio'], 2, '.', ',') }}</p>
                    </div>
                </div>
                <div class="flex items-center justify-between p-3 rounded-xl bg-surface-container border border-white/5">
                    <div class="flex items-center gap-3">
                        <span class="w-3 h-3 rounded-full bg-emerald-500 shadow-[0_0_8px_rgba(16,185,129,0.3)]"></span>
                        <span class="text-sm text-white font-bold">QR / Transferencia</span>
                    </div>
                    <div class="text-right">
                        <span class="text-sm font-black text-white">{{ number_format($qrPct, 0) }}%</span>
                        <p class="text-[10px] text-slate-500">${{ number_format($metodosPago['qr'], 2, '.', ',') }}</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- General Daily Traffic -->
        <div class="bg-surface-container-low border border-white/5 rounded-2xl p-6 lg:col-span-1 h-[400px] flex flex-col justify-between">
            <h4 class="text-lg font-bold text-white mb-4 flex items-center gap-2">
                <span class="material-symbols-outlined text-primary">bar_chart</span> Afluencia por Horas
            </h4>
            
            <div class="flex items-end justify-between h-48 gap-0.5 mb-4">
                @foreach($afluencia as $hour => $count)
                    @php
                        $heightPercent = $maxTraffic > 0 ? ($count / $maxTraffic) * 100 : 15;
                        if ($heightPercent < 15) $heightPercent = 15; // Min height for aesthetic display
                        
                        $isPeak = $count > 0 && $count == $maxTraffic;
                        $bgClass = $isPeak ? 'bg-primary shadow-[0_0_15px_rgba(234,188,78,0.3)]' : 'bg-surface-container-highest hover:bg-primary/50';
                    @endphp
                    <div class="group relative w-full {{ $bgClass }} transition-all duration-300 rounded-lg" style="height: {{ $heightPercent }}%">
                        <span class="absolute -top-7 left-1/2 -translate-x-1/2 text-[10px] opacity-0 group-hover:opacity-100 font-bold text-white transition-opacity bg-black/60 px-1 rounded z-20">{{ $count }}</span>
                        @if($hour % 3 === 0)
                            <span class="absolute -bottom-6 left-1/2 -translate-x-1/2 text-[9px] font-bold text-slate-500 select-none">{{ $hour }}h</span>
                        @endif
                    </div>
                @endforeach
            </div>
            <div class="flex justify-between text-[10px] uppercase font-bold text-slate-500 tracking-widest px-2 mt-4">
                <span>Mañana</span>
                <span>Tarde</span>
                <span class="text-primary">Noche</span>
                <span>Madrugada</span>
            </div>
        </div>
    </div>

    <!-- Bottom Section: Category sales -->
    <div class="grid grid-cols-1 gap-6 mb-10">
        <!-- Top Selling Items (Compact) -->
        <div class="bg-surface-container-low border border-white/5 rounded-2xl p-6 flex flex-col justify-between">
            <div>
                <h4 class="text-lg font-bold text-white mb-6 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary">local_fire_department</span> Ventas por Categoría
                </h4>
                
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    @forelse($categories as $cat)
                        @php
                            $catPercent = $totalCategorySum > 0 ? ($cat->total / $totalCategorySum) * 100 : 0;
                            // Colors for categories based on name or index
                            $colorClass = 'bg-primary';
                            if (str_contains(strtolower($cat->categoria), 'bebida') || str_contains(strtolower($cat->categoria), 'coctel')) {
                                $colorClass = 'bg-secondary';
                            } elseif (str_contains(strtolower($cat->categoria), 'entrada') || str_contains(strtolower($cat->categoria), 'snack')) {
                                $colorClass = 'bg-emerald-500';
                            }
                        @endphp
                        <div class="flex items-center gap-4 p-3 hover:bg-white/5 rounded-xl transition-colors border border-transparent hover:border-white/5 bg-surface-container">
                            <div class="flex-1">
                                <div class="flex justify-between items-center mb-1">
                                    <h5 class="text-sm font-bold text-white capitalize">{{ $cat->categoria }}</h5>
                                    <span class="text-sm font-black text-white">${{ number_format($cat->total, 2, '.', ',') }} ({{ number_format($catPercent, 0) }}%)</span>
                                </div>
                                <div class="w-full bg-surface-container-highest rounded-full h-1 mt-2">
                                    <div class="{{ $colorClass }} h-1 rounded-full" style="width: {{ $catPercent }}%"></div>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="col-span-full text-center text-slate-500 py-6">No hay datos de categorías registradas.</div>
                    @endforelse
                </div>
            </div>
            
            <a href="{{ route('admin.reportes.exportar', $parametrosFiltro) }}" class="w-full mt-6 py-3 text-xs font-bold text-primary border border-primary/20 hover:bg-primary/10 rounded-xl transition-all uppercase tracking-widest text-center block">Descargar Informe Completo (CSV)</a>
        </div>
    </div>

    <!-- Personal: solo datos registrados (sin asignaciones ficticias) -->
    <div class="grid grid-cols-1 md:grid-cols-2 gap-6 mb-10">
        @foreach(['tomados' => 'Pedidos tomados por', 'cobrados' => 'Cobros registrados por'] as $clave => $titulo)
            <div class="bg-surface-container-low border border-white/5 rounded-2xl p-6">
                <h4 class="text-lg font-bold text-white mb-4 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary">badge</span> {{ $titulo }}
                </h4>
                <div class="space-y-2">
                    @forelse($personal[$clave] as $fila)
                        <div class="flex justify-between p-3 rounded-xl bg-surface-container border border-white/5 text-sm">
                            <span class="font-bold {{ $fila['nombre'] === \App\Support\Reportes\ReporteVentas::NO_DISPONIBLE ? 'text-slate-500 italic' : 'text-white' }}">{{ $fila['nombre'] }}</span>
                            <span class="text-slate-300">{{ $fila['pedidos'] }} · ${{ number_format($fila['total'] / 100, 2, '.', ',') }}</span>
                        </div>
                    @empty
                        <p class="text-xs text-slate-500">Sin ventas en este filtro.</p>
                    @endforelse
                </div>
                <p class="text-[10px] text-slate-500 mt-3">"No disponible": ventas anteriores al registro de personal (etapa 04).</p>
            </div>
        @endforeach
    </div>

    <!-- Cierres de Caja Section -->
    <div class="grid grid-cols-1 gap-6 mb-10">
        <div class="bg-surface-container-low border border-white/5 rounded-2xl p-6 shadow-2xl">
            <h4 class="text-lg font-bold text-white mb-6 flex items-center gap-2">
                <span class="material-symbols-outlined text-primary">point_of_sale</span>
                Cierres de Caja en el Período
            </h4>

            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left border-collapse">
                    <thead>
                        <tr class="bg-surface-container border-b border-white/5 text-slate-400 text-xs font-bold uppercase tracking-wider">
                            <th class="p-4">Trabajador</th>
                            <th class="p-4">Fecha Apertura</th>
                            <th class="p-4">Fecha Cierre</th>
                            <th class="p-4 text-right">Monto Inicial</th>
                            <th class="p-4 text-center">Ventas por Método</th>
                            <th class="p-4 text-right">Monto Final Real</th>
                            <th class="p-4 text-right">Diferencia</th>
                            <th class="p-4">Notas / Observaciones</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-white/5">
                        @forelse($cajasCerradas as $caja)
                            @php
                                // Cierres desde la etapa 04: arqueo congelado (efectivo neto de cambio).
                                // Cierres anteriores: fórmula previa, con la advertencia de que su
                                // "ventas en efectivo" pudo incluir el efectivo recibido sin restar el cambio.
                                $arqueoCaja = \App\Support\Caja\Arqueo::congelado($caja);
                                $diferencia = $arqueoCaja
                                    ? $arqueoCaja['diferencia'] / 100
                                    : $caja->monto_final - ($caja->monto_inicial + $caja->ventas_efectivo);
                                $difColorClass = $diferencia >= 0 ? 'text-emerald-400' : 'text-error';
                            @endphp
                            <tr class="hover:bg-white/5 transition-colors">
                                <td class="p-4 font-bold text-white">{{ $caja->trabajador }}</td>
                                <td class="p-4 text-slate-300">{{ $caja->fecha_apertura ? $caja->fecha_apertura->format('d/m/Y H:i') : '-' }}</td>
                                <td class="p-4 text-slate-300">{{ $caja->fecha_cierre ? $caja->fecha_cierre->format('d/m/Y H:i') : '-' }}</td>
                                <td class="p-4 text-right text-slate-300 font-semibold">${{ number_format($caja->monto_inicial, 2) }}</td>
                                <td class="p-4 text-xs">
                                    <div class="space-y-1 w-40 mx-auto">
                                        <div class="flex justify-between text-slate-400">
                                            <span>💵 Efec. neto:</span>
                                            <span class="font-bold text-white">${{ number_format($caja->ventas_efectivo, 2) }}</span>
                                        </div>
                                        <div class="flex justify-between text-slate-400">
                                            <span>💳 Tarj:</span>
                                            <span class="font-semibold text-white">${{ number_format($caja->ventas_tarjeta, 2) }}</span>
                                        </div>
                                        <div class="flex justify-between text-slate-400">
                                            <span>📱 QR:</span>
                                            <span class="font-semibold text-white">${{ number_format($caja->ventas_qr, 2) }}</span>
                                        </div>
                                    </div>
                                </td>
                                <td class="p-4 text-right text-white font-bold">${{ number_format($caja->monto_final, 2) }}</td>
                                <td class="p-4 text-right font-black {{ $difColorClass }}">
                                    @if($diferencia > 0)+@endif${{ number_format($diferencia, 2) }}
                                    @unless($arqueoCaja)
                                        <span class="block text-[9px] font-normal text-slate-500">cierre anterior a la etapa 04</span>
                                    @endunless
                                </td>
                                <td class="p-4 text-xs text-slate-400 max-w-xs truncate" title="{{ $caja->notas }}">
                                    {{ $caja->notas ?: 'Sin observaciones' }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="8" class="p-8 text-center text-slate-500 italic">No se registraron cierres de caja en este período.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
