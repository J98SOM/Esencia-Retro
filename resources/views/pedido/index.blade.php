@extends('layouts.admin')

@section('title', 'Esencia Retro - Detalle de Mesa')

@section('content')
@php
    // El botón de cobro se muestra según el permiso real (cobros.realizar), no por nombre de rol
    $isMesero = ! auth()->user()->can('cobros.realizar');
@endphp
<div class="p-8 flex-1">
    <!-- Header Section -->
@include('pedido.partials.encabezado')

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-8 mb-12">
        <!-- Order List (Left/Main) -->
        <div class="lg:col-span-2 bg-surface-container-low rounded-2xl p-6 md:p-8 border border-white/5 flex flex-col h-full">
            <div class="flex justify-between items-center mb-6">
                <h4 class="text-xl font-bold text-white">Detalle del Pedido</h4>
                <button onclick="openModal('modal-add-product-order')" class="text-primary font-bold text-sm flex items-center gap-1 hover:text-primary-fixed-dim transition-colors">
                    <span class="material-symbols-outlined text-sm">add_circle</span>
                    Añadir Producto
                </button>
            </div>
            
@include('pedido.partials.lineas')
        </div>

        <!-- Order Summary (Right Side) -->
        <aside class="flex flex-col gap-6">
@include('pedido.partials.resumen')
        </aside>
    </div>
</div>

@push('modals')
<!-- Modal para Editar Bebidas de un Petaco ya ordenado -->
<div id="modal-edit-ordered-petaco" class="modal-content hidden bg-surface-container-low border border-white/10 p-6 md:p-8 rounded-2xl w-full max-w-xl shadow-2xl transform scale-95 transition-transform duration-300 z-50">
    <div class="flex justify-between items-start mb-4">
        <div>
            <h3 class="text-xl font-black text-white flex items-center gap-2">
                <span class="material-symbols-outlined text-amber-400">edit_note</span>
                <span id="edit-ordered-petaco-title">Editar Bebidas del Petaco</span>
            </h3>
            <p class="text-xs text-slate-300 mt-1">
                Precio fijo del Petaco: <span id="edit-ordered-petaco-price-tag" class="text-primary font-bold"></span>
            </p>
            <p class="text-[11px] text-slate-500 mt-0.5">
                (El precio de la orden no cambia. El inventario de las bebidas se actualizará automáticamente)
            </p>
        </div>
        <button type="button" onclick="closeModals()" class="text-outline hover:text-white transition-colors p-1">
            <span class="material-symbols-outlined">close</span>
        </button>
    </div>

    <form id="form-edit-ordered-petaco" method="POST" action="">
        @csrf
        <input type="hidden" name="version" id="edit-ordered-petaco-version" value="">
        <p id="edit-ordered-petaco-aviso" class="hidden mb-3 p-3 rounded-xl bg-cyan-500/10 border border-cyan-500/20 text-xs font-bold text-cyan-300"></p>
        <label class="flex items-center gap-2 mb-3 text-xs font-bold text-slate-300">
            Cantidad de petacos
            <input type="number" name="cantidad" id="edit-ordered-petaco-cantidad" min="1" value="1" class="w-20 bg-surface-container-low border border-white/10 rounded-xl text-sm text-white p-2 text-center focus:outline-none focus:border-primary font-bold">
        </label>
        <div class="space-y-3 min-h-[260px] pb-36 overflow-y-auto pr-2" id="edit-ordered-petaco-drinks-list">
            <!-- Dynamic drink rows -->
        </div>

        <div class="mt-6 pt-4 border-t border-white/5 flex items-center justify-between gap-3">
            <button type="button" id="edit-ordered-petaco-add" onclick="addEditOrderedPetacoDrinkRow()" class="text-xs text-primary font-bold flex items-center gap-1.5 bg-primary/10 hover:bg-primary/20 border border-primary/20 px-3 py-2 rounded-xl transition-all">
                <span class="material-symbols-outlined text-sm">add_circle</span> Añadir bebida
            </button>
            <div class="flex items-center gap-2">
                <button type="button" onclick="closeModals()" class="py-2.5 px-4 rounded-xl border border-white/10 text-xs font-bold text-slate-300 hover:bg-white/5 transition-all">
                    Cancelar
                </button>
                <button type="submit" class="py-2.5 px-5 rounded-xl bg-primary text-on-primary font-bold text-xs shadow-lg shadow-primary/20 hover:scale-95 transition-all">
                    Guardar Cambios
                </button>
            </div>
        </div>
    </form>
