{{--
    Lista de pedidos de cocina. $pedidos viene de App\Support\Cocina\PedidosCocina::presentar(),
    la misma representación que devuelve GET /api/kitchen/orders (web y API coinciden).
--}}
@php
    $etiquetas = [
        'pendiente' => ['Pendientes', 'text-amber-400 bg-amber-400/10 border-amber-400/20', 'border-l-4 border-l-amber-500/80', 'schedule'],
        'en preparacion' => ['En preparación', 'text-cyan-400 bg-cyan-400/10 border-cyan-400/20', 'border-l-4 border-l-cyan-500/80', 'skillet'],
        'entregado' => ['Entregados', 'text-emerald-400 bg-emerald-500/10 border-emerald-500/20', 'border-l-4 border-l-emerald-500/80', 'check_circle'],
    ];
    $hora = fn (?string $iso) => $iso ? \Illuminate\Support\Carbon::parse($iso)->timezone(config('app.timezone'))->format('h:i A') : '';
@endphp
@forelse($pedidos as $o)
    @php
        $porEstado = collect($o['items'])->groupBy('estatus');
    @endphp
    <div class="cocina-pedido rounded-2xl bg-surface-container-low border border-white/5 shadow-2xl overflow-hidden flex flex-col transition-all duration-300 hover:border-white/10 hover:shadow-primary/5"
         data-factura="{{ $o['id'] }}" data-version="{{ $o['version'] }}">
        <!-- Header: Order Info -->
        <div class="p-6 border-b border-white/5 bg-surface-container-high/40 flex justify-between items-center gap-3">
            <div>
                <div class="flex items-center gap-3 mb-1.5 flex-wrap">
                    <span class="bg-primary/20 text-primary px-2.5 py-0.5 rounded-lg text-[10px] font-black uppercase tracking-widest">Pedido #{{ $o['id'] }}</span>
                    @if($o['numero_orden'])
                        <span class="bg-white/10 text-white px-2.5 py-0.5 rounded-lg text-[10px] font-black uppercase tracking-widest">Orden #{{ $o['numero_orden'] }}</span>
                    @endif
                    <span class="text-xs text-slate-400 font-bold flex items-center gap-1">
                        <span class="material-symbols-outlined text-sm">schedule</span>
                        {{ $hora($o['created_at']) }}
                    </span>
                </div>
                <h2 class="text-xl font-black text-white">{{ $o['table'] }}</h2>
                <p class="text-[11px] text-slate-400 font-bold mt-1" data-campo="resumen">
                    {{ count($porEstado->get('pendiente', [])) }} pendiente(s) ·
                    {{ count($porEstado->get('en preparacion', [])) }} en preparación ·
                    {{ count($porEstado->get('entregado', [])) }} entregado(s)
                </p>
            </div>
            <div class="w-12 h-12 rounded-xl bg-surface-container-highest flex items-center justify-center shadow-inner flex-shrink-0">
                <span class="material-symbols-outlined text-primary">restaurant</span>
            </div>
        </div>

        <!-- Body: Items por estado -->
        <div class="p-6 flex-1 flex flex-col gap-5">
            @foreach($etiquetas as $estado => [$titulo, $statusColor, $statusBorder, $statusIcon])
                @continue(! $porEstado->has($estado))
                <div class="flex flex-col gap-3" data-grupo="{{ $estado }}">
                    <p class="text-[10px] font-black uppercase tracking-widest {{ explode(' ', $statusColor)[0] }}">{{ $titulo }}</p>
                    @foreach($porEstado->get($estado) as $p)
                        <div class="cocina-item flex flex-col gap-4 p-5 rounded-xl bg-surface-container-lowest border-y border-r border-white/5 shadow-md transition-all duration-300 {{ $statusBorder }}"
                             data-item="{{ $p['item_id'] }}" data-estatus="{{ $p['estatus'] }}">
                            <!-- Item Info & Current Status -->
                            <div class="flex justify-between items-start gap-3">
                                <div class="flex items-start gap-3 min-w-0">
                                    <div class="min-w-8 h-8 px-1.5 rounded-lg bg-white/5 flex items-center justify-center font-black text-sm text-primary shadow-inner flex-shrink-0">
                                        {{ $p['cantidad'] }}x
                                    </div>
                                    <div class="min-w-0">
                                        <span class="font-bold text-white text-base tracking-tight break-words">{{ $p['nombre'] }}</span>
                                        @if($p['es_petaco'])
                                            <span class="ml-1 px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-amber-500/20 text-amber-400 border border-amber-500/30">Petaco</span>
                                        @endif
                                        @if($p['agregado_despues'])
                                            <p class="mt-1 inline-flex items-center gap-1 px-2 py-0.5 rounded-md text-[10px] font-black uppercase tracking-wider bg-fuchsia-500/15 text-fuchsia-300 border border-fuchsia-500/30" data-campo="agregado">
                                                <span class="material-symbols-outlined text-[12px]">fiber_new</span>
                                                Agregado {{ $hora($p['agregado_at']) }}
                                            </p>
                                        @endif
                                    </div>
                                </div>
                                <div class="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full border text-[9px] font-black uppercase tracking-widest flex-shrink-0 {{ $statusColor }}">
                                    <span class="material-symbols-outlined text-[12px]">{{ $statusIcon }}</span>
                                    {{ $p['estatus'] }}
                                </div>
                            </div>

                            @if($p['es_petaco'])
                                {{-- Composición del petaco: bebidas, cantidad por petaco y total a preparar --}}
                                <div class="rounded-lg bg-amber-500/5 border border-amber-500/20 p-3 text-sm" data-campo="petaco">
                                    <p class="text-xs font-black text-amber-300 mb-2">{{ $p['cantidad'] }} {{ $p['cantidad'] === 1 ? 'petaco' : 'petacos' }}</p>
                                    @if(count($p['componentes']) === 0)
                                        <p class="text-xs text-error font-bold">Sin bebidas registradas: confirma la composición con el mesero.</p>
                                    @else
                                        <ul class="space-y-1">
                                            @foreach($p['componentes'] as $c)
                                                <li class="flex justify-between gap-3 text-slate-200" data-componente="{{ $c['id'] }}">
                                                    <span><span class="font-bold">{{ $c['cantidad_por_petaco'] }}</span> {{ $c['nombre'] }} por petaco</span>
                                                    <span class="font-black text-white whitespace-nowrap">Total: {{ $c['total'] }}</span>
                                                </li>
                                            @endforeach
                                        </ul>
                                    @endif
                                </div>
                            @endif

                            <!-- Action Buttons -->
                            <div class="flex gap-2 pt-3 border-t border-white/5">
                                @if($p['estatus'] === 'pendiente')
                                <form method="POST" action="{{ route('admin.cocina.item.status', ['id' => $p['item_id']]) }}" class="cocina-estado-form flex-1">
                                    @csrf
                                    <input type="hidden" name="estatus" value="en preparacion">
                                    <input type="hidden" name="cantidad_esperada" value="{{ $p['cantidad'] }}">
                                    <button type="submit" class="w-full flex items-center justify-center gap-1.5 py-2.5 rounded-lg bg-cyan-500/10 text-cyan-400 border border-cyan-500/20 hover:bg-cyan-500 hover:text-on-primary transition-all hover:scale-[1.02] active:scale-[0.98] text-xs font-bold shadow-sm">
                                        <span class="material-symbols-outlined text-[16px]">skillet</span> Preparar
                                    </button>
                                </form>
                                @endif

                                @if($p['estatus'] !== 'entregado')
                                <form method="POST" action="{{ route('admin.cocina.item.status', ['id' => $p['item_id']]) }}" class="cocina-estado-form flex-1">
                                    @csrf
                                    <input type="hidden" name="estatus" value="entregado">
                                    <input type="hidden" name="cantidad_esperada" value="{{ $p['cantidad'] }}">
                                    <button type="submit" class="w-full flex items-center justify-center gap-1.5 py-2.5 rounded-lg bg-emerald-500/10 text-emerald-400 border border-emerald-500/20 hover:bg-emerald-500 hover:text-on-primary transition-all hover:scale-[1.02] active:scale-[0.98] text-xs font-bold shadow-sm">
                                        <span class="material-symbols-outlined text-[16px]">done_all</span> Entregado
                                    </button>
                                </form>
                                @endif

                                @if($p['estatus'] === 'entregado')
                                <div class="flex-1 text-center py-2.5 text-xs font-bold text-slate-500 bg-white/5 rounded-lg border border-white/5 select-none">
                                    Completado
                                </div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endforeach
        </div>
    </div>
@empty
    <div class="col-span-full py-12 flex flex-col items-center justify-center glass-card rounded-2xl border border-white/5">
        <span class="material-symbols-outlined text-6xl text-slate-600 mb-4">restaurant</span>
        <p class="text-lg text-slate-400 font-medium">No hay pedidos pendientes en cocina.</p>
    </div>
@endforelse
