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

    // ------------------------------------------------------------------
    // Selector de productos específicos: búsqueda en el servidor (limitada,
    // con espera entre teclas y sin aplicar respuestas atrasadas) y tabla de
    // seleccionados. Cada fila lleva su input oculto productos[].
    // ------------------------------------------------------------------

    /** "12.5" => 1250 centésimas; null si no es un porcentaje válido (mismas reglas que el servidor). */
    function centesimas(texto) {
        const m = /^(\d{1,2})(?:\.(\d{1,2}))?$/.exec(String(texto || '').trim());
        if (!m) return null;
        const c = Number(m[1]) * 100 + Number((m[2] || '0').padEnd(2, '0'));
        return c >= 1 && c <= 9999 ? c : null;
    }

    /** Igual que Dinero::formato: $30.000 o $12.345,50. */
    function pesos(centavos) {
        const n = BigInt(centavos);
        const neg = n < 0n;
        const abs = neg ? -n : n;
        const enteros = (abs / 100n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
        const resto = abs % 100n;
        return (neg ? '-' : '') + '$' + enteros + (resto ? ',' + resto.toString().padStart(2, '0') : '');
    }

    /** Precio con descuento: el descuento unitario se trunca al peso entero (PreciosPromocionales::descuentoUnitario). */
    function precioConDescuento(originalCentavos, cent) {
        const original = BigInt(originalCentavos);
        if (cent === null || original <= 0n) return null;
        const descuento = (original * BigInt(cent) / 1000000n) * 100n;
        return original - descuento;
    }

    const selector = (() => {
        const input = $('promo-buscar-producto');
        const lista = $('promo-resultados');
        const estado = $('promo-busqueda-estado');
        const cuerpo = $('promo-productos-seleccionados');
        const vacio = $('promo-sin-seleccion');
        const total = $('promo-seleccionados-total');
        const porcentaje = $('promo-porcentaje');
        const MINIMO = Number(cfg.busquedaMinima) || 2;
        const MAXIMO = Number(cfg.maxProductos) || 500;
        const ESPERA_MS = 300;
        const elegidos = new Map(); // id => producto, en orden de selección

        let temporizador = null;
        let secuencia = 0;
        let controlador = null;
        let resultados = [];
        let activo = -1;
        let ultimaBusqueda = '';
        let hayMas = false;

        function ponerEstado(tipo, texto) {
            estado.dataset.estado = tipo;
            estado.replaceChildren();
            estado.className = 'text-xs flex items-center gap-2 ' + (tipo === 'error' ? 'text-error' : 'text-slate-500');
            if (tipo === 'cargando') {
                const giro = document.createElement('span');
                giro.className = 'inline-block w-3 h-3 border-2 border-primary/30 border-t-primary rounded-full animate-spin';
                giro.setAttribute('aria-hidden', 'true');
                estado.append(giro);
            }
            estado.append(texto);
            if (tipo === 'error') {
                const reintentar = document.createElement('button');
                reintentar.type = 'button';
                reintentar.id = 'promo-busqueda-reintentar';
                reintentar.className = 'font-bold text-primary underline underline-offset-2 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-primary rounded';
                reintentar.textContent = 'Reintentar';
                reintentar.addEventListener('click', () => { buscarYa(); input.focus(); });
                estado.append(reintentar);
            }
        }

        function cerrarLista() {
            lista.classList.add('hidden');
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            activo = -1;
        }

        function marcarActivo(i) {
            const opciones = lista.querySelectorAll('[role="option"]');
            if (!opciones.length) return;
            activo = (i + opciones.length) % opciones.length;
            opciones.forEach((o, k) => {
                const sel = k === activo;
                o.setAttribute('aria-selected', sel ? 'true' : 'false');
                o.classList.toggle('bg-primary/10', sel);
            });
            input.setAttribute('aria-activedescendant', opciones[activo].id);
            opciones[activo].scrollIntoView({ block: 'nearest' });
        }

        function pintarResultados(datos) {
            resultados = datos.productos || [];
            hayMas = !!datos.hay_mas;
            lista.replaceChildren();
            activo = -1;
            if (!resultados.length) {
                cerrarLista();
                ponerEstado('vacio', `Sin coincidencias para «${datos.q}» entre los productos activos.`);
                return;
            }
            resultados.forEach((p, i) => {
                const ya = elegidos.has(p.id);
                const op = document.createElement('div');
                op.id = `promo-resultado-${p.id}`;
                op.setAttribute('role', 'option');
                op.setAttribute('aria-selected', 'false');
                op.setAttribute('aria-disabled', ya ? 'true' : 'false');
                op.dataset.productoId = p.id;
                op.className = 'flex items-center justify-between gap-3 px-3 py-2 border-b border-white/5 last:border-b-0 '
                    + (ya ? 'opacity-50 cursor-not-allowed' : 'cursor-pointer hover:bg-primary/10');
                const izq = document.createElement('div');
                izq.className = 'min-w-0';
                const nombre = document.createElement('p');
                nombre.className = 'text-sm font-bold text-white truncate';
                nombre.textContent = p.nombre;
                const cat = document.createElement('p');
                cat.className = 'text-xs text-slate-500 truncate';
                cat.textContent = p.categoria || 'Sin categoría';
                izq.append(nombre, cat);
                const der = document.createElement('div');
                der.className = 'text-right shrink-0';
                const precio = document.createElement('p');
                precio.className = 'text-sm font-bold text-slate-200';
                precio.textContent = p.precio_texto;
                der.append(precio);
                if (ya) {
                    const marca = document.createElement('p');
                    marca.className = 'text-[10px] font-black uppercase tracking-wider text-primary';
                    marca.textContent = 'Agregado';
                    der.append(marca);
                }
                op.append(izq, der);
                // mousedown: se agrega antes de que el campo pierda el foco
                op.addEventListener('mousedown', (e) => { e.preventDefault(); agregar(p); });
                op.addEventListener('mousemove', () => { if (activo !== i) marcarActivo(i); });
                lista.append(op);
            });
            lista.classList.remove('hidden');
            input.setAttribute('aria-expanded', 'true');
            ponerEstado('resultados', datos.hay_mas
                ? `Se muestran los primeros ${resultados.length} resultados: escribe más letras para afinar.`
                : `${resultados.length} coincidencia(s).`);
        }

        async function buscar(texto) {
            const turno = ++secuencia;
            if (controlador) controlador.abort();
            controlador = new AbortController();
            ultimaBusqueda = texto;
            ponerEstado('cargando', 'Buscando…');
            try {
                const r = await fetch(`${cfg.urlBuscarProductos}?q=${encodeURIComponent(texto)}`, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    signal: controlador.signal,
                });
                if (turno !== secuencia) return; // llegó tarde: hay una búsqueda más reciente
                if (!r.ok) throw new Error(`Error ${r.status}`);
                const datos = await r.json();
                if (turno !== secuencia) return;
                pintarResultados(datos);
            } catch (e) {
                if (turno !== secuencia || e.name === 'AbortError') return;
                cerrarLista();
                ponerEstado('error', 'No se pudo buscar en el catálogo (revisa la conexión).');
            }
        }

        function buscarYa() {
            clearTimeout(temporizador);
            const texto = input.value.trim();
            if (texto.length < MINIMO) {
                secuencia++; // descarta respuestas pendientes
                if (controlador) controlador.abort();
                cerrarLista();
                ponerEstado('inicial', `Escribe al menos ${MINIMO} letras para buscar en el catálogo.`);
                return;
            }
            buscar(texto);
        }

        input.addEventListener('input', () => {
            clearTimeout(temporizador);
            temporizador = setTimeout(buscarYa, ESPERA_MS);
        });
        input.addEventListener('focus', () => {
            if (resultados.length && input.value.trim() === ultimaBusqueda && ultimaBusqueda.length >= MINIMO) {
                lista.classList.remove('hidden');
                input.setAttribute('aria-expanded', 'true');
            }
        });
        input.addEventListener('blur', () => setTimeout(cerrarLista, 120));
        input.addEventListener('keydown', (e) => {
            const abierta = !lista.classList.contains('hidden');
            if (e.key === 'ArrowDown' && abierta) { e.preventDefault(); marcarActivo(activo + 1); }
            else if (e.key === 'ArrowUp' && abierta) { e.preventDefault(); marcarActivo(activo - 1); }
            else if (e.key === 'Enter') {
                // Enter en el buscador nunca envía el formulario de la promoción
                e.preventDefault();
                if (abierta && activo >= 0 && resultados[activo]) agregar(resultados[activo]);
                else buscarYa();
            } else if (e.key === 'Escape' && abierta) { e.preventDefault(); cerrarLista(); }
        });

        function celda(clases, texto) {
            const td = document.createElement('td');
            td.className = clases;
            if (texto !== undefined) td.textContent = texto;
            return td;
        }

        function pintarTabla() {
            const cent = centesimas(porcentaje.value);
            cuerpo.replaceChildren();
            elegidos.forEach((p) => {
                const tr = document.createElement('tr');
                tr.className = 'border-b border-white/5 last:border-b-0';
                tr.dataset.seleccionado = p.id;
                const tdNombre = celda('px-3 py-2 align-top');
                const nombre = document.createElement('p');
                nombre.className = 'font-bold text-white';
                nombre.textContent = p.nombre;
                tdNombre.append(nombre);
                const catMovil = document.createElement('p');
                catMovil.className = 'text-xs text-slate-500 sm:hidden';
                catMovil.textContent = p.categoria || 'Sin categoría';
                tdNombre.append(catMovil);
                if (p.archivado) {
                    const arch = document.createElement('span');
                    arch.className = 'inline-block mt-1 px-1.5 py-0.5 rounded bg-slate-500/20 text-slate-400 text-[10px] font-black uppercase tracking-wider';
                    arch.textContent = 'Archivado';
                    arch.title = 'Producto archivado: se conserva en la promoción, pero ya no se vende.';
                    tdNombre.append(arch);
                }
                const oculto = document.createElement('input');
                oculto.type = 'hidden';
                oculto.name = 'productos[]';
                oculto.value = p.id;
                tdNombre.append(oculto);
                const final = precioConDescuento(p.precio_centavos, cent);
                const tdFinal = celda('px-3 py-2 align-top text-right whitespace-nowrap font-bold ' + (final !== null && final < BigInt(p.precio_centavos) ? 'text-primary' : 'text-slate-400'),
                    final === null ? '—' : pesos(final));
                tdFinal.dataset.precioDescuento = final === null ? '' : String(final);
                const tdAccion = celda('px-3 py-2 align-top text-right');
                const quitar = document.createElement('button');
                quitar.type = 'button';
                quitar.className = 'inline-flex items-center gap-1 px-2 py-1 rounded-lg border border-error/30 text-error text-xs font-bold hover:bg-error/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-error';
                quitar.setAttribute('aria-label', `Quitar ${p.nombre}`);
                quitar.dataset.quitar = p.id;
                const icono = document.createElement('span');
                icono.className = 'material-symbols-outlined text-sm';
                icono.setAttribute('aria-hidden', 'true');
                icono.textContent = 'close';
                const etiqueta = document.createElement('span');
                etiqueta.className = 'hidden sm:inline';
                etiqueta.textContent = 'Quitar';
                quitar.append(icono, etiqueta);
                quitar.addEventListener('click', () => retirar(p.id));
                tdAccion.append(quitar);
                tr.append(
                    tdNombre,
                    celda('px-3 py-2 align-top text-slate-400 hidden sm:table-cell', p.categoria || 'Sin categoría'),
                    celda('px-3 py-2 align-top text-right whitespace-nowrap text-slate-500 line-through', p.precio_texto),
                    tdFinal,
                    tdAccion,
                );
                cuerpo.append(tr);
            });
            total.textContent = String(elegidos.size);
            vacio.classList.toggle('hidden', elegidos.size > 0);
        }

        function agregar(p) {
            if (!p || elegidos.has(p.id)) return; // sin duplicados
            if (elegidos.size >= MAXIMO) {
                ponerEstado('error', `Una promoción admite hasta ${MAXIMO} productos; usa «Categorías completas» o «Todos los productos».`);
                return;
            }
            elegidos.set(p.id, p);
            pintarTabla();
            // La lista sigue abierta (selección sucesiva) y marca el agregado
            if (resultados.length) pintarResultados({ q: ultimaBusqueda, productos: resultados, hay_mas: hayMas });
            const i = resultados.findIndex((r) => r.id === p.id);
            if (i >= 0) marcarActivo(i);
        }

        function retirar(id) {
            elegidos.delete(id);
            pintarTabla();
            if (!lista.classList.contains('hidden')) {
                pintarResultados({ q: ultimaBusqueda, productos: resultados, hay_mas: hayMas });
            }
        }

        porcentaje.addEventListener('input', pintarTabla);

        return {
            limpiar() {
                elegidos.clear();
                resultados = [];
                ultimaBusqueda = '';
                secuencia++;
                if (controlador) controlador.abort();
                clearTimeout(temporizador);
                input.value = '';
                cerrarLista();
                ponerEstado('inicial', `Escribe al menos ${MINIMO} letras para buscar en el catálogo.`);
                pintarTabla();
            },
            cargar(productos) {
                (productos || []).forEach((p) => { if (p && !elegidos.has(p.id)) elegidos.set(p.id, p); });
                pintarTabla();
            },
            refrescar: pintarTabla,
        };
    })();

    function limpiar() {
        form.reset();
        fechasBox.innerHTML = '';
        selector.limpiar();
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
        marcar('categorias', p.categorias);
        p.fechas.forEach(agregarFecha);
        selector.cargar(p.productos);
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
