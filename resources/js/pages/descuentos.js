/**
 * Descuentos programados (resources/views/descuentos/index.blade.php).
 *
 * El formulario solo arma los datos de la promoción; el servidor valida,
 * guarda con control de versión y calcula la vista previa de precios. Nada de
 * lo que se calcula aquí fija precios de venta.
 */
import EsenciaDialogo from '../dialogo.js';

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
        const combo = $('promo-combo-productos');
        const input = $('promo-buscar-producto');
        const flecha = $('promo-desplegar-productos');
        const panel = $('promo-desplegable');
        const lista = $('promo-resultados');
        const estado = $('promo-busqueda-estado');
        const cuerpo = $('promo-productos-seleccionados');
        const vacio = $('promo-sin-seleccion');
        const total = $('promo-seleccionados-total');
        const porcentaje = $('promo-porcentaje');
        const MAXIMO = Number(cfg.maxProductos) || 500;
        const ESPERA_MS = 300;
        const RELLENO_MINIMO = 8; // si quedan menos opciones visibles, se pide el lote siguiente
        const elegidos = new Map(); // id => producto, en orden de selección

        // Lotes recibidos por texto buscado durante esta apertura del formulario:
        // q => { q, productos, hayMas, siguiente }. Evita repetir peticiones al
        // volver al listado inicial después de cada selección.
        const cache = new Map();
        let consulta = null; // lotes del texto que se muestra
        let temporizador = null;
        let secuencia = 0; // cada texto nuevo invalida las respuestas anteriores
        let controlador = null;
        let controladorMas = null;
        let cargandoMas = false;
        let activo = -1;

        const abierto = () => !panel.classList.contains('hidden');
        const visibles = () => (consulta ? consulta.productos.filter((p) => !elegidos.has(p.id)) : []);
        const url = (q, desde) => `${cfg.urlBuscarProductos}?q=${encodeURIComponent(q)}&desde=${desde}`;

        async function pedirJson(q, desde, signal) {
            const r = await fetch(url(q, desde), {
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal,
            });
            if (!r.ok) throw new Error(`Error ${r.status}`);
            return r.json();
        }

        function ponerEstado(tipo, texto, accion) {
            estado.dataset.estado = tipo;
            estado.replaceChildren();
            estado.classList.toggle('text-error', tipo === 'error' || tipo === 'limite');
            estado.classList.toggle('text-slate-400', !(tipo === 'error' || tipo === 'limite'));
            if (tipo === 'cargando' || tipo === 'cargando-mas') {
                const giro = document.createElement('span');
                giro.className = 'inline-block w-3 h-3 border-2 border-primary/30 border-t-primary rounded-full animate-spin';
                giro.setAttribute('aria-hidden', 'true');
                estado.append(giro);
            }
            const t = document.createElement('span');
            t.className = 'min-w-0';
            t.textContent = texto;
            estado.append(t);
            if (accion) {
                const b = document.createElement('button');
                b.type = 'button';
                b.id = accion.id;
                b.className = 'ml-auto font-bold text-primary underline underline-offset-2 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-primary rounded';
                b.textContent = accion.texto;
                b.addEventListener('mousedown', (e) => e.preventDefault()); // el campo conserva el foco
                b.addEventListener('click', () => { accion.hacer(); input.focus(); });
                estado.append(b);
            }
        }

        function estadoDeLista() {
            const hay = visibles().length;
            if (!consulta) return;
            if (cargandoMas) { ponerEstado('cargando-mas', 'Cargando más productos…'); return; }
            if (!hay && !consulta.hayMas) {
                if (!consulta.productos.length) {
                    ponerEstado('vacio', consulta.q ? `Sin coincidencias para «${consulta.q}» entre los productos activos.` : 'No hay productos activos en el catálogo.');
                } else {
                    ponerEstado('vacio', 'Todos los productos de esta lista ya están seleccionados.');
                }
                return;
            }
            ponerEstado('resultados', consulta.hayMas
                ? `${hay} producto(s) en la lista · desplázate para cargar más`
                : `${hay} producto(s) disponibles${consulta.q ? ` para «${consulta.q}»` : ''}`,
            consulta.hayMas ? { id: 'promo-cargar-mas', texto: 'Cargar más', hacer: cargarMas } : null);
        }

        function marcarActivo(i) {
            const opciones = lista.querySelectorAll('[role="option"]');
            if (!opciones.length) { activo = -1; input.removeAttribute('aria-activedescendant'); return; }
            activo = (i + opciones.length) % opciones.length;
            opciones.forEach((o, k) => {
                const sel = k === activo;
                o.setAttribute('aria-selected', sel ? 'true' : 'false');
                o.classList.toggle('bg-primary/15', sel);
                o.classList.toggle('border-l-primary', sel);
            });
            input.setAttribute('aria-activedescendant', opciones[activo].id);
            opciones[activo].scrollIntoView({ block: 'nearest' });
        }

        function opcion(p, i) {
            const op = document.createElement('div');
            op.id = `promo-resultado-${p.id}`;
            op.setAttribute('role', 'option');
            op.setAttribute('aria-selected', 'false');
            op.dataset.productoId = p.id;
            op.className = 'group flex items-center gap-3 px-3 py-2.5 border-b border-white/5 border-l-2 border-l-transparent last:border-b-0 cursor-pointer hover:bg-primary/10';
            const izq = document.createElement('div');
            izq.className = 'min-w-0 flex-1';
            const nombre = document.createElement('p');
            nombre.className = 'text-sm font-bold text-white truncate';
            nombre.textContent = p.nombre;
            const cat = document.createElement('p');
            cat.className = 'text-xs text-slate-500 truncate';
            cat.textContent = p.categoria || 'Sin categoría';
            izq.append(nombre, cat);
            const precio = document.createElement('p');
            precio.className = 'shrink-0 text-sm font-bold text-slate-200 whitespace-nowrap';
            precio.textContent = p.precio_texto;
            const mas = document.createElement('span');
            mas.className = 'material-symbols-outlined shrink-0 text-primary text-xl group-hover:scale-110 transition-transform';
            mas.setAttribute('aria-hidden', 'true');
            mas.textContent = 'add_circle';
            op.append(izq, precio, mas);
            op.title = `Agregar ${p.nombre}`;
            // mousedown: se agrega sin que el campo pierda el foco
            op.addEventListener('mousedown', (e) => { e.preventDefault(); agregar(p); });
            op.addEventListener('mousemove', () => { if (activo !== i) marcarActivo(i); });
            return op;
        }

        function pintarLista() {
            const previo = activo;
            const arriba = lista.scrollTop;
            lista.replaceChildren(...visibles().map(opcion));
            lista.scrollTop = arriba;
            activo = -1;
            if (previo >= 0) marcarActivo(Math.min(previo, visibles().length - 1));
            estadoDeLista();
        }

        function abrir() {
            if (!abierto()) {
                panel.classList.remove('hidden');
                input.setAttribute('aria-expanded', 'true');
                flecha.setAttribute('aria-expanded', 'true');
                flecha.querySelector('[data-flecha]').classList.add('rotate-180');
            }
            const q = input.value.trim();
            if (consulta && consulta.q === q) { pintarLista(); rellenar(); } else usar(q);
        }

        function cerrar() {
            clearTimeout(temporizador);
            panel.classList.add('hidden');
            input.setAttribute('aria-expanded', 'false');
            flecha.setAttribute('aria-expanded', 'false');
            flecha.querySelector('[data-flecha]').classList.remove('rotate-180');
            input.removeAttribute('aria-activedescendant');
            activo = -1;
        }

        /** Muestra el texto q: desde lo ya recibido o con una petición nueva. */
        function usar(q) {
            clearTimeout(temporizador);
            secuencia++;
            if (controlador) controlador.abort();
            if (controladorMas) controladorMas.abort();
            cargandoMas = false;
            activo = -1;
            if (cache.has(q)) {
                consulta = cache.get(q);
                lista.scrollTop = 0;
                pintarLista();
                rellenar();
                return;
            }
            pedirPrimerLote(q);
        }

        async function pedirPrimerLote(q) {
            const turno = secuencia;
            controlador = new AbortController();
            ponerEstado('cargando', q ? `Buscando «${q}»…` : 'Cargando productos…');
            try {
                const datos = await pedirJson(q, 0, controlador.signal);
                if (turno !== secuencia) return; // llegó tarde: hay un texto más reciente
                consulta = { q, productos: datos.productos || [], hayMas: !!datos.hay_mas, siguiente: datos.siguiente };
                cache.set(q, consulta);
                lista.scrollTop = 0;
                pintarLista();
                rellenar();
            } catch (e) {
                if (turno !== secuencia || e.name === 'AbortError') return;
                consulta = null;
                lista.replaceChildren();
                ponerEstado('error', 'No se pudo cargar el catálogo (revisa la conexión).',
                    { id: 'promo-busqueda-reintentar', texto: 'Reintentar', hacer: () => usar(input.value.trim()) });
            }
        }

        /** Lote siguiente del texto que se muestra (al desplazarse o con el teclado). */
        async function cargarMas() {
            if (!consulta || !consulta.hayMas || cargandoMas) return;
            const turno = secuencia;
            const actual = consulta;
            cargandoMas = true;
            controladorMas = new AbortController();
            estadoDeLista();
            try {
                const datos = await pedirJson(actual.q, actual.siguiente, controladorMas.signal);
                if (turno !== secuencia) return;
                const ya = new Set(actual.productos.map((p) => p.id));
                (datos.productos || []).forEach((p) => { if (!ya.has(p.id)) actual.productos.push(p); });
                actual.hayMas = !!datos.hay_mas;
                actual.siguiente = datos.siguiente;
                cargandoMas = false;
                pintarLista();
                rellenar();
            } catch (e) {
                if (turno !== secuencia || e.name === 'AbortError') return;
                cargandoMas = false;
                ponerEstado('error', 'No se pudieron cargar más productos.',
                    { id: 'promo-busqueda-reintentar', texto: 'Reintentar', hacer: cargarMas });
            }
        }

        /** Pide el lote siguiente si la lista quedó corta (p. ej. por productos ya elegidos). */
        function rellenar() {
            if (!abierto() || !consulta || !consulta.hayMas || cargandoMas) return;
            const sinDesplazar = lista.scrollHeight <= lista.clientHeight + 40;
            if (visibles().length < RELLENO_MINIMO || sinDesplazar) cargarMas();
        }

        lista.addEventListener('scroll', () => {
            if (lista.scrollTop + lista.clientHeight >= lista.scrollHeight - 48) cargarMas();
        });

        input.addEventListener('input', () => {
            if (!abierto()) {
                panel.classList.remove('hidden');
                input.setAttribute('aria-expanded', 'true');
                flecha.setAttribute('aria-expanded', 'true');
                flecha.querySelector('[data-flecha]').classList.add('rotate-180');
            }
            clearTimeout(temporizador);
            temporizador = setTimeout(() => usar(input.value.trim()), ESPERA_MS);
        });
        input.addEventListener('click', () => { if (!abierto()) abrir(); });
        flecha.addEventListener('mousedown', (e) => e.preventDefault());
        flecha.addEventListener('click', () => {
            if (abierto()) { cerrar(); return; }
            input.focus();
            abrir();
        });
        // Cerrar al pulsar fuera del campo y su lista, o al salir con Tab
        document.addEventListener('pointerdown', (e) => { if (abierto() && !combo.contains(e.target)) cerrar(); }, true);
        combo.addEventListener('focusout', (e) => { if (e.relatedTarget && !combo.contains(e.relatedTarget)) cerrar(); });
        input.addEventListener('keydown', (e) => {
            const n = lista.querySelectorAll('[role="option"]').length;
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (!abierto()) { abrir(); return; }
                if (activo >= n - 1 && consulta && consulta.hayMas) { cargarMas(); return; }
                marcarActivo(activo + 1);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (abierto()) marcarActivo(activo <= 0 ? n - 1 : activo - 1);
            } else if (e.key === 'Enter') {
                // Enter en el selector nunca envía el formulario de la promoción
                e.preventDefault();
                if (!abierto()) { abrir(); return; }
                const p = visibles()[activo];
                if (p) agregar(p);
            } else if (e.key === 'Escape' && abierto()) {
                e.preventDefault();
                e.stopPropagation();
                cerrar();
            }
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
                ponerEstado('limite', `Una promoción admite hasta ${MAXIMO} productos; usa «Categorías completas» o «Todos los productos».`);
                return;
            }
            elegidos.set(p.id, p);
            pintarTabla();
            input.focus();
            // El dropdown sigue abierto para seguir agregando; el campo vuelve al listado inicial
            if (input.value !== '') {
                input.value = '';
                usar('');
            } else {
                pintarLista();
                rellenar();
            }
        }

        function retirar(id) {
            elegidos.delete(id);
            pintarTabla();
            if (abierto()) pintarLista();
        }

        porcentaje.addEventListener('input', pintarTabla);

        return {
            limpiar() {
                elegidos.clear();
                cache.clear();
                consulta = null;
                secuencia++;
                if (controlador) controlador.abort();
                if (controladorMas) controladorMas.abort();
                cargandoMas = false;
                clearTimeout(temporizador);
                input.value = '';
                lista.replaceChildren();
                cerrar();
                ponerEstado('inicial', '');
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

    // ------------------------------------------------------------------
    // Envíos y avisos (componente de diálogos de Esencia Retro, sin alert/confirm)
    // ------------------------------------------------------------------
    const CLAVE_MENSAJE = 'descuentos.mensaje';

    class FalloEnvio extends Error {
        constructor(tipo, mensajes, estado, codigo) {
            super(mensajes[0] || 'No se pudo completar la operación.');
            this.tipo = tipo; // validacion | conflicto | red | sesion | permiso | servidor
            this.mensajes = mensajes;
            this.estado = estado;
            this.codigo = codigo;
        }
    }

    function mostrarErrorEnFormulario(mensajes) {
        errorBox.replaceChildren();
        if (mensajes.length > 1) {
            const ul = document.createElement('ul');
            ul.className = 'list-disc pl-5 space-y-1';
            mensajes.forEach((m) => { const li = document.createElement('li'); li.textContent = m; ul.append(li); });
            errorBox.append(ul);
        } else {
            errorBox.textContent = mensajes[0] || '';
        }
        errorBox.classList.remove('hidden');
    }

    async function enviar(url, datos) {
        let r;
        try {
            r = await fetch(url, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: datos,
                credentials: 'same-origin',
            });
        } catch (e) {
            throw new FalloEnvio('red', ['No se recibió respuesta del servidor. Revisa la conexión y vuelve a intentarlo; si el cambio alcanzó a guardarse, lo verás al recargar la página.'], 0, null);
        }
        let cuerpo = {};
        try { cuerpo = await r.json(); } catch (e) { cuerpo = {}; }
        if (r.ok) return cuerpo;
        const errores = cuerpo.errors ? Object.values(cuerpo.errors).flat().map(String) : [];
        if (r.status === 422) throw new FalloEnvio('validacion', errores.length ? errores : [cuerpo.message || 'Revisa los datos de la promoción.'], 422, null);
        if (r.status === 409) throw new FalloEnvio('conflicto', [cuerpo.message || 'La promoción cambió mientras la editabas.'], 409, cuerpo.codigo || null);
        if (r.status === 419) throw new FalloEnvio('sesion', ['La sesión expiró. Recarga la página e inicia sesión de nuevo si es necesario.'], 419, null);
        if (r.status === 403) throw new FalloEnvio('permiso', [cuerpo.message || 'No tienes permiso para administrar descuentos.'], 403, null);
        throw new FalloEnvio('servidor', [cuerpo.message || `El servidor no pudo completar la operación (error ${r.status}).`], r.status, null);
    }

    /** Muestra el fallo con el diálogo; en conflictos ofrece recargar la versión vigente. */
    async function mostrarFallo(e, { enFormulario = false } = {}) {
        const fallo = e instanceof FalloEnvio ? e : new FalloEnvio('servidor', [String(e && e.message || e)], 0, null);
        if (enFormulario) mostrarErrorEnFormulario(fallo.mensajes);
        if (fallo.tipo === 'conflicto') {
            const recargar = await EsenciaDialogo.confirmar({
                tipo: 'aviso',
                titulo: 'La promoción cambió',
                mensaje: [fallo.mensajes[0] + ' Recarga para ver la versión vigente antes de volver a intentarlo.'],
                confirmar: 'Recargar',
                cancelar: enFormulario ? 'Seguir editando' : 'Cerrar',
            });
            if (recargar) window.location.reload();
            return;
        }
        const titulos = { validacion: 'Revisa la promoción', red: 'Sin conexión', sesion: 'Sesión expirada', permiso: 'Acceso denegado', servidor: 'No se pudo completar' };
        await EsenciaDialogo.avisar({ tipo: 'error', titulo: titulos[fallo.tipo] || 'Error', mensaje: fallo.mensajes });
    }

    /** El mensaje de éxito se muestra tras recargar, con el mismo estilo de los avisos de la página. */
    function recargarConMensaje(texto) {
        try { sessionStorage.setItem(CLAVE_MENSAJE, texto || 'Cambios guardados.'); } catch (e) { /* sin almacenamiento */ }
        window.location.reload();
    }
    (function mostrarMensajePendiente() {
        let texto = null;
        try { texto = sessionStorage.getItem(CLAVE_MENSAJE); sessionStorage.removeItem(CLAVE_MENSAJE); } catch (e) { texto = null; }
        const cabecera = document.querySelector('#descuentos-pagina > header');
        if (!texto || !cabecera) return;
        const envoltura = document.createElement('div');
        envoltura.className = 'px-6 md:px-10 mb-4';
        const aviso = document.createElement('div');
        aviso.className = 'p-3 rounded bg-emerald-700/10 text-emerald-300';
        aviso.setAttribute('role', 'status');
        aviso.id = 'descuentos-mensaje';
        aviso.textContent = texto;
        envoltura.append(aviso);
        cabecera.after(envoltura);
    })();

    // Activar, desactivar y archivar: la confirmación la pide el componente de
    // diálogos (data-confirmar); Cancelar no envía nada. Luego se envía por fetch.
    document.querySelectorAll('form[data-accion-promocion]').forEach((f) => f.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (f.dataset.enviando === '1') return;
        f.dataset.enviando = '1';
        f.querySelectorAll('button').forEach((b) => { b.disabled = true; });
        try {
            const r = await enviar(f.action, new FormData(f));
            recargarConMensaje(r.message);
        } catch (err) {
            f.dataset.enviando = '0';
            f.querySelectorAll('button').forEach((b) => { b.disabled = false; });
            await mostrarFallo(err);
        }
    }));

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
            await mostrarFallo(e, { enFormulario: true });
        }
    });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (form.dataset.enviando === '1') return;
        errorBox.classList.add('hidden');
        const guardar = form.querySelector('button[type="submit"]');
        form.dataset.enviando = '1';
        if (guardar) guardar.disabled = true;
        try {
            const r = await enviar(form.action, datosFormulario());
            recargarConMensaje(r.message);
        } catch (err) {
            form.dataset.enviando = '0';
            if (guardar) guardar.disabled = false;
            await mostrarFallo(err, { enFormulario: true });
        }
    });
})();
