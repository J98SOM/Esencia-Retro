@extends('layouts.admin')

@section('title', 'Esencia Retro - Alquiler de Salón')

{{-- CSS dedicado a esta vista --}}
@push('styles')
    @vite(['resources/css/alquiler.css'])
@endpush

@section('content')
<div class="p-6 lg:p-8 flex-1">

    {{-- ── Page Header ──────────────────────────────────────────── --}}
    <header class="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-8 no-print">
        <div>
            <div class="flex items-center gap-3 mb-1">
                <div class="w-10 h-10 rounded-xl bg-primary/10 border border-primary/20 flex items-center justify-center">
                    <span class="material-symbols-outlined text-primary"
                          style="font-variation-settings:'FILL' 1;">celebration</span>
                </div>
                <h2 class="text-3xl font-extrabold tracking-tight text-white">Alquiler de Salón</h2>
            </div>
            {{-- Fase 06: sin ml-13, clase que Tailwind v3 (CDN) no tenía: el subtítulo siempre se mostró sin sangría --}}
            <p class="text-on-surface-variant text-sm mt-1">Gestión y facturación de eventos y reservas de salón</p>
        </div>
        <div class="flex gap-3">
            <button onclick="limpiarFormulario()"
                    class="flex items-center gap-2 px-4 py-2.5 rounded-xl border border-white/10 text-slate-400
                           hover:bg-white/5 hover:text-white transition-all text-xs font-bold uppercase tracking-widest">
                <span class="material-symbols-outlined text-sm">refresh</span>
                <span>Limpiar</span>
            </button>
            <a href="{{ route('admin.alquiler.list') }}" class="flex items-center gap-2 px-4 py-2.5 rounded-xl border border-white/10 text-surface-variant hover:bg-white/5 hover:text-white transition-all text-xs font-bold uppercase tracking-widest">
                <span class="material-symbols-outlined text-sm">list</span>
                <span>Ver listado</span>
            </a>
            <button onclick="imprimirFactura()"
                    class="flex items-center gap-2 px-4 py-2.5 rounded-xl bg-primary/10 border border-primary/20
                           text-primary hover:bg-primary hover:text-on-primary transition-all text-xs font-bold uppercase tracking-widest">
                <span class="material-symbols-outlined text-sm">print</span>
                <span>Imprimir</span>
            </button>
        </div>
    </header>

    {{-- ── Invoice Card ─────────────────────────────────────────── --}}
    <div id="factura-alquiler" class="bg-surface-container-low border border-white/5 rounded-2xl overflow-hidden shadow-2xl">

        {{-- Hidden input to indicate editing and carry factura id (if any) --}}
        <input type="hidden" id="factura-id" data-editing="{{ isset($factura) && $factura->id ? '1' : '0' }}" value="{{ $factura->id ?? '' }}">
        {{-- Revisión que se está viendo: el servidor rechaza el guardado si otro usuario la cambió --}}
        <input type="hidden" id="factura-revision" value="{{ $factura->revision ?? 0 }}">
        <input type="hidden" id="idempotency-key" value="{{ $idempotencyKey }}">
        <input type="hidden" id="financiero-bloqueado" value="{{ ($cuenta?->bloqueaCambiosFinancieros()) ? '1' : '0' }}">

        {{-- Empresa Header --}}
        <div class="grid grid-cols-1 md:grid-cols-2 gap-0 border-b border-white/10">

            {{-- Logo & datos empresa --}}
            <div class="flex items-center gap-5 p-6 border-b md:border-b-0 md:border-r border-white/10">
                <div class="w-24 h-24 min-w-[96px] rounded-xl overflow-hidden border border-primary/20 bg-black
                            flex items-center justify-center">
                    <img src="{{ asset('img/optimizadas/logo-612.webp') }}" alt="Esencia Retro"
                         class="w-full h-full object-contain mix-blend-screen p-1">
                </div>
                <div class="space-y-1">
                    <p class="company-name text-white font-black text-sm tracking-wide">ESENCIA RETRO</p>
                    <p class="text-on-surface-variant text-xs">NIT: 1,007,450,540</p>
                    <p class="text-on-surface-variant text-xs">CR / RUT:</p>
                    <p class="text-on-surface-variant text-xs">Tel: 3162218491 - 3209180085</p>
                    <p class="text-on-surface-variant text-xs">Ciudad Bogotá</p>
                    <p class="text-on-surface-variant text-xs">Correo: esenciaretro10@gmail.com</p>
                </div>
            </div>

            {{-- Datos de la factura --}}
            <div class="p-6 flex flex-col justify-center">
                <h1 class="text-2xl font-black text-primary tracking-widest uppercase mb-5
                           text-center border-b border-white/10 pb-4">Factura de Venta</h1>
                <div class="space-y-3">
                    <div class="flex items-center gap-3">
                        <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-24 shrink-0">No.</label>
                        <input type="text" id="factura-no" name="factura_no" readonly
                               class="flex-1 bg-surface-container-highest border border-white/10 rounded-lg
                                      px-3 py-2 text-white text-sm font-bold focus:outline-none focus:border-primary transition-all"
                               value="{{ $factura->numero_orden ?? $nextInvoiceNo ?? '' }}">
                    </div>
                    <div class="flex items-center gap-3">
                        <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-24 shrink-0">Fecha</label>
                        <input type="date" id="factura-fecha" name="factura_fecha"
                               class="flex-1 bg-surface-container-highest border border-white/10 rounded-lg
                                      px-3 py-2 text-primary text-sm font-bold focus:outline-none focus:border-primary transition-all"
                               value="{{ $factura->fecha ?? date('Y-m-d') }}">
                    </div>
                </div>
            </div>
        </div>

        {{-- Cliente --}}
        <div class="grid grid-cols-1 md:grid-cols-2 gap-0 border-b border-white/10">
            <div class="p-5 space-y-3 border-b md:border-b-0 md:border-r border-white/10">
                <div class="flex items-center gap-3">
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-24 shrink-0">Señores</label>
                    <input type="text" id="cliente-nombre" name="cliente_nombre"
                           class="flex-1 bg-surface-container-highest border border-white/10 rounded-lg
                                  px-3 py-2 text-white text-sm font-semibold focus:outline-none focus:border-primary transition-all"
                           placeholder="Nombre del cliente" value="{{ $factura->persona ?? '' }}">
                </div>
                <div class="flex items-center gap-3">
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-24 shrink-0">NIT</label>
                    <input type="text" id="cliente-nit" name="cliente_nit"
                           class="flex-1 bg-surface-container-highest border border-white/10 rounded-lg
                                  px-3 py-2 text-white text-sm focus:outline-none focus:border-primary transition-all"
                           placeholder="NIT / Cédula" value="{{ $factura->nit ?? '' }}">
                </div>
                <div class="flex items-center gap-3">
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-24 shrink-0">Dirección</label>
                    <input type="text" id="cliente-direccion" name="cliente_direccion"
                           class="flex-1 bg-surface-container-highest border border-white/10 rounded-lg
                                  px-3 py-2 text-white text-sm focus:outline-none focus:border-primary transition-all"
                           placeholder="Dirección" value="{{ $factura->direccion ?? '' }}">
                </div>
            </div>
            <div class="p-5 space-y-3">
                <div class="flex items-center gap-3">
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-24 shrink-0">Teléfono</label>
                    <input type="tel" id="cliente-telefono" name="cliente_telefono"
                           class="flex-1 bg-surface-container-highest border border-white/10 rounded-lg
                                  px-3 py-2 text-white text-sm font-semibold focus:outline-none focus:border-primary transition-all"
                           placeholder="Teléfono" value="{{ $factura->telefono ?? '' }}">
                </div>
                <div class="flex items-center gap-3">
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-24 shrink-0">Ciudad</label>
                    <input type="text" id="cliente-ciudad" name="cliente_ciudad"
                           class="flex-1 bg-surface-container-highest border border-white/10 rounded-lg
                                  px-3 py-2 text-white text-sm font-semibold focus:outline-none focus:border-primary transition-all"
                           placeholder="Ciudad" value="{{ $factura->ciudad ?? '' }}">
                </div>
            </div>
        </div>

        {{-- ── Tabla de ítems ───────────────────────────────────── --}}

        {{-- Control de cantidad de ítems --}}
        <div class="flex items-center gap-4 px-5 pt-4 pb-2 no-print">
            <span class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">
                Cantidad de ítems:
            </span>
            @php $itemsCount = isset($items) ? count($items) : 0; $itemsCount = $itemsCount > 0 ? $itemsCount : 5; @endphp
            <select id="items-count-selector"
                    onchange="onCantidadItemsChange(this)"
                    aria-label="Seleccionar cantidad de ítems">
                @for($n = 1; $n <= 15; $n++)
                    <option value="{{ $n }}" {{ $n === $itemsCount ? 'selected' : '' }}>{{ $n }}</option>
                @endfor
            </select>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="bg-surface-container-high border-b border-white/10">
                        <th class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant py-3 px-4 text-center w-10">Ítem</th>
                        <th class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant py-3 px-3 text-left">Descripción</th>
                        <th class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant py-3 px-3 text-center w-16">Cant/horas</th>
                        <th class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant py-3 px-3 text-right w-32">Vr. Unitario</th>
                        <th class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant py-3 px-4 text-right w-32">Vr. Bruto</th>
                    </tr>
                </thead>
                <tbody id="items-tabla">
                    @for($i = 1; $i <= 15; $i++)
                    @php
                        $it = $items[$i-1] ?? null;
                        $descVal = $it['desc'] ?? '';
                        $cantVal = $it['cant'] ?? '';
                        $precioVal = $it['precio'] ?? '';
                        $brutoVal = ($cantVal && $precioVal) ? ($cantVal * $precioVal) : 0;
                        $brutoFormatted = $brutoVal > 0 ? '$' . number_format($brutoVal, 0, ',', '.') : '$0';
                        $selectedProductName = '';
                        if (isset($it) && !empty($it['producto_id'])) {
                            $selectedProductName = $it['producto_nombre'] ?? (isset($products) ? ($products->firstWhere('id', $it['producto_id'])?->nombre ?? '') : '');
                        }
                    @endphp
                    <tr class="border-b border-white/5 hover:bg-white/[0.02] transition-colors item-row"
                        data-row="{{ $i }}">
                        {{-- # --}}
                        <td class="py-2 px-4 text-center text-on-surface-variant text-xs font-bold">{{ $i }}</td>

                        {{-- Descripción --}}
                        <td class="py-2 px-3">
                            <div style="display:flex;gap:.5rem;align-items:center">
                                <input list="products-list" class="product-dropdown" data-row="{{ $i }}" placeholder="— Producto —"
                                       style="min-width:140px;padding:.25rem;border-radius:.375rem;background:transparent;color:#fff;border:1px solid rgba(255,255,255,.06)"
                                       value="{{ $selectedProductName }}">
                                <input type="text" name="descripcion_{{ $i }}"
                                       class="item-desc w-full bg-transparent border-b border-transparent
                                              focus:border-white/20 text-white text-xs outline-none py-1 transition-all"
                                       placeholder="{{ $i === 1 ? 'Ej: Alquiler de terraza + sonido' : '' }}"
                                       value="{{ $descVal }}">
                                <input type="hidden" class="item-product-id" name="producto_id_{{ $i }}" value="{{ $it['producto_id'] ?? '' }}">
                                {{-- Identificador persistente de la línea (vacío en líneas nuevas) --}}
                                <input type="hidden" class="item-id" name="item_id_{{ $i }}" value="{{ $it['id'] ?? '' }}">
                            </div>
                        </td>

                        {{-- Cantidad --}}
                        <td class="py-2 px-3">
                            <input type="number" name="cantidad_{{ $i }}" min="0"
                                   class="item-cant w-full bg-transparent border-b border-transparent
                                          focus:border-white/20 text-white text-xs text-center outline-none py-1 transition-all"
                                   placeholder="0" oninput="calcularFila({{ $i }})" value="{{ $cantVal }}">
                        </td>

                        {{-- Vr. Unitario --}}
                        <td class="py-2 px-3">
                            <input type="number" name="vr_unitario_{{ $i }}" min="0" step="0.01"
                                   class="item-precio w-full bg-transparent border-b border-transparent
                                          focus:border-white/20 text-white text-xs text-right outline-none py-1 transition-all"
                                   placeholder="$0" oninput="calcularFila({{ $i }})" value="{{ $precioVal }}">
                        </td>

                        {{-- Vr. Bruto (calculado) --}}
                        <td class="py-2 px-4 text-right">
                            <span id="bruto_{{ $i }}" class="text-white text-xs font-semibold">{{ $brutoFormatted }}</span>
                        </td>
                    </tr>
                    @endfor
                </tbody>
            </table>
            @if(isset($products) && $products->count() > 0)
                <datalist id="products-list">
                    @foreach($products as $p)
                        <option value="{{ $p->nombre }}" data-id="{{ $p->id }}" data-price="{{ $p->precio }}"></option>
                    @endforeach
                </datalist>
                <script>
                    window.PRODUCTS_DATA = {!! isset($products) ? $products->map(fn($x)=>['id'=>$x->id,'nombre'=>$x->nombre,'precio'=>$x->precio])->toJson() : '[]' !!};
                </script>
            @endif
        </div>

        {{-- ── Totales ──────────────────────────────────────────── --}}
        <div class="grid grid-cols-1 md:grid-cols-2 border-t border-white/10">

            {{-- Izq: conteo y valor en letras --}}
            <div class="p-5 space-y-3 border-b md:border-b-0 md:border-r border-white/10">
                <div class="flex items-center gap-3">
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-28 shrink-0">
                        Total Ítems:
                    </label>
                    <span id="total-items-count" class="text-white text-sm font-bold">0</span>
                </div>
                <div class="flex items-start gap-3">
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-28 shrink-0 mt-0.5">
                        Valor en Letras:
                    </label>
                    <span id="valor-letras" class="text-on-surface-variant text-xs italic flex-1">—</span>
                </div>
            </div>

            {{-- Der: resumen financiero --}}
            <div class="p-5 space-y-3">
                <div class="flex justify-between items-center">
                    <span class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Total Bruto</span>
                    <span id="total-bruto" class="text-white text-sm font-bold">$0</span>
                </div>
                <div class="flex justify-between items-center pt-3 border-t border-white/10">
                    <span class="text-sm font-black uppercase tracking-widest text-white">Total a Pagar</span>
                    <span id="total-pagar" class="text-xl font-black text-primary">$0</span>
                </div>
            </div>
        </div>

        {{-- ── Pagos (etapa 05.1): el estado depende de los pagos registrados ── --}}
        @if(isset($factura) && $factura)
            @php $res = $cuenta->resumen(); @endphp
            <div class="border-t border-white/10 p-5 no-print" id="panel-pagos">
                <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                    <div class="flex items-center gap-3">
                        <span class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Estado</span>
                        <span id="estado-alquiler" class="px-3 py-1 rounded-lg text-xs font-black uppercase tracking-widest
                            {{ in_array($cuenta->estado, ['pagado', 'historico_pagado']) ? 'bg-emerald-500/15 text-emerald-300' : ($cuenta->estado === 'parcial' ? 'bg-amber-500/15 text-amber-300' : ($cuenta->estado === 'historico_indeterminado' ? 'bg-slate-500/20 text-slate-200' : 'bg-red-500/15 text-red-300')) }}">{{ $cuenta->etiqueta() }}</span>
                    </div>
                    <div class="flex gap-2">
                        <a href="{{ route('admin.alquiler.pdf', $factura->id) }}" class="flex items-center gap-2 px-4 py-2 rounded-xl border border-white/10 text-slate-300 hover:bg-white/5 hover:text-white transition-all text-xs font-bold uppercase tracking-widest">
                            <span class="material-symbols-outlined text-sm">picture_as_pdf</span> Descargar PDF
                        </a>
                    </div>
                </div>
                @if($cuenta->aviso)
                    <div class="mb-4 p-3 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-200 text-xs" role="note">{{ $cuenta->aviso }}</div>
                @endif
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3 mb-4">
                    <div class="p-3 rounded-xl bg-surface-container-highest border border-white/5">
                        <p class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Total</p>
                        <p class="text-lg font-black text-white" id="cuenta-total">{{ \App\Support\Dinero::formato($cuenta->total) }}</p>
                    </div>
                    <div class="p-3 rounded-xl bg-surface-container-highest border border-white/5">
                        <p class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Pagado</p>
                        <p class="text-lg font-black text-emerald-300" id="cuenta-pagado">{{ \App\Support\Dinero::formato($cuenta->pagado) }}</p>
                    </div>
                    <div class="p-3 rounded-xl bg-surface-container-highest border border-white/5">
                        <p class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Saldo pendiente</p>
                        <p class="text-lg font-black text-primary" id="cuenta-saldo" data-saldo="{{ $res['saldo'] ?? '' }}">{{ $cuenta->saldo() === null ? 'No determinable' : \App\Support\Dinero::formato($cuenta->saldo()) }}</p>
                    </div>
                </div>

                {{-- Historial de pagos --}}
                <p class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant mb-2">Historial de pagos</p>
                @if($factura->pagosAlquiler->count())
                    <div class="overflow-x-auto mb-4">
                        <table class="w-full text-xs">
                            <thead>
                                <tr class="border-b border-white/10 text-[10px] uppercase tracking-widest text-on-surface-variant">
                                    <th class="py-2 px-2 text-left">Fecha y hora</th><th class="py-2 px-2 text-left">Método</th>
                                    <th class="py-2 px-2 text-left">Recibido por</th><th class="py-2 px-2 text-left">Referencia</th><th class="py-2 px-2 text-right">Valor</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-white/5 text-slate-300">
                                @foreach($factura->pagosAlquiler as $pago)
                                    <tr>
                                        <td class="py-2 px-2">{{ $pago->recibido_at?->format('d/m/Y H:i') }}</td>
                                        <td class="py-2 px-2">{{ $metodosPago[$pago->metodo] ?? $pago->metodo }}</td>
                                        <td class="py-2 px-2">{{ $pago->usuario?->name ?? 'No disponible' }}</td>
                                        <td class="py-2 px-2">{{ $pago->referencia ?: '—' }}</td>
                                        <td class="py-2 px-2 text-right text-white font-semibold">{{ \App\Support\Dinero::formato(\App\Support\Dinero::desdeBaseDeDatos($pago->valor)) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @else
                    <p class="text-xs text-slate-400 mb-4">No hay pagos registrados.</p>
                @endif
                @if($factura->metodosPago->count())
                    <p class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant mb-1">Medios registrados antes del registro individual de pagos (informativo)</p>
                    <ul class="text-xs text-slate-400 mb-4">
                        @foreach($factura->metodosPago as $m)
                            <li>{{ $m->metodo ?: 'Sin método' }}: {{ $m->valor === null ? 'sin valor registrado' : \App\Support\Dinero::formato(\App\Support\Dinero::desdeBaseDeDatos($m->valor)) }}</li>
                        @endforeach
                    </ul>
                @endif

                {{-- Registrar abono --}}
                @if($cuenta->aceptaPagos())
                    <div class="p-4 rounded-xl border border-primary/20 bg-primary/5">
                        <p class="text-[10px] font-black uppercase tracking-widest text-primary mb-3">Registrar {{ $cuenta->pagado > 0 ? 'abono' : 'anticipo o pago' }}</p>
                        <div class="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
                            <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Método
                                <select id="pago-metodo" class="mt-1 w-full bg-surface-container-highest border border-white/10 rounded-lg px-3 py-2 text-primary text-xs font-bold">
                                    @foreach($metodosPago as $clave => $etiqueta)
                                        <option value="{{ $clave }}">{{ $etiqueta }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Valor
                                <input type="number" id="pago-valor" min="0.01" step="0.01" max="{{ $res['saldo'] }}" placeholder="{{ $res['saldo'] }}"
                                       class="mt-1 w-full bg-surface-container-highest border border-white/10 rounded-lg px-3 py-2 text-white text-sm">
                            </label>
                            <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Referencia (opcional)
                                <input type="text" id="pago-referencia" maxlength="255" placeholder="Comprobante, observación..."
                                       class="mt-1 w-full bg-surface-container-highest border border-white/10 rounded-lg px-3 py-2 text-white text-sm">
                            </label>
                            <button type="button" id="btn-registrar-pago" onclick="registrarPago()"
                                    class="flex items-center justify-center gap-2 px-4 py-2.5 rounded-xl bg-primary text-on-primary text-xs font-black uppercase tracking-widest hover:scale-95 transition-all">
                                <span class="material-symbols-outlined text-base">payments</span> Registrar pago
                            </button>
                        </div>
                        <p class="text-[11px] text-slate-400 mt-2">Se registra con la fecha y hora actual y tu usuario. No puede superar el saldo pendiente. Para un pago mixto, registra un pago por cada método.</p>
                    </div>
                @endif
                @if($cuenta->bloqueaCambiosFinancieros())
                    <p class="text-[11px] text-amber-300 mt-3">{{ $cuenta->motivoBloqueo() }} Las cantidades, precios y productos no se pueden modificar (corrección formal en la etapa 05.4); sí los datos del cliente, descripciones y observaciones.</p>
                @endif
            </div>
        @else
            {{-- Anticipo opcional al crear: sin anticipo el alquiler queda Pendiente --}}
            <div class="border-t border-white/10 p-5 no-print" id="panel-anticipo">
                <p class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant mb-3">Anticipo (opcional)</p>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Método
                        <select id="anticipo-metodo" class="mt-1 w-full bg-surface-container-highest border border-white/10 rounded-lg px-3 py-2 text-primary text-xs font-bold">
                            @foreach($metodosPago as $clave => $etiqueta)
                                <option value="{{ $clave }}">{{ $etiqueta }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Valor recibido
                        <input type="number" id="anticipo-valor" min="0" step="0.01" placeholder="0"
                               class="mt-1 w-full bg-surface-container-highest border border-white/10 rounded-lg px-3 py-2 text-white text-sm">
                    </label>
                    <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant">Referencia (opcional)
                        <input type="text" id="anticipo-referencia" maxlength="255"
                               class="mt-1 w-full bg-surface-container-highest border border-white/10 rounded-lg px-3 py-2 text-white text-sm">
                    </label>
                </div>
                <p class="text-[11px] text-slate-400 mt-2">El estado se calcula con los pagos: sin anticipo queda <strong>Pendiente</strong>; con anticipo, <strong>Parcialmente pagado</strong> o <strong>Pagado</strong> si cubre el total.</p>
            </div>
        @endif
        {{-- ── Observaciones ────────────────────────────────────── --}}
        <div class="border-t border-white/10 p-5">
            <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant block mb-2">
                Observaciones:
            </label>
            <textarea id="observaciones" name="observaciones" rows="2"
                      class="w-full bg-surface-container-highest border border-white/10 rounded-xl
                             px-4 py-3 text-white text-sm focus:outline-none focus:border-primary transition-all resize-none"
                      placeholder="Observaciones del evento...">{{ $factura->observaciones ?? '' }}</textarea>
        </div>

        {{-- ── Orden de compra ──────────────────────────────────── --}}
        <div class="border-t border-white/10 p-5">
            <div class="flex items-center gap-3">
                <label class="text-[10px] font-black uppercase tracking-widest text-on-surface-variant w-36 shrink-0">
                    Orden de compra / pedido:
                </label>
                <input type="text" id="orden-compra" name="orden_compra"
                       class="flex-1 bg-surface-container-highest border border-white/10 rounded-lg
                              px-3 py-2 text-white text-sm focus:outline-none focus:border-primary transition-all"
                       placeholder="" value="{{ $factura->orden_compra ?? '' }}">
            </div>
        </div>

        {{-- ── Botones de acción ────────────────────────────────── --}}
        <div class="border-t border-white/10 p-5 flex flex-wrap gap-3 justify-end no-print">
            <button type="button" onclick="limpiarFormulario()"
                    class="flex items-center gap-2 px-5 py-3 rounded-xl border border-white/10 text-slate-400
                           hover:bg-white/5 hover:text-white transition-all text-xs font-black uppercase tracking-widest">
                <span class="material-symbols-outlined text-base">delete_sweep</span> Limpiar
            </button>
            @if(isset($factura) && $factura)
                <button type="button" id="btn-editar" onclick="guardarFactura()"
                        class="flex items-center gap-2 px-5 py-3 rounded-xl bg-amber-600 border border-amber-700
                               text-white hover:bg-amber-500 hover:text-on-primary transition-all text-xs font-black uppercase tracking-widest">
                    <span class="material-symbols-outlined text-base">edit</span> Editar
                </button>
            @else
                <button type="button" id="btn-guardar" onclick="guardarFactura()"
                        class="flex items-center gap-2 px-5 py-3 rounded-xl bg-surface-container-highest border border-white/10
                               text-white hover:bg-primary hover:text-on-primary transition-all text-xs font-black uppercase tracking-widest">
                    <span class="material-symbols-outlined text-base">save</span> Guardar
                </button>
            @endif
            @if(isset($factura) && $factura)
                <a href="{{ route('admin.alquiler.pdf', $factura->id) }}"
                   class="flex items-center gap-2 px-5 py-3 rounded-xl border border-white/10 text-slate-300 hover:bg-white/5 hover:text-white transition-all text-xs font-black uppercase tracking-widest">
                    <span class="material-symbols-outlined text-base">picture_as_pdf</span> PDF
                </a>
            @endif
            <button type="button" onclick="imprimirFactura()"
                    class="flex items-center gap-2 px-5 py-3 rounded-xl bg-gradient-to-br from-primary to-primary-container
                           text-on-primary-container font-black uppercase tracking-widest text-xs
                           hover:scale-95 transition-all shadow-lg shadow-primary/20">
                <span class="material-symbols-outlined text-base">print</span> Imprimir Factura
            </button>
        </div>

    </div>{{-- /factura-alquiler --}}

</div>{{-- /page --}}
@endsection

{{-- JS dedicado a esta vista --}}
@push('scripts')
    @vite('resources/js/alquiler.js')
    <script>
        window.ALQUILER_URLS = {
            store: @json(route('admin.alquiler.store')),
            update: @json(route('admin.alquiler.update')),
            list: @json(route('admin.alquiler.list')),
            @if(isset($factura) && $factura)
            pagos: @json(route('admin.alquiler.pagos', $factura->id)),
            imprimir: @json(route('admin.alquiler.imprimir', $factura->id)),
            @endif
        };
    </script>
    @if(isset($factura) && $factura)
        <script>
            window.ALQUILER_EDITING = true;
            window.ALQUILER_FACTURA_ID = '{{ $factura->id }}';
        </script>
    @endif
@endpush
