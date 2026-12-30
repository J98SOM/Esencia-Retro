{{-- Fase 06: secciones del pedido en parciales; las devuelve también GET pedido/secciones (actualización parcial) --}}
    <header id="pedido-header" class="flex flex-col md:flex-row justify-between md:items-center gap-6 mb-10">
        {{-- Clave de idempotencia de la próxima adición de productos (se renueva en cada actualización del pedido) --}}
        <span id="clave-agregar" class="hidden" data-clave="{{ $claveAgregar ?? '' }}"></span>
        <div>
            <nav class="flex items-center space-x-2 text-xs text-on-surface-variant mb-2">
                <span>Gestión</span>
                <span class="material-symbols-outlined text-[14px]">chevron_right</span>
                <span class="text-primary hover:underline"><a href="{{ route('admin.mesas') }}">Mesas</a></span>
                <span class="material-symbols-outlined text-[14px]">chevron_right</span>
                <span class="text-primary">{{ $mesa->nombre ?? ('Mesa ' . ($mesaId ?? '00')) }}</span>
            </nav>
            <h2 class="text-4xl font-extrabold tracking-tight text-white flex items-center gap-4">
                Pedido en Curso 
                <span class="px-3 py-1 bg-primary/20 text-primary rounded-lg text-sm uppercase tracking-widest font-black">
                    {{ $mesa->nombre ?? ('Mesa ' . ($mesaId ?? '00')) }}
                </span>
                @if(isset($factura) && $factura->numero_orden)
                <span class="px-3 py-1 bg-white/10 text-white rounded-lg text-sm uppercase tracking-widest font-black">
                    Orden #{{ $factura->numero_orden }}
                </span>
                @endif
            </h2>
            <p class="text-on-surface-variant text-sm mt-1">Añade o modifica los productos ordenados en esta mesa.</p>
        </div>
        @if(!$isMesero)
        <div class="flex items-center gap-4">
            <button @if(isset($factura) && $factura->id) onclick="window.open('{{ route('admin.pos.receipt', $factura->id) }}', '_blank', 'width=400,height=600')" @else onclick="EsenciaDialogo.avisar({ tipo: 'aviso', titulo: 'Pre-cuenta', mensaje: 'No hay una factura activa para imprimir.' })" @endif class="bg-surface-container-high hover:bg-surface-bright text-on-surface p-3 rounded-xl transition-colors font-bold flex items-center gap-2">
                <span class="material-symbols-outlined">print</span>
                Imprimir Pre-cuenta
            </button>
            <button onclick="window.location.href='{{ route('admin.checkout', ['id' => $mesaId ?? '4']) }}'" class="primary-gradient text-on-primary p-3 rounded-xl transition-transform hover:scale-95 font-bold flex items-center gap-2 shadow-lg shadow-primary/20">
                <span class="material-symbols-outlined">check_circle</span>
                Cerrar Mesa
            </button>
        </div>
        @endif
    </header>
