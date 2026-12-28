{{--
    Subtotal antes de descuentos y total ahorrado de un pedido o venta (solo si hubo
    promociones). El total a pagar sigue siendo la suma de las líneas registradas.
--}}
@if(($resumenDescuentos['descuento'] ?? 0) > 0)
    <div class="flex justify-between text-on-surface-variant" data-resumen="bruto">
        <span>Subtotal antes de descuentos</span>
        <span class="font-bold text-white">{{ \App\Support\Dinero::formato($resumenDescuentos['bruto']) }}</span>
    </div>
    <div class="flex justify-between text-primary" data-resumen="descuento">
        <span>Descuentos (promociones)</span>
        <span class="font-bold">−{{ \App\Support\Dinero::formato($resumenDescuentos['descuento']) }}</span>
    </div>
@endif