{{-- Fase 06: secciones del pedido en parciales; las devuelve también GET pedido/secciones (actualización parcial) --}}
            <div id="pedido-summary" class="bg-surface-container-low rounded-2xl p-8 border border-white/5 group">
                <h4 class="text-xl font-bold text-white mb-6 flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary">receipt_long</span>
                    Resumen
                </h4>
                <div class="space-y-4 text-sm mb-6">
                    @include('pedido.partials.resumen-descuentos', ['resumenDescuentos' => $resumenDescuentos ?? null])
                    <div class="flex justify-between text-on-surface-variant">
                        <span>Subtotal</span>
                        <span class="font-bold text-white">${{ number_format($total, 0, ',', '.') }}</span>
                    </div>
                </div>
                <div class="pt-6 border-t border-white/5 flex justify-between items-center @if(!$isMesero) mb-6 @endif">
                    <span class="text-lg font-bold text-on-surface">Total</span>
                    <span class="text-3xl font-black text-primary">${{ number_format($total, 0, ',', '.') }}</span>
                </div>
                @if(!$isMesero)
                <button onclick="window.location.href='{{ route('admin.checkout', ['id' => $mesaId]) }}'" class="w-full py-4 rounded-xl bg-primary text-on-primary font-bold shadow-lg shadow-primary/20 hover:scale-[0.98] transition-all">
                    Cobrar Mesa
                </button>
                @else
                <div class="mt-4 p-3 rounded-xl bg-white/5 border border-white/5 text-center">
                    <span class="text-xs text-slate-400 font-medium">Cobro gestionado por Administración / Caja</span>
                </div>
                @endif
            </div>
