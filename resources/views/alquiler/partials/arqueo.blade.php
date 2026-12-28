{{-- Arqueo de un turno (importes en centavos, ver App\Support\Caja\Arqueo). --}}
@php
    $fmt = fn ($v) => $v === null ? 'No disponible' : \App\Support\Dinero::formato((int) $v);
    $filas = [
        ['Monto inicial', 'monto_inicial', false],
        ['Efectivo recibido', 'efectivo_recibido', false],
        ['Cambio entregado', 'cambio_entregado', false],
        ['Ventas netas en efectivo', 'ventas_netas_efectivo', true],
        ['Ventas por tarjeta', 'ventas_tarjeta', true],
        ['Ventas por QR', 'ventas_qr', true],
        ['Efectivo esperado en caja', 'efectivo_esperado', true],
        ['Efectivo contado al cierre', 'efectivo_contado', false],
        ['Diferencia de caja', 'diferencia', true],
    ];
@endphp
<div class="bg-surface-container-low border border-white/5 rounded-2xl p-6 shadow-2xl mb-8" id="arqueo-turno">
    <h3 class="text-xl font-black text-white flex items-center gap-2 mb-1">
        <span class="material-symbols-outlined text-primary">account_balance_wallet</span>
        {{ $titulo ?? 'Arqueo de caja' }}
    </h3>
    <p class="text-xs text-slate-400 mb-4">
        Solo incluye cobros POS imputados a este turno (el día en que realmente se recibió el dinero). El cambio sale únicamente del efectivo.
    </p>
    @if($arqueo)
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
            @foreach($filas as [$etiqueta, $campo, $destacar])
                @continue(! array_key_exists($campo, $arqueo))
                <div class="p-3 rounded-xl bg-surface-container-high border border-white/5">
                    <div class="text-[11px] uppercase tracking-widest text-slate-400 font-bold">{{ $etiqueta }}</div>
                    <div class="mt-1 text-lg font-black {{ $destacar ? 'text-primary' : 'text-white' }}" data-arqueo="{{ $campo }}">{{ $fmt($arqueo[$campo]) }}</div>
                </div>
            @endforeach
        </div>
    @else
        <p class="text-sm text-slate-500 italic">Desglose no disponible para este turno.</p>
    @endif
</div>
