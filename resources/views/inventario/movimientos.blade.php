@extends('layouts.admin')

@section('title', 'Esencia Retro - Movimientos de inventario')

@section('content')
@php
    $tipos = [
        'venta' => 'Venta', 'devolucion' => 'Devolución', 'entrada' => 'Entrada', 'salida' => 'Salida',
        'correccion' => 'Corrección por conteo', 'stock_inicial' => 'Stock inicial', 'saldo_inicial' => 'Saldo inicial',
    ];
@endphp
<header class="h-20 flex items-center justify-between px-8 bg-surface-container-low/50 backdrop-blur-md">
    <div>
        <h2 class="text-2xl font-extrabold text-on-surface tracking-tight">Historial de {{ $insumo->nombre }}</h2>
        <p class="text-sm text-on-surface-variant font-medium">
            Stock actual: {{ $insumo->stock_inicial }} {{ $insumo->unidad_medida }}
            @if($insumo->producto) · Producto: {{ $insumo->producto->nombre }}@endif
            @if($insumo->estaArchivado()) · <span class="text-error font-bold">Archivado</span>@endif
        </p>
    </div>
    <a href="{{ route('admin.inventario') }}" class="text-sm font-bold text-primary bg-primary/10 hover:bg-primary hover:text-on-primary px-4 py-2 rounded-xl transition-all">Volver al inventario</a>
</header>

<div class="p-8">
    <div class="bg-surface-container-low rounded-2xl overflow-hidden border border-white/5">
        <table class="w-full text-left border-collapse text-sm">
            <thead>
                <tr class="text-[10px] font-bold uppercase tracking-widest text-outline">
                    <th class="px-4 py-3">Fecha</th>
                    <th class="px-4 py-3">Tipo</th>
                    <th class="px-4 py-3 text-right">Anterior</th>
                    <th class="px-4 py-3 text-right">Movimiento</th>
                    <th class="px-4 py-3 text-right">Resultante</th>
                    <th class="px-4 py-3">Motivo</th>
                    <th class="px-4 py-3">Referencia</th>
                    <th class="px-4 py-3">Usuario</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-white/5">
                @forelse($movimientos as $m)
                    <tr>
                        <td class="px-4 py-3 font-mono text-xs">{{ \Carbon\Carbon::parse($m->created_at)->format('d/m/Y H:i:s') }}</td>
                        <td class="px-4 py-3">{{ $tipos[$m->tipo] ?? ($m->tipo ?: '—') }}</td>
                        <td class="px-4 py-3 text-right font-mono">{{ $m->stock_anterior ?? '—' }}</td>
                        <td class="px-4 py-3 text-right font-mono {{ $m->cantidad < 0 ? 'text-error' : 'text-secondary-fixed-dim' }}">{{ $m->cantidad > 0 ? '+' : '' }}{{ $m->cantidad }}</td>
                        <td class="px-4 py-3 text-right font-mono">{{ $m->stock_resultante ?? '—' }}</td>
                        <td class="px-4 py-3">{{ $m->motivo }}@if($m->detalle)<div class="text-xs text-on-surface-variant">{{ $m->detalle }}</div>@endif</td>
                        <td class="px-4 py-3 text-xs text-on-surface-variant">@if($m->factura_id)Factura #{{ $m->factura_id }}@else — @endif</td>
                        <td class="px-4 py-3 text-xs">{{ $m->usuario ?? 'Sistema' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-4 py-6 text-center text-on-surface-variant">Sin movimientos registrados.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="text-xs text-on-surface-variant mt-4">Se muestran los 300 movimientos más recientes. "Saldo inicial" es el stock que existía cuando se activó el registro de movimientos; no corresponde a una entrada nueva.</p>
</div>
@endsection
