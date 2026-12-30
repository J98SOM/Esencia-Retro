{{-- Lista de mesas libres del modal «Nueva orden» (etapa 05.4: se carga al abrir el modal, no en cada página). --}}
@foreach($freeMesas as $m)
    @if($hasActiveCaja)
        <a href="{{ route('admin.pedido', ['id' => $m->id]) }}" class="flex items-center justify-between p-4 rounded-xl border border-white/5 transition-all bg-surface hover:bg-surface-container-highest hover:border-primary/50 group">
    @else
        <a href="javascript:void(0)" onclick="openModal('modal-caja-cerrada-alerta')" class="flex items-center justify-between p-4 rounded-xl border border-white/5 transition-all bg-surface hover:bg-surface-container-highest hover:border-primary/50 group">
    @endif
        <div class="flex items-center gap-4">
            <div class="w-10 h-10 rounded-lg bg-emerald-500/10 text-emerald-400 flex items-center justify-center">
                <span class="material-symbols-outlined">restaurant</span>
            </div>
            <div>
                <p class="font-bold text-white group-hover:text-primary transition-colors">{{ $m->nombre }}</p>
                <p class="text-[10px] text-slate-500 uppercase tracking-widest">Capacidad: {{ $m->capacidad }} pax</p>
            </div>
        </div>
    </a>
@endforeach
