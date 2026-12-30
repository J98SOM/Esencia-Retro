{{-- Menú de productos del pedido (etapa 05.4: antes en el layout global de todas las páginas).
     Datos: $menuProductos y $preciosMenu, preparados por la ruta del pedido. El precio es
     informativo: el servidor vuelve a calcularlo al registrar cada unidad. --}}
<!-- Añadir Producto a la orden Modal -->
<div id="modal-add-product-order" class="modal-content hidden bg-surface-container-low border border-white/10 p-6 md:p-8 rounded-2xl w-full max-w-5xl shadow-2xl transform scale-95 transition-transform duration-300 sm:mx-3 sm:my-4 sm:rounded-xl sm:h-[calc(100vh-4rem)] sm:overflow-hidden">
    <div class="flex justify-between items-center mb-6">
        <h3 class="text-2xl font-black text-white">Menú de Productos</h3>
        <div class="flex gap-4 items-center">
            <input type="text" id="productos-search-input" class="bg-surface-container-highest border border-white/10 rounded-xl px-4 py-2 text-sm text-white focus:outline-none focus:border-primary transition-all w-48" placeholder="Buscar producto...">
            <button onclick="closeModals()" class="text-outline hover:text-white transition-colors">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>
    </div>

    <form id="add-products-form" method="POST" action="">
        @csrf
        <input type="hidden" name="cantidad" value="1">
        <div id="productos-grid" class="grid gap-6 max-h-[60vh] overflow-y-auto pr-4" style="grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));">
            @foreach($menuProductos as $p)
                @if($p->esPetaco())
                    <div class="product-card group relative overflow-hidden rounded-xl bg-surface-container-low p-5 md:p-6 transition-all hover:bg-surface-container-high flex flex-col justify-between gap-4 border border-amber-500/20" data-name="{{ strtolower($p->nombre) }}">
                        <div class="flex flex-col md:flex-row items-start gap-4 w-full">
                            <div class="w-full md:w-28 h-36 md:h-28 rounded-lg overflow-hidden bg-surface-container-highest flex items-center justify-center flex-shrink-0">
                                <img src="{{ \App\Support\Imagenes\Cloudinary::url($p->imagen_url, 320) ?? '' }}" srcset="{{ \App\Support\Imagenes\Cloudinary::srcset($p->imagen_url, [160, 320, 640]) }}" sizes="(min-width: 768px) 112px, 100vw" loading="lazy" decoding="async" class="w-full h-full object-cover" onerror="this.style.display='none'" />
                            </div>
                            <div class="flex-1 min-w-0 flex flex-col justify-between relative w-full h-full">
                                <div>
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <p class="font-bold text-white text-base md:text-lg whitespace-nowrap overflow-visible">{{ $p->nombre }}</p>
                                        <span class="px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-amber-500/20 text-amber-400 border border-amber-500/30">📦 Petaco</span>
                                    </div>
                                    @include('pedido.partials.precio-menu', ['precioMenu' => $preciosMenu[$p->id] ?? null, 'productoMenu' => $p])
                                </div>
                            </div>
                        </div>
                        <div class="mt-2 flex items-center justify-between gap-2 border-t border-white/5 pt-3">
                            <div class="flex items-center gap-1.5">
                                <label class="text-[11px] text-slate-500 font-bold">CANT:</label>
                                <input type="number" name="products[{{ $p->id }}]" id="petaco-qty-{{ $p->id }}" min="0" value="0" class="w-16 rounded bg-surface-container-highest border border-white/10 text-white text-xs p-1.5 text-center focus:outline-none focus:border-primary font-bold">
                            </div>
                            <button type="button" onclick="openPetacoConfigModal({{ $p->id }}, '{{ addslashes($p->nombre) }}', '{{ isset($preciosMenu[$p->id]) ? ltrim(\App\Support\Dinero::formato($preciosMenu[$p->id]->finalCentavos()), '$') : number_format($p->precio, 0, ',', '.') }}')" class="px-3 py-1.5 rounded-lg bg-amber-500/10 border border-amber-500/30 text-amber-400 hover:bg-amber-500 hover:text-black font-bold text-xs flex items-center gap-1.5 transition-all shadow-sm">
                                <span class="material-symbols-outlined text-sm">local_bar</span>
                                <span>Bebidas</span>
                                <span id="petaco-badge-count-{{ $p->id }}" class="hidden bg-amber-400 text-black px-1.5 py-0.5 rounded-full text-[10px] font-black leading-none">0</span>
                            </button>
                        </div>
                        <!-- Hidden inputs for petaco beverages -->
                        <div id="petaco-hidden-inputs-{{ $p->id }}"></div>
                    </div>
                @else
                    <div class="product-card group relative overflow-hidden rounded-xl bg-surface-container-low p-5 md:p-6 transition-all hover:bg-surface-container-high flex flex-col md:flex-row items-start gap-4" data-name="{{ strtolower($p->nombre) }}">
                        <div class="w-full md:w-28 h-36 md:h-28 rounded-lg overflow-hidden bg-surface-container-highest flex items-center justify-center flex-shrink-0">
                            <img src="{{ \App\Support\Imagenes\Cloudinary::url($p->imagen_url, 320) ?? '' }}" srcset="{{ \App\Support\Imagenes\Cloudinary::srcset($p->imagen_url, [160, 320, 640]) }}" sizes="(min-width: 768px) 112px, 100vw" loading="lazy" decoding="async" class="w-full h-full object-cover" onerror="this.style.display='none'" />
                        </div>
                        <div class="flex-1 min-w-0 flex flex-col justify-between relative">
                            <div>
                                <p class="font-bold text-white text-base md:text-lg whitespace-nowrap overflow-visible">{{ $p->nombre }}</p>
                                @include('pedido.partials.precio-menu', ['precioMenu' => $preciosMenu[$p->id] ?? null, 'productoMenu' => $p])
                            </div>
                            <div class="mt-4 flex items-center gap-3">
                                <label class="text-xs text-slate-500 font-bold">CANTIDAD:</label>
                                <input type="number" name="products[{{ $p->id }}]" min="0" value="0" class="w-20 rounded bg-surface-container-highest border border-white/10 text-white text-sm p-1 px-2 text-center focus:outline-none focus:border-primary font-bold">
                            </div>
                        </div>
                    </div>
                @endif
            @endforeach
        </div>
        <div class="mt-6 flex justify-end gap-3 border-t border-white/5 pt-4">
            <button type="submit" class="py-3 px-6 rounded-xl bg-primary text-on-primary font-bold shadow-lg shadow-primary/20">Agregar al Pedido</button>
            <button type="button" onclick="closeModals()" class="py-3 px-6 rounded-xl border border-white/10">Cancelar</button>
        </div>
    </form>
</div>
