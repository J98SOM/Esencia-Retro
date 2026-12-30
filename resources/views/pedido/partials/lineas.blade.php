{{-- Fase 06: secciones del pedido en parciales; las devuelve también GET pedido/secciones (actualización parcial) --}}
            <div id="pedido-grid" class="flex-1 overflow-auto space-y-4">
                @forelse($items as $item)
                    @php
                        $prod = $item->producto;
                        $precioTotal = $item->cantidad * $item->precio_unitario;
                        $estadoPrep = \App\Support\Cocina\PedidosCocina::estadoDe($item);
                        $esPetacoLinea = ($prod && $prod->esPetaco()) || $item->petacoItems->isNotEmpty();
                        // Petaco en preparación o entregado: bebidas fijas, sin disminuir ni eliminar
                        // (el servidor lo exige también; ver EdicionPetaco). Solo se agregan petacos.
                        $petacoFijo = $esPetacoLinea && $estadoPrep !== 'pendiente';
                        // Precio registrado de la línea y el que recibirían unidades adicionales hoy
                        $comercialLinea = \App\Support\Descuentos\PrecioComercial::desdeLinea($item);
                        $comercialNuevas = $preciosNuevas[$item->id] ?? $comercialLinea;
                    @endphp
                    <div class="bg-surface-container-highest/50 p-4 rounded-xl flex flex-col sm:flex-row gap-4 justify-between sm:items-center border border-white/5 hover:border-white/10 transition-colors">
                        <div class="flex items-center gap-4">
                            <form action="{{ route('admin.pedido.update_item', ['mesaId' => $mesaId, 'itemId' => $item->id]) }}" method="POST" class="inline-flex items-center">
                                @csrf
                                <input type="hidden" name="precio_esperado" value="{{ \App\Support\Dinero::aDecimal($comercialNuevas->finalCentavos()) }}">
                                <input type="number" name="cantidad" value="{{ intval($item->cantidad) }}" min="{{ $petacoFijo ? intval($item->cantidad) : 0 }}" @if($petacoFijo) data-petaco-fijo="1" title="Petaco {{ $estadoPrep }}: solo se pueden agregar petacos (línea nueva pendiente)" @endif onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()" class="w-16 h-12 rounded-lg bg-surface-container-low border border-white/10 text-white text-lg font-bold text-center focus:outline-none focus:border-primary transition-colors">
                                <span class="text-white font-bold ml-2 mr-1 text-lg">x</span>
                            </form>
                            <div>
                                <div class="flex items-center gap-2 flex-wrap">
                                    <p class="font-bold text-white text-lg">{{ $prod->nombre ?? $item->descripcion }}</p>
                                    @if(($prod && $prod->esPetaco()) || $item->petacoItems->isNotEmpty())
                                        <span class="px-2 py-0.5 rounded text-[10px] font-black uppercase tracking-wider bg-amber-500/20 text-amber-400 border border-amber-500/30">
                                            📦 Petaco
                                        </span>
                                    @endif
                                </div>
                                @php
                                    $colorPrep = ['pendiente' => 'text-amber-400 bg-amber-400/10 border-amber-400/20', 'en preparacion' => 'text-cyan-400 bg-cyan-400/10 border-cyan-400/20', 'entregado' => 'text-emerald-400 bg-emerald-500/10 border-emerald-500/20'][$estadoPrep];
                                @endphp
                                <span class="mt-1 inline-flex px-2 py-0.5 rounded-full border text-[9px] font-black uppercase tracking-widest {{ $colorPrep }}" data-estado-preparacion="{{ $estadoPrep }}">{{ $estadoPrep }}</span>
                                @if($item->petacoItems->isNotEmpty())
                                    <div class="mt-1.5 flex flex-wrap gap-1.5 items-center">
                                        <span class="text-[11px] font-bold text-slate-400">Incluye:</span>
                                        @foreach($item->petacoItems as $pItem)
                                            <span class="text-xs text-slate-200 bg-white/5 border border-white/10 px-2 py-0.5 rounded-md flex items-center gap-1">
                                                <span class="font-bold text-primary">{{ $pItem->cantidad }}x</span>
                                                {{ $pItem->producto->nombre ?? 'Bebida' }}
                                            </span>
                                        @endforeach
                                    </div>
                                @endif
                                @if($comercialLinea->tienePromocion())
                                    <p class="text-xs mt-1 flex items-center gap-1.5 flex-wrap" data-linea-promocion="{{ $item->id }}">
                                        <span class="text-slate-500">Precio unitario:</span>
                                        <span class="text-slate-500 line-through">{{ \App\Support\Dinero::formato($comercialLinea->originalCentavos) }}</span>
                                        <span class="px-1.5 py-0.5 rounded bg-primary/20 text-primary text-[10px] font-black">−{{ \App\Support\Descuentos\PreciosPromocionales::porcentajeCorto($comercialLinea->porcentajeCentesimas) }}%</span>
                                        <span class="text-primary font-bold">{{ \App\Support\Dinero::formato($comercialLinea->finalCentavos()) }}</span>
                                        <span class="text-primary/70">{{ $comercialLinea->promocionNombre }}</span>
                                    </p>
                                @else
                                    <p class="text-slate-500 text-xs mt-1">Precio unitario: ${{ number_format($item->precio_unitario, 0, ',', '.') }}</p>
                                @endif
                                @if(! $comercialLinea->coincideCon($comercialNuevas))
                                    <p class="text-[11px] text-amber-300 mt-0.5" data-precio-nuevas="{{ $item->id }}">Unidades adicionales hoy: {{ $comercialNuevas->descripcion() }} (línea aparte; las registradas no cambian)</p>
                                @endif
                            </div>
                        </div>
                        <div class="flex items-center justify-between sm:justify-end gap-3 w-full sm:w-auto border-t border-white/5 pt-3 sm:pt-0 sm:border-0">
                            <p class="text-lg font-bold text-white">${{ number_format($precioTotal, 0, ',', '.') }}</p>
                            <div class="flex items-center gap-2">
                                @if(($prod && $prod->esPetaco()) || $item->petacoItems->isNotEmpty())
                                    @php
                                        // Datos del petaco para el modal: cada bebida con su id persistente y la versión
                                        // de la composición (el servidor rechaza un formulario desactualizado)
                                        $datosPetaco = [
                                            'item_id' => $item->id,
                                            'nombre' => $prod->nombre ?? $item->descripcion,
                                            'precio' => number_format($item->precio_unitario, 0, ',', '.'),
                                            'cantidad' => (int) $item->cantidad,
                                            'estado' => $estadoPrep,
                                            'fija' => $petacoFijo,
                                            'version' => \App\Support\Ventas\EdicionPetaco::versionCargada($item),
                                            'componentes' => $item->petacoItems->sortBy('id')->values()->map(fn ($pi) => ['id' => $pi->id, 'producto_id' => $pi->producto_id, 'cantidad' => $pi->cantidad, 'nombre' => $pi->producto->nombre ?? 'Bebida']),
                                        ];
                                    @endphp
                                    <button type="button" data-petaco="{{ json_encode($datosPetaco) }}" onclick="openEditPetacoModal(JSON.parse(this.dataset.petaco))" class="text-amber-400 hover:text-amber-300 p-2 rounded-lg bg-amber-500/10 hover:bg-amber-500/20 border border-amber-500/20 transition-colors" title="Editar bebidas de este Petaco">
                                        <span class="material-symbols-outlined text-base">edit_note</span>
                                    </button>
                                @endif
                                @if($petacoFijo)
                                    <span class="text-slate-500 p-2 rounded-lg bg-white/5 border border-white/10" data-petaco-bloqueado="{{ $item->id }}" title="Petaco {{ $estadoPrep }}: no se puede eliminar ni cambiar sus bebidas">
                                        <span class="material-symbols-outlined">lock</span>
                                    </span>
                                @else
                                <form action="{{ route('admin.pedido.delete_item', ['mesaId' => $mesaId, 'itemId' => $item->id]) }}" method="POST" class="inline">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-error hover:text-error-container p-2 rounded-lg bg-error/10 transition-colors">
                                        <span class="material-symbols-outlined">delete</span>
                                    </button>
                                </form>
                                @endif
                            </div>
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-slate-400">No hay productos agregados en esta mesa.</p>
                @endforelse
            </div>
