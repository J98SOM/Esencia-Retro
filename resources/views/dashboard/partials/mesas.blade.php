{{-- Fase 06: cuadrícula de mesas del dashboard en un parcial; la devuelve también GET dashboard/mesas (actualización parcial) --}}
            <div id="dashboard-mesas-grid" class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4 gap-4 max-h-[600px] overflow-y-auto pr-2 custom-scrollbar">
                @foreach($mesas as $m)
                    @php
                        $isOccupied = $m->latestFactura && ! \App\Support\EstadoFactura::esPagada($m->latestFactura->estatus);
                    @endphp
                    @if($isOccupied)
                        <div class="bg-surface-container/60 backdrop-blur-md p-5 rounded-2xl border border-white/10 hover:border-primary/30 transition-all duration-300 hover:-translate-y-1 shadow-lg group active-glow">
                            <div class="flex justify-between items-center mb-4">
                                <span class="text-lg font-bold text-white">{{ $m->nombre }}</span>
                                <div class="flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold tracking-wider uppercase bg-primary/10 text-primary border border-primary/20">
                                    <span class="w-1.5 h-1.5 rounded-full bg-primary shadow-[0_0_8px_rgba(234,188,78,0.5)]"></span>
                                    Ocupada
                                </div>
                            </div>
                            <div class="flex items-center gap-2 text-on-surface-variant/80 my-3">
                                <span class="material-symbols-outlined text-base">group</span>
                                <span class="text-xs font-medium">{{ $m->capacidad ?? '-' }} personas</span>
                            </div>
                            <div class="mt-4 pt-4 border-t border-white/5 flex justify-between items-center gap-2">
                                <span class="text-sm font-bold text-white">${{ number_format($m->latestFactura->monto_total ?? 0, 2) }}</span>
                                <div class="flex gap-2">
                                    @if($activeCaja)
                                        <a href="{{ route('admin.pedido', ['id' => $m->id]) }}" class="p-2 bg-primary/10 hover:bg-primary text-primary hover:text-white rounded-xl transition-all flex items-center justify-center shadow-sm" title="Ver pedido">
                                    @else
                                        <a href="javascript:void(0)" onclick="openModal('modal-caja-cerrada-alerta')" class="p-2 bg-primary/10 hover:bg-primary text-primary hover:text-white rounded-xl transition-all flex items-center justify-center shadow-sm" title="Ver pedido">
                                    @endif
                                        <span class="material-symbols-outlined text-sm">visibility</span>
                                    </a>
                                </div>
                            </div>
                        </div>
                    @else
                        <div class="bg-surface-container/60 backdrop-blur-md p-5 rounded-2xl border border-white/10 hover:border-secondary/30 transition-all duration-300 hover:-translate-y-1 shadow-lg group">
                            <div class="flex justify-between items-center mb-4">
                                <span class="text-lg font-bold text-white">{{ $m->nombre }}</span>
                                <div class="flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold tracking-wider uppercase bg-secondary/10 text-secondary border border-secondary/20">
                                    <span class="w-1.5 h-1.5 rounded-full bg-secondary"></span>
                                    Libre
                                </div>
                            </div>
                            <div class="flex items-center gap-2 text-on-surface-variant/80 my-3">
                                <span class="material-symbols-outlined text-base">group</span>
                                <span class="text-xs font-medium">{{ $m->capacidad ?? '-' }} personas</span>
                            </div>
                            <div class="mt-4 pt-4 border-t border-white/5">
                                                               @if($activeCaja)
                                    <a href="{{ route('admin.pedido', ['id' => $m->id]) }}" class="w-full text-xs font-bold py-2 px-3 rounded-xl border border-secondary/20 text-secondary hover:bg-secondary hover:text-white text-center block transition-all shadow-sm">ASIGNAR / PEDIDO</a>
                                @else
                                    <a href="javascript:void(0)" onclick="openModal('modal-caja-cerrada-alerta')" class="w-full text-xs font-bold py-2 px-3 rounded-xl border border-secondary/20 text-secondary hover:bg-secondary hover:text-white text-center block transition-all shadow-sm">ASIGNAR / PEDIDO</a>
                                @endif
                            </div>
                        </div>
                    @endif
                @endforeach

                @can('mesas.administrar')
                <div onclick="window.location.href='{{ route('admin.mesas') }}'" class="bg-surface-container-low border border-white/5 rounded-xl flex flex-col items-center justify-center p-6 border-dashed border-2 hover:border-primary/50 transition-all cursor-pointer">
                    <span class="material-symbols-outlined text-3xl text-primary/50">add_circle</span>
                    <span class="text-[10px] font-bold uppercase tracking-widest text-primary/50 mt-2">Nueva Mesa</span>
                </div>
                @endcan
            </div>
