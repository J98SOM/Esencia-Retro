{{-- Fase 06: sección de Mesas en un parcial; la devuelve también GET mesas/secciones (actualización parcial) --}}
    <div id="mesas-grid" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6">
        @foreach($mesas as $m)
            @php
                $isOccupied = $m->latestFactura && ! \App\Support\EstadoFactura::esPagada($m->latestFactura->estatus);
                $status = $isOccupied ? 'ocupada' : 'libre';
            @endphp
            <div class="mesa-card-item group relative {{ $isOccupied ? 'bg-surface-container-highest' : 'bg-surface-container-low' }} rounded-3xl p-6 border border-white/5 overflow-hidden transition-all duration-300 hover:shadow-2xl hover:shadow-primary/10" data-status="{{ $status }}" data-nombre="{{ strtolower($m->nombre) }}">
                <div class="flex justify-between items-start mb-8">
                    <div>
                        <span class="text-slate-500 font-['Inter'] uppercase tracking-widest text-[10px] block mb-1">Zona General</span>
                        <h3 class="text-3xl font-black text-white flex items-center gap-2">
                            <span>{{ $m->nombre }}</span>
                            @if($m->es_admin)
                                <span class="px-2 py-0.5 bg-red-500/20 text-red-400 rounded text-xs uppercase tracking-wider font-extrabold">Admin</span>
                            @endif
                        </h3>
                    </div>
                    @if($isOccupied)
                        <div class="px-3 py-1 bg-primary/20 rounded-lg"><span class="text-[10px] font-black text-primary uppercase tracking-widest">Ocupada</span></div>
                    @else
                        <div class="px-3 py-1 bg-emerald-500/10 rounded-lg"><span class="text-[10px] font-black text-emerald-400 uppercase tracking-widest">Libre</span></div>
                    @endif
                </div>
                <div class="space-y-4">
                    <div class="flex justify-between items-end">
                        <div class="text-on-surface-variant">
                            <p class="text-[10px] uppercase tracking-widest font-bold">Capacidad</p>
                            <p class="text-2xl font-bold text-primary">{{ $m->capacidad ?? '-' }} pax</p>
                        </div>
                    </div>
                    <div class="pt-4 border-t border-white/5 flex gap-2">
                        @if($m->es_admin && !empty($m->password))
                            @if($activeCaja)
                                <button onclick="openPasswordModal({{ $m->id }}, '{{ route('admin.pedido', ['id' => $m->id]) }}')" class="flex-1 py-2 bg-white/5 hover:bg-white/10 rounded-lg text-center text-[10px] font-bold uppercase tracking-widest block transition-colors w-full">Detalles</button>
                            @else
                                <button type="button" onclick="openModal('modal-caja-cerrada-alerta')" class="flex-1 py-2 bg-white/5 hover:bg-white/10 rounded-lg text-center text-[10px] font-bold uppercase tracking-widest block transition-colors w-full">Detalles</button>
                            @endif
                        @else
                            @if($activeCaja)
                                <a href="{{ route('admin.pedido', ['id' => $m->id]) }}" class="flex-1 py-2 bg-white/5 hover:bg-white/10 rounded-lg text-center text-[10px] font-bold uppercase tracking-widest block transition-colors">Detalles</a>
                            @else
                                <button type="button" onclick="openModal('modal-caja-cerrada-alerta')" class="flex-1 py-2 bg-white/5 hover:bg-white/10 rounded-lg text-center text-[10px] font-bold uppercase tracking-widest block transition-colors w-full">Detalles</button>
                            @endif
                        @endif
                        @can('mesas.administrar')
                        <form method="POST" action="{{ route('admin.mesas.delete', ['id' => $m->id]) }}" data-confirmar-titulo="Eliminar mesa" data-confirmar-boton="Eliminar" data-confirmar="¿Eliminar la mesa {{ $m->nombre }}? Si tiene facturas anteriores se archivará para conservar su historial. Con un pedido pendiente no se puede eliminar.">
                            @csrf
                            <button type="submit" class="w-full py-2 bg-primary/10 text-primary hover:bg-primary/20 rounded-lg text-[10px] font-bold uppercase tracking-widest transition-colors">Eliminar</button>
                        </form>
                        @endcan
                    </div>
                </div>
            </div>
        @endforeach
    </div>
