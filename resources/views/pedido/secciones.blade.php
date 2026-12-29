{{--
    Fase 06: solo las secciones del pedido que se actualizan sin recargar la página
    (encabezado con la clave de idempotencia, líneas y resumen). Las piden la
    actualización en tiempo real (GET pedido/secciones) y las respuestas de agregar
    o modificar productos. Antes se descargaba y renderizaba la página completa,
    con el layout y el menú de todos los productos.
--}}
@php
    $isMesero = ! auth()->user()->can('cobros.realizar');
@endphp
@include('pedido.partials.encabezado')
@include('pedido.partials.lineas')
@include('pedido.partials.resumen')