</div>
@endpush

@push('scripts')
<script>
    // Functions for editing ordered petaco modal
    // Edición de un petaco ya pedido: cada bebida conserva su id persistente (el servidor
    // solo ajusta las diferencias) y se envía la versión de la composición que se ve.
    let filaPetaco = 0; // índice único por fila (no se reutiliza al eliminar filas)
    window.openEditPetacoModal = function(datos) {
        const form = document.getElementById('form-edit-ordered-petaco');
        form.action = `/admin/mesas/{{ $mesaId }}/pedido/item/${Number(datos.item_id)}/petaco-items`;

        document.getElementById('edit-ordered-petaco-title').textContent = 'Editar Bebidas: ' + datos.nombre;
        document.getElementById('edit-ordered-petaco-price-tag').textContent = '$' + datos.precio;
        document.getElementById('edit-ordered-petaco-version').value = datos.version;
        const cantidadPetacos = document.getElementById('edit-ordered-petaco-cantidad');
        cantidadPetacos.value = datos.cantidad;
        // Petaco en preparación o entregado: bebidas de solo lectura y solo se pueden
        // agregar petacos (el servidor crea una línea nueva pendiente)
        const fija = !!datos.fija;
        cantidadPetacos.min = fija ? String(datos.cantidad) : '1';
        const aviso = document.getElementById('edit-ordered-petaco-aviso');
        aviso.textContent = fija
            ? 'Este petaco está ' + (datos.estado === 'entregado' ? 'entregado' : 'en preparación') + ': sus bebidas no se pueden cambiar. Solo puedes agregar petacos con la misma composición (quedan como una línea nueva pendiente).'
            : '';
        aviso.classList.toggle('hidden', !fija);
        document.getElementById('edit-ordered-petaco-add').classList.toggle('hidden', fija);
        document.getElementById('edit-ordered-petaco-title').textContent = (fija ? 'Agregar petacos: ' : 'Editar Bebidas: ') + datos.nombre;

        const container = document.getElementById('edit-ordered-petaco-drinks-list');
        container.replaceChildren();

        if (datos.componentes && datos.componentes.length > 0) {
            datos.componentes.forEach(it => {
                window.addEditOrderedPetacoDrinkRow(it.producto_id, it.cantidad, it.id, it.nombre, fija);
            });
        } else if (!fija) {
            window.addEditOrderedPetacoDrinkRow();
        }

        openModal('modal-edit-ordered-petaco');
    };

    window.addEditOrderedPetacoDrinkRow = function(selectedId = null, qty = 1, componenteId = null, nombre = '', fija = false) {
        const container = document.getElementById('edit-ordered-petaco-drinks-list');
        if (!container) return;
        const index = filaPetaco++;
        // Una bebida fija (petaco preparado) o archivada se muestra sin selector
        const disponible = !fija && (selectedId === null || availableBeverages.some(b => String(b.id) === String(selectedId)));

        const row = document.createElement('div');
        row.className = 'flex items-center gap-2 edit-drink-row bg-surface-container-highest/60 p-2.5 sm:p-3 rounded-xl border border-white/5 relative';
        if (componenteId !== null) row.dataset.componente = componenteId;
        if (disponible) {
            row.innerHTML = window.renderSearchableDrinkSelectHtml(selectedId, `components[${index}][producto_id]`);
        } else {
            // Bebida archivada: se puede conservar o disminuir, pero no cambiar ni aumentar
            const fija = document.createElement('div');
            fija.className = 'flex-1 min-w-0 text-xs sm:text-sm text-slate-200';
            const nombreEl = document.createElement('span');
            nombreEl.className = 'font-bold';
            nombreEl.textContent = nombre || 'Bebida';
            const nota = document.createElement('span');
            nota.className = 'block text-[10px] text-amber-400';
            nota.textContent = fija ? 'Composición fija' : 'No disponible: solo se puede conservar o disminuir';
            const oculto = document.createElement('input');
            oculto.type = 'hidden';
            oculto.name = `components[${index}][producto_id]`;
            oculto.value = selectedId;
            fija.append(nombreEl, nota, oculto);
            row.appendChild(fija);
        }
        if (componenteId !== null) {
            const id = document.createElement('input');
            id.type = 'hidden';
            id.name = `components[${index}][id]`;
            id.value = componenteId;
            row.appendChild(id);
        }
        const cantidad = document.createElement('div');
        cantidad.className = 'w-24 sm:w-28 flex-shrink-0 flex items-center gap-1';
        const etiqueta = document.createElement('span');
        etiqueta.className = 'text-[11px] text-slate-400 font-bold';
        etiqueta.textContent = 'Cant:';
        const entrada = document.createElement('input');
        entrada.type = 'number';
        entrada.name = `components[${index}][cantidad]`;
        entrada.min = '1';
        if (!disponible) entrada.max = String(qty);
        if (fija) { entrada.min = String(qty); entrada.readOnly = true; }
        entrada.value = qty;
        entrada.className = 'w-full bg-surface-container-low border border-white/10 rounded-xl text-xs sm:text-sm text-white p-2 text-center focus:outline-none focus:border-primary font-bold';
        cantidad.append(etiqueta, entrada);
        const quitar = document.createElement('button');
        quitar.type = 'button';
        quitar.title = 'Eliminar fila';
        quitar.className = 'text-error hover:text-error-container p-2 rounded-xl bg-error/10 hover:bg-error/20 transition-colors flex-shrink-0';
        const icono = document.createElement('span');
        icono.className = 'material-symbols-outlined text-lg';
        icono.textContent = 'delete';
        quitar.appendChild(icono);
        quitar.addEventListener('click', () => row.remove());
        row.append(cantidad);
        if (!fija) row.append(quitar);
        container.appendChild(row);
    };

    document.addEventListener('DOMContentLoaded', () => {
        // Using global window.showLoader / window.hideLoader from layout
        const showLoader = window.showLoader || (() => {});
        const hideLoader = window.hideLoader || (() => {});

        // DOM Updates from pre-rendered HTML
        // Secciones que se actualizan sin recargar la página (fase 06: llegan solas, sin layout ni
        // menú, desde GET pedido/secciones o en la respuesta de agregar/modificar productos).
        const SECCIONES_PEDIDO = ['pedido-header', 'pedido-grid', 'pedido-summary'];
        const urlSeccionesPedido = @json(route('admin.pedido.secciones', ['id' => $mesaId]));
        let ordenPedido = null;
        let actualizadorPedido = null;
        const ordenSecciones = () => (ordenPedido ??= window.TiempoReal.crearOrden());

        // Respuesta de una operación propia ya confirmada: es el estado más reciente, y una
        // consulta en curso iniciada antes no lo sobrescribe.
        function updateDOMFromHtml(html) {
            ordenSecciones().confirmar();
            window.TiempoReal.reemplazarSecciones(new DOMParser().parseFromString(html, 'text/html'), SECCIONES_PEDIDO);
        }

        // Consulta de las secciones. Inmediata tras una operación propia; agrupada (varios
        // eventos seguidos, una sola consulta, nunca dos a la vez) para los eventos de otros equipos.
        function refreshPedidoUI(agrupar = false) {
            actualizadorPedido ??= window.TiempoReal.crearActualizador(async () => {
                const n = ordenSecciones().iniciar();
                const doc = await window.TiempoReal.obtenerFragmento(urlSeccionesPedido);
                if (doc && ordenSecciones().vigente(n)) window.TiempoReal.reemplazarSecciones(doc, SECCIONES_PEDIDO);
            });
            agrupar ? actualizadorPedido.programar() : actualizadorPedido.ahora();
        }

        // Cambios de esta mesa hechos desde otros equipos (canal privado «pedidos»). Este código
        // ya corre en DOMContentLoaded, después de app.js (módulo diferido): TiempoReal existe.
        window.TiempoReal?.suscribir((e) => {
            if (String(e.mesaId) === String('{{ $mesaId }}')) {
                refreshPedidoUI(true);
            }
        }, { alReconectar: () => refreshPedidoUI(true) });

        // AJAX submit interceptor for Global Add Products Form
        const addProductsForm = document.getElementById('add-products-form');
        if (addProductsForm) {
            addProductsForm.addEventListener('submit', function(e) {
                e.preventDefault();
                
                const submitBtn = this.querySelector('button[type="submit"]');
                if (submitBtn) submitBtn.disabled = true;
                
                closeModals();
                showLoader('Añadiendo productos...');

                const formData = new FormData(this);
                // La misma clave se conserva si la petición falla: un reintento no duplica la adición
                const claveAgregar = document.getElementById('clave-agregar')?.dataset.clave;
                if (claveAgregar) formData.set('idempotency_key', claveAgregar);
                fetch(this.action, {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    },
                    body: formData
                })
                .then(res => res.json())
                .then(data => {
                    if (!data.success) {
                        // Precio o promoción cambiaron: tras el aviso se recarga para mostrar los importes vigentes
                        EsenciaDialogo.avisar({ tipo: 'error', titulo: 'No se agregó al pedido', mensaje: data.message || 'No se pudo agregar al pedido.' })
                            .then(() => { if (data.codigo === 'precio_cambiado') window.location.reload(); });
                        return;
                    }
                    if (data.success) {
                        addProductsForm.querySelectorAll('input[type="number"]').forEach(input => input.value = 0);
                        document.querySelectorAll('[id^="petaco-badge-count-"]').forEach(b => {
                            b.textContent = '0';
                            b.classList.add('hidden');
                        });
                        document.querySelectorAll('[id^="petaco-hidden-inputs-"]').forEach(c => c.innerHTML = '');
                        if (data.html) {
                            updateDOMFromHtml(data.html);
                        } else {
                            refreshPedidoUI();
                        }
                    }
                })
                .catch(err => console.error('Error al añadir productos:', err))
                .finally(() => {
                    hideLoader();
                    if (submitBtn) submitBtn.disabled = false;
                });
            });
        }

        // AJAX submit for edit ordered petaco form
        const editOrderedPetacoForm = document.getElementById('form-edit-ordered-petaco');
        if (editOrderedPetacoForm) {
            editOrderedPetacoForm.addEventListener('submit', function(e) {
                e.preventDefault();
                
                const submitBtn = this.querySelector('button[type="submit"]');
                if (submitBtn) submitBtn.disabled = true;
                
                closeModals();
                showLoader('Actualizando bebidas del petaco...');
                
                const formData = new FormData(this);
                fetch(this.action, {
                    method: 'POST',
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    },
                    body: formData
                })
                .then(res => res.json())
                .then(data => {
                    if (!data.success) {
                        let mensaje = data.message || 'No se pudo actualizar el pedido.';
                        if (data.errors) {
                            const primero = Object.values(data.errors)[0];
                            if (Array.isArray(primero) && primero.length) mensaje = primero[0];
                        }
                        EsenciaDialogo.avisar({ tipo: 'error', titulo: 'No se actualizó el petaco', mensaje });
                        refreshPedidoUI(); // muestra la composición vigente (y su nueva versión)
                        return;
                    }
                    if (data.html) {
                        updateDOMFromHtml(data.html);
                    } else {
                        refreshPedidoUI();
                    }
                })
                .catch(err => console.error('Error al actualizar petaco:', err))
                .finally(() => {
                    hideLoader();
                    if (submitBtn) submitBtn.disabled = false;
                });
            });
        }

        // Intercept all submit actions on items grid (Delete / Update quantities)
        const pedidoGrid = document.getElementById('pedido-grid');
        if (pedidoGrid) {
            pedidoGrid.addEventListener('submit', function(e) {
                const form = e.target;
                if (form && form.tagName === 'FORM') {
                    e.preventDefault();
                    
                    const submitBtn = form.querySelector('button[type="submit"]') || form.querySelector('input[type="submit"]');
                    if (submitBtn) submitBtn.disabled = true;
                    
                    showLoader('Actualizando pedido...');
                    
                    const formData = new FormData(form);
                    fetch(form.action, {
                        method: 'POST',
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest'
                        },
                        body: formData
                    })
                    .then(res => res.json())
                    .then(data => {
                        if (!data.success) {
                            // El precio de las unidades adicionales cambió: tras el aviso se recarga para mostrar el vigente
                            EsenciaDialogo.avisar({ tipo: 'error', titulo: 'No se actualizó el pedido', mensaje: data.message || 'No se pudo actualizar el pedido.' })
                                .then(() => { if (data.codigo === 'precio_cambiado') window.location.reload(); });
                            return;
                        }
                        if (data.success) {
                            if (data.html) {
                                updateDOMFromHtml(data.html);
                            } else {
                                refreshPedidoUI();
                            }
                        }
                    })
                    .catch(err => console.error('Error al actualizar ítem:', err))
                    .finally(() => {
                        hideLoader();
                        if (submitBtn) submitBtn.disabled = false;
                    });
                }
            });
        }
    });
</script>
@endpush
@endsection
