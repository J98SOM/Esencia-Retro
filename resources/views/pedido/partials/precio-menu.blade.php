{{--
    Precio de un producto en el menú de pedidos: precio vigente con promoción
    (original tachado, porcentaje y precio final). El campo oculto informa al
    servidor qué precio se mostró: si al registrar ya no es el vigente, la adición
    se rechaza (precio_cambiado). El precio registrado lo calcula siempre el servidor.
--}}
@php
    $precioMenu ??= null;
    $finalMenu = $precioMenu ? $precioMenu->finalCentavos() : \App\Support\Dinero::desdeBaseDeDatos($productoMenu->getRawOriginal('precio'));
@endphp
@if($precioMenu && $precioMenu->tienePromocion())
    <p class="text-sm md:text-base mt-1 flex items-center gap-2 flex-wrap" data-precio-promocion="{{ $productoMenu->id }}">
        <span class="text-slate-500 line-through">{{ \App\Support\Dinero::formato($precioMenu->originalCentavos) }}</span>
        <span class="px-1.5 py-0.5 rounded bg-primary/20 text-primary text-[10px] font-black">−{{ \App\Support\Descuentos\PreciosPromocionales::porcentajeCorto($precioMenu->porcentajeCentesimas) }}%</span>
        <span class="text-primary font-bold">{{ \App\Support\Dinero::formato($finalMenu) }}</span>
    </p>
    <p class="text-[11px] text-primary/80">{{ $precioMenu->promocionNombre }}</p>
@else
    <p class="text-sm md:text-base text-primary font-bold mt-1">{{ \App\Support\Dinero::formato($finalMenu) }}</p>
@endif
<input type="hidden" name="precios_esperados[{{ $productoMenu->id }}]" value="{{ \App\Support\Dinero::aDecimal($finalMenu) }}">
