@extends('layouts.admin')

@section('title','Cocina - Pedidos')

@section('content')
<div class="p-8 max-w-[1600px] mx-auto">
    <div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
            <h1 class="text-3xl font-black text-white tracking-tight mb-2">Cocina — Pedidos</h1>
            <p class="text-sm text-slate-400 font-medium">Gestiona la preparación de cada producto por mesa.</p>
        </div>
        <div>
            <button onclick="if(typeof window.playNotificationSound === 'function') { window.playNotificationSound(); }" class="px-5 py-3 rounded-xl bg-primary/10 text-primary border border-primary/20 hover:bg-primary/20 hover:scale-[1.02] active:scale-[0.98] transition-all flex items-center gap-2 font-bold text-xs uppercase tracking-wider shadow-sm">
                <span class="material-symbols-outlined text-base">volume_up</span> Probar Sonido
            </button>
        </div>
    </div>

    @if(session('success'))
        <div class="mb-6 bg-emerald-500/10 border border-emerald-500/20 text-emerald-400 px-4 py-3 rounded-xl flex items-center gap-3">
            <span class="material-symbols-outlined">check_circle</span>
            <p class="font-bold text-sm">{{ session('success') }}</p>
        </div>
    @endif
    @if(session('error'))
        <div class="mb-6 bg-error/10 border border-error/30 text-red-300 px-4 py-3 rounded-xl flex items-center gap-3" role="alert">
            <span class="material-symbols-outlined">error</span>
            <p class="font-bold text-sm">{{ session('error') }}</p>
        </div>
    @endif

    {{-- Lista de pedidos: se actualiza en tiempo real (Echo) o, si no hay conexión en
         tiempo real, cada 30 s con la pestaña visible (resources/js/pages/cocina.js) --}}
    <div id="kitchen-list" data-version="{{ $marca }}" class="grid grid-cols-1 lg:grid-cols-2 xl:grid-cols-3 gap-6">
        @include('cocina.partials.list')
    </div>
</div>

@push('scripts')
    @vite('resources/js/pages/cocina.js')
@endpush
@endsection
