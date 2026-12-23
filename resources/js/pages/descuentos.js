/**
 * Descuentos programados (resources/views/descuentos/index.blade.php).
 *
 * El formulario solo arma los datos de la promoción; el servidor valida,
 * guarda con control de versión y calcula la vista previa de precios. Nada de
 * lo que se calcula aquí fija precios de venta.
 */
(function () {
    const nodoConfig = document.getElementById('descuentos-config');
    const form = document.getElementById('form-promocion');
    if (!nodoConfig || !form) return;
    const cfg = JSON.parse(nodoConfig.textContent || '{}');

    const $ = (id) => document.getElementById(id);
    const titulo = $('modal-promocion-titulo');
    const errorBox = $('promo-error');
    const vista = $('promo-vista-previa');
    const fechasBox = $('promo-fechas');

    function mostrarPanel(tipo, valor) {
        form.querySelectorAll(`[data-panel-${tipo}]`).forEach((p) => {
            p.classList.toggle('hidden', p.getAttribute(`data-panel-${tipo}`) !== valor);
        });
    }
    form.querySelectorAll('input[name="modalidad"]').forEach((r) => r.addEventListener('change', () => mostrarPanel('modalidad', r.value)));
    form.querySelectorAll('input[name="alcance"]').forEach((r) => r.addEventListener('change', () => mostrarPanel('alcance', r.value)));

    function agregarFecha(valor) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(valor || '')) return;
        if (fechasBox.querySelector(`input[value="${valor}"]`)) return;
        const chip = document.createElement('span');
        chip.className = 'flex items-center gap-1 px-2 py-1 rounded-full bg-primary/15 text-primary text-xs font-bold';
        chip.dataset.fecha = valor;
        const [a, m, d] = valor.split('-');
        chip.append(`${d}/${m}/${a}`);
        const oculto = document.createElement('input');
        oculto.type = 'hidden';
        oculto.name = 'fechas[]';
        oculto.value = valor;
        const quitar = document.createElement('button');
        quitar.type = 'button';
        quitar.textContent = '×';
        quitar.className = 'ml-1 text-primary/70 hover:text-white';
        quitar.setAttribute('aria-label', `Quitar ${d}/${m}/${a}`);
        quitar.addEventListener('click', () => chip.remove());
        chip.append(oculto, quitar);
        fechasBox.append(chip);
    }
    $('promo-fecha-agregar').addEventListener('click', () => {
        agregarFecha($('promo-fecha-nueva').value);
        $('promo-fecha-nueva').value = '';
    });

    $('promo-buscar-producto').addEventListener('input', (e) => {
        const q = e.target.value.trim().toLowerCase();
        $('promo-productos').querySelectorAll('[data-nombre]').forEach((l) => {
            l.classList.toggle('hidden', q !== '' && !l.dataset.nombre.includes(q));
        });
    });

    function limpiar() {
        form.reset();
        fechasBox.innerHTML = '';
        errorBox.classList.add('hidden');
        vista.classList.add('hidden');
        vista.innerHTML = '';
        $('promo-version').value = '';
        $('promo-id').value = '';
        mostrarPanel('modalidad', 'semanal');
        mostrarPanel('alcance', 'todos');
    }

    $('btn-nueva-promocion').addEventListener('click', () => {
        limpiar();
        titulo.textContent = 'Nueva promoción';
        form.action = cfg.urlCrear;
        window.openModal('modal-promocion');
    });

    document.querySelectorAll('.btn-editar-promocion').forEach((b) => b.addEventListener('click', () => {
        const p = JSON.parse(b.dataset.promocionJson);
        limpiar();
        titulo.textContent = `Editar: ${p.nombre}`;
        form.action = `${cfg.urlActualizar}/${p.id}`;
        $('promo-version').value = p.version;
        $('promo-id').value = p.id;
        $('promo-nombre').value = p.nombre;
        $('promo-porcentaje').value = p.porcentaje;
        $('promo-activa').checked = !!p.activa;
        form.querySelector(`input[name="modalidad"][value="${p.modalidad}"]`).checked = true;
        form.querySelector(`input[name="alcance"][value="${p.alcance}"]`).checked = true;
        mostrarPanel('modalidad', p.modalidad);
        mostrarPanel('alcance', p.alcance);
        const marcar = (nombre, valores) => form.querySelectorAll(`input[name="${nombre}[]"]`).forEach((c) => {
            c.checked = valores.map(String).includes(c.value);
        });
        marcar('dias_semana', p.dias_semana);
        marcar('dias_mes', p.dias_mes);
        marcar('productos', p.productos);
        marcar('categorias', p.categorias);
        p.fechas.forEach(agregarFecha);
        window.openModal('modal-promocion');
    }));

    function datosFormulario() {
        const datos = new FormData(form);
        // Solo se envían los días/alcances de la opción elegida
        const modalidad = datos.get('modalidad');
        const alcance = datos.get('alcance');
        if (modalidad !== 'semanal') datos.delete('dias_semana[]');
        if (modalidad !== 'mensual') datos.delete('dias_mes[]');
        if (modalidad !== 'fechas') datos.delete('fechas[]');
        if (alcance !== 'productos') datos.delete('productos[]');
        if (alcance !== 'categorias') datos.delete('categorias[]');
        return datos;
    }

    function mostrarError(texto) {
        errorBox.textContent = texto;
        errorBox.classList.remove('hidden');
    }

    async function enviar(url, datos) {
        const r = await fetch(url, {
            method: 'POST',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: datos,
            credentials: 'same-origin',
        });
        let cuerpo = {};
        try { cuerpo = await r.json(); } catch (e) { cuerpo = {}; }
        if (!r.ok) {
            const errores = cuerpo.errors ? Object.values(cuerpo.errors).flat() : [];
            throw new Error(errores[0] || cuerpo.message || `Error ${r.status}`);
        }
        return cuerpo;
    }

    $('promo-btn-vista-previa').addEventListener('click', async () => {
        errorBox.classList.add('hidden');
        try {
            const r = await enviar(cfg.urlVistaPrevia, datosFormulario());
            vista.innerHTML = '';
            const encabezado = document.createElement('p');
            encabezado.className = 'font-bold text-white mb-2';
            encabezado.textContent = r.total ? `${r.total} producto(s) con descuento:` : 'Ningún producto recibe descuento con estos datos.';
            vista.append(encabezado);
            (r.productos || []).forEach((p) => {
                const fila = document.createElement('div');
                fila.className = 'flex justify-between gap-3 py-1 border-b border-white/5';
                fila.dataset.vistaPrevia = p.producto_id;
                const nombre = document.createElement('span');
                nombre.textContent = p.nombre;
                const precios = document.createElement('span');
                const tachado = document.createElement('s');
                tachado.className = 'text-slate-500 mr-2';
                tachado.textContent = p.precio_original_texto;
                const final = document.createElement('b');
                final.className = 'text-primary';
                final.textContent = p.precio_final_texto;
                precios.append(tachado, final);
                fila.append(nombre, precios);
                vista.append(fila);
            });
            vista.classList.remove('hidden');
        } catch (e) {
            mostrarError(e.message);
        }
    });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        errorBox.classList.add('hidden');
        try {
            await enviar(form.action, datosFormulario());
            window.location.reload();
        } catch (err) {
            mostrarError(err.message);
        }
    });
})();
