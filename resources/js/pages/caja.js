/**
 * Caja POS — venta directa (sin pedido de mesa).
 *
 * Reglas del navegador (el servidor las vuelve a validar todas):
 * - Solo se venden productos activos del catálogo recibido; el precio mostrado
 *   es informativo: el servidor usa el precio autorizado y rechaza la venta si el
 *   total cambió (precio_cambiado).
 * - Cada venta es una operación lógica con su propia clave de idempotencia. La
 *   clave y los datos exactos se guardan ANTES de enviar y se conservan mientras
 *   no se conozca el resultado (sin respuesta, error de red o 5xx): el reintento
 *   envía lo mismo y el servidor devuelve la venta ya registrada en lugar de
 *   duplicarla. Mientras haya una venta con resultado desconocido no se puede
 *   iniciar otra (también tras recargar la página o desde otra pestaña).
 * - La operación pendiente pertenece al usuario de la sesión (clave de almacenamiento
 *   y campo "usuario"): otra persona que inicie sesión en el navegador no la ve ni
 *   la reenvía; el usuario original la recupera al volver a entrar.
 * - Sesión expirada (401/419) o acceso denegado (403) al verificar NO prueban que la
 *   venta no se registró: la operación se conserva hasta obtener una respuesta.
 * - También se listan aquí los cobros de mesa sin confirmar del usuario, para
 *   verificarlos aunque el pedido ya no aparezca como pendiente.
 * - Solo una venta nueva genera una clave nueva.
 * - El recibo se muestra únicamente con el id de la factura confirmada.
 * - Los nombres de productos se insertan siempre como texto (nunca como HTML).
 */
import EsenciaDialogo from '../dialogo.js';
import {
    anchoPreferido,
    cerrarVentana,
    guardarAncho,
    mostrarRecibo,
    prepararVentana,
    urlRecibo,
} from '../pos-printer.js';
import {
    clasificarRespuesta,
    cobrosPendientesDe,
    descartarCobrosAntiguos,
    enviarCobroPendiente,
    leerRespuesta,
    mensajeDeRespuesta,
    mensajeDesconocido,
    olvidarCobroPendiente,
} from '../cobros-pendientes.js';

const $ = (id) => document.getElementById(id);

const configEl = $('caja-config');
if (configEl) {
    iniciarCaja(JSON.parse(configEl.textContent || '{}'));
}

function iniciarCaja(cfg) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    const catalogo = Array.isArray(cfg.catalogo) ? cfg.catalogo : [];
    const porId = new Map(catalogo.map((p) => [Number(p.id), p]));
    const bebidas = catalogo.filter((p) => !p.es_petaco);

    const CLAVE_PENDIENTE = `esencia.caja.ventaPendiente.${cfg.usuarioId}`;
    const CLAVE_BORRADOR = `esencia.caja.borrador.${cfg.usuarioId}`;
    const CLAVE_ULTIMA = `esencia.caja.ultimaVenta.${cfg.usuarioId}`;
    const MAX_CANTIDAD = 1000;

    // ---- Estado -------------------------------------------------------------
    let lineas = []; // [{producto_id, cantidad, componentes:[{producto_id, cantidad}], abierta}]
    let mesa = null; // {id, nombre} (solo si vino de una precarga)
    let enviando = false;

    // ---- Dinero (centavos enteros, sin float) --------------------------------
    function centavosDesdeDecimal(texto) {
        const m = String(texto ?? '').trim().match(/^(\d+)(?:\.(\d{1,2}))?$/);
        if (!m) return 0;
        return Number(m[1]) * 100 + Number((m[2] || '0').padEnd(2, '0'));
    }
    function decimalDesdeCentavos(c) {
        return `${Math.floor(c / 100)}.${String(c % 100).padStart(2, '0')}`;
    }
    function pesos(c) {
        const entero = new Intl.NumberFormat('es-CO').format(Math.floor(c / 100));
        return '$' + entero + (c % 100 ? ',' + String(c % 100).padStart(2, '0') : '');
    }
    /** Monto escrito por el cajero ("50.000" o "50.000,50") a centavos; null si es inválido. */
    function leerMonto(input) {
        const texto = String(input.value || '').trim().replace(/\s|\$/g, '');
        if (texto === '') return 0;
        const m = texto.replace(/\./g, '').match(/^(\d{1,13})(?:,(\d{1,2}))?$/);
        if (!m) return null;
        return Number(m[1]) * 100 + Number((m[2] || '0').padEnd(2, '0'));
    }
    function escribirMonto(input, centavos) {
        input.value = centavos > 0 ? pesos(centavos).slice(1) : '';
    }
    function formatearAlEscribir(input) {
        const limpio = String(input.value).replace(/[^\d,]/g, '');
        const [entero, ...resto] = limpio.split(',');
        const decimales = resto.join('').slice(0, 2);
        const enteroFmt = entero ? new Intl.NumberFormat('es-CO').format(Number(entero.slice(0, 13))) : '';
        input.value = enteroFmt + (limpio.includes(',') ? ',' + decimales : '');
    }

    // ---- Almacenamiento -------------------------------------------------------
    const leerJson = (almacen, clave) => {
        try { return JSON.parse(almacen.getItem(clave) || 'null'); } catch (e) { return null; }
    };
    const escribirJson = (almacen, clave, valor) => {
        try {
            if (valor === null) almacen.removeItem(clave);
            else almacen.setItem(clave, JSON.stringify(valor));
        } catch (e) { /* almacenamiento no disponible */ }
    };
    // Solo se acepta la operación si pertenece al usuario de esta sesión
    const pendiente = () => {
        const op = leerJson(localStorage, CLAVE_PENDIENTE);
        return op && typeof op.clave === 'string' && Number(op.usuario) === Number(cfg.usuarioId) ? op : null;
    };
    const guardarBorrador = () => escribirJson(sessionStorage, CLAVE_BORRADOR, { lineas, mesa });

    function nuevaClave() {
        if (window.crypto?.randomUUID) return 'venta-' + window.crypto.randomUUID();
        const bytes = new Uint8Array(16);
        window.crypto.getRandomValues(bytes);
        return 'venta-' + Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    }

    // ---- Elementos -------------------------------------------------------------
    const el = {
        aviso: $('caja-aviso'),
        pendiente: $('caja-pendiente'),
        pendienteTexto: $('caja-pendiente-texto'),
        verificar: $('btn-verificar-pendiente'),
        formulario: $('caja-formulario'),
        buscar: $('caja-buscar'),
        resultados: $('caja-resultados'),
        cuerpo: $('caja-body'),
        vacio: $('caja-vacio'),
        mesa: $('caja-mesa'),
        mesaNombre: $('caja-mesa-nombre'),
        quitarMesa: $('btn-quitar-mesa'),
        total: $('caja-total'),
        recibido: $('caja-recibido'),
        falta: $('caja-falta'),
        cambio: $('caja-cambio'),
        neto: $('caja-neto'),
        efectivo: $('p-efectivo'),
        tarjeta: $('p-tarjeta'),
        qr: $('p-qr'),
        cobrar: $('btn-cobrar'),
        vaciar: $('btn-vaciar'),
        abrirRecibo: $('chk-abrir-recibo'),
        ancho: $('sel-ancho'),
        resultado: $('caja-resultado'),
        imprimir: $('btn-imprimir'),
        consultar: $('btn-consultar'),
        nuevaVenta: $('btn-nueva-venta'),
        ultima: $('caja-ultima'),
        ultimaTexto: $('caja-ultima-texto'),
        reimprimirUltima: $('btn-reimprimir-ultima'),
        cobrosMesa: $('caja-cobros-mesa'),
        cobrosMesaLista: $('caja-cobros-mesa-lista'),
    };
    const camposPago = [el.efectivo, el.tarjeta, el.qr];

    // ---- Mensajes --------------------------------------------------------------
    function avisar(texto, tipo = 'error', accion = null) {
        el.aviso.replaceChildren();
        if (!texto) {
            el.aviso.classList.add('hidden');
            return;
        }
        el.aviso.dataset.tipo = tipo;
        const p = document.createElement('p');
        p.textContent = texto;
        el.aviso.appendChild(p);
        if (accion) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'mt-2 px-3 py-1.5 rounded-lg bg-white/10 border border-white/20 text-white text-xs font-bold';
            b.textContent = accion.texto;
            b.addEventListener('click', accion.alHacerClic);
            el.aviso.appendChild(b);
        }
        el.aviso.classList.remove('hidden');
        el.aviso.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }
    const recargar = { texto: 'Recargar la pantalla', alHacerClic: () => window.location.reload() };

    // ---- Totales ----------------------------------------------------------------
    function totalCentavos() {
        return lineas.reduce((suma, l) => {
            const p = porId.get(l.producto_id);
            return suma + (p ? centavosDesdeDecimal(p.precio) * l.cantidad : 0);
        }, 0);
    }
    function montos() {
        return { efectivo: leerMonto(el.efectivo), tarjeta: leerMonto(el.tarjeta), qr: leerMonto(el.qr) };
    }
    function actualizarTotales() {
        const total = totalCentavos();
        const m = montos();
        const validos = m.efectivo !== null && m.tarjeta !== null && m.qr !== null;
        const recibido = validos ? m.efectivo + m.tarjeta + m.qr : 0;
        const cambio = validos ? Math.max(0, recibido - total) : 0;
        el.total.textContent = pesos(total);
        el.recibido.textContent = validos ? pesos(recibido) : '—';
        el.falta.textContent = validos ? pesos(Math.max(0, total - recibido)) : '—';
        el.falta.closest('[data-resumen]')?.classList.toggle('text-error', validos && recibido < total);
        el.cambio.textContent = pesos(cambio);
        el.neto.textContent = validos ? pesos(Math.max(0, m.efectivo - cambio)) : '—';
        camposPago.forEach((input) => input.classList.toggle('ring-2', leerMonto(input) === null));
        camposPago.forEach((input) => input.classList.toggle('ring-error', leerMonto(input) === null));
    }

    // ---- Búsqueda -----------------------------------------------------------------
    const normalizar = (t) => String(t || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();

    function textoDisponible(p) {
        if (p.disponible === null || p.disponible === undefined) return '';
        return p.disponible > 0 ? `Disp.: ${p.disponible}` : 'Sin inventario';
    }

    function mostrarResultados() {
        const q = normalizar(el.buscar.value);
        el.resultados.replaceChildren();
        if (q === '') {
            el.resultados.classList.add('hidden');
            return;
        }
        const encontrados = catalogo
            .filter((p) => normalizar(p.nombre).includes(q) || String(p.id) === q)
            .slice(0, 30);
        if (!encontrados.length) {
            const vacio = document.createElement('p');
            vacio.className = 'p-3 text-sm text-slate-400';
            vacio.textContent = 'No hay productos activos con ese nombre.';
            el.resultados.appendChild(vacio);
        }
        encontrados.forEach((p) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'caja-resultado w-full text-left px-3 py-2.5 flex items-center justify-between gap-3 hover:bg-primary/10 focus:bg-primary/10 focus:outline-none';
            b.dataset.productoId = p.id;
            const nombre = document.createElement('span');
            nombre.className = 'font-semibold text-white';
            nombre.textContent = p.nombre + (p.es_petaco ? ' · Petaco' : '');
            const derecha = document.createElement('span');
            derecha.className = 'text-xs text-right whitespace-nowrap';
            const precio = document.createElement('span');
            precio.className = 'block text-primary font-bold';
            precio.append(...nodosPrecio(p));
            const disp = document.createElement('span');
            disp.className = 'block ' + (p.disponible === 0 ? 'text-error' : 'text-slate-400');
            disp.textContent = textoDisponible(p);
            derecha.append(precio, disp);
            b.append(nombre, derecha);
            b.addEventListener('click', () => agregar(p.id));
            el.resultados.appendChild(b);
        });
        el.resultados.classList.remove('hidden');
    }

    // ---- Líneas ---------------------------------------------------------------------
    function agregar(productoId) {
        if (bloqueado()) return;
        const p = porId.get(Number(productoId));
        if (!p) return;
        if (p.disponible === 0) {
            avisar(`No hay inventario disponible de ${p.nombre}.`);
            return;
        }
        const existente = lineas.find((l) => l.producto_id === p.id);
        if (existente) {
            existente.cantidad = Math.min(MAX_CANTIDAD, existente.cantidad + 1);
        } else {
            lineas.push({ producto_id: p.id, cantidad: 1, componentes: [], abierta: !!p.es_petaco });
        }
        avisar('');
        el.buscar.value = '';
        mostrarResultados();
        renderizar();
        el.buscar.focus();
    }

    function quitar(indice) {
        lineas.splice(indice, 1);
        renderizar();
    }

    function botonPequeno(texto, titulo, alHacerClic, clase = '') {
        const b = document.createElement('button');
        b.type = 'button';
        b.title = titulo;
        b.setAttribute('aria-label', titulo);
        b.className = 'caja-btn ' + clase;
        b.textContent = texto;
        b.addEventListener('click', alHacerClic);
        return b;
    }

    function filaComponentes(linea) {
        const tr = document.createElement('tr');
        tr.className = 'caja-componentes';
        const td = document.createElement('td');
        td.colSpan = 5;
        const caja = document.createElement('div');
        caja.className = 'pl-4 py-2 space-y-2';
        const titulo = document.createElement('p');
        titulo.className = 'text-xs text-slate-400';
        titulo.textContent = 'Bebidas del petaco (descuentan inventario; el precio del petaco no cambia):';
        caja.appendChild(titulo);

        linea.componentes.forEach((c, i) => {
            const fila = document.createElement('div');
            fila.className = 'flex items-center gap-2 flex-wrap';
            const select = document.createElement('select');
            select.className = 'caja-componente-producto flex-1 min-w-[10rem]';
            select.setAttribute('aria-label', 'Bebida');
            const opcionVacia = document.createElement('option');
            opcionVacia.value = '';
            opcionVacia.textContent = 'Selecciona una bebida…';
            select.appendChild(opcionVacia);
            bebidas.forEach((b) => {
                const o = document.createElement('option');
                o.value = b.id;
                o.textContent = b.nombre + (b.disponible === 0 ? ' (sin inventario)' : '');
                if (Number(c.producto_id) === b.id) o.selected = true;
                select.appendChild(o);
            });
            select.addEventListener('change', () => {
                c.producto_id = select.value ? Number(select.value) : null;
                guardarBorrador();
            });
            const cant = document.createElement('input');
            cant.type = 'number';
            cant.min = '1';
            cant.max = String(MAX_CANTIDAD);
            cant.step = '1';
            cant.value = c.cantidad;
            cant.className = 'caja-componente-cantidad w-20';
            cant.setAttribute('aria-label', 'Cantidad de la bebida');
            cant.addEventListener('change', () => {
                c.cantidad = Math.max(1, Math.min(MAX_CANTIDAD, parseInt(cant.value, 10) || 1));
                cant.value = c.cantidad;
                guardarBorrador();
            });
            fila.append(select, cant, botonPequeno('Quitar', 'Quitar bebida', () => {
                linea.componentes.splice(i, 1);
                renderizar();
            }));
            caja.appendChild(fila);
        });

        caja.appendChild(botonPequeno('+ Agregar bebida', 'Agregar bebida al petaco', () => {
            linea.componentes.push({ producto_id: null, cantidad: 1 });
            renderizar();
        }, 'text-primary'));
        td.appendChild(caja);
        tr.appendChild(td);
        return tr;
    }

    function renderizar() {
        el.cuerpo.replaceChildren();
        lineas.forEach((linea, indice) => {
            const p = porId.get(linea.producto_id);
            const tr = document.createElement('tr');
            tr.dataset.productoId = linea.producto_id;

            const tdNombre = document.createElement('td');
            const nombre = document.createElement('div');
            nombre.className = 'font-bold text-white';
            nombre.textContent = p ? p.nombre : `Producto #${linea.producto_id}`;
            tdNombre.appendChild(nombre);
            if (p?.disponible !== null && p?.disponible !== undefined && linea.cantidad > p.disponible) {
                const alerta = document.createElement('div');
                alerta.className = 'text-xs text-error';
                alerta.textContent = `Solo hay ${p.disponible} disponibles en inventario.`;
                tdNombre.appendChild(alerta);
            }
            if (p?.es_petaco) {
                tdNombre.appendChild(botonPequeno(
                    `Bebidas (${linea.componentes.filter((c) => c.producto_id).length})`,
                    'Elegir las bebidas del petaco',
                    () => { linea.abierta = !linea.abierta; renderizar(); },
                    'mt-1 text-amber-300 text-xs'
                ));
            }

            const tdCantidad = document.createElement('td');
            const grupo = document.createElement('div');
            grupo.className = 'flex items-center gap-1';
            const cant = document.createElement('input');
            cant.type = 'number';
            cant.inputMode = 'numeric';
            cant.min = '1';
            cant.max = String(MAX_CANTIDAD);
            cant.step = '1';
            cant.value = linea.cantidad;
            cant.className = 'caja-cant w-16';
            cant.setAttribute('aria-label', 'Cantidad');
            cant.addEventListener('change', () => {
                const n = parseInt(cant.value, 10);
                linea.cantidad = Number.isFinite(n) ? Math.max(1, Math.min(MAX_CANTIDAD, n)) : 1;
                renderizar();
            });
            grupo.append(
                botonPequeno('−', 'Restar uno', () => { if (linea.cantidad > 1) { linea.cantidad -= 1; renderizar(); } }),
                cant,
                botonPequeno('+', 'Sumar uno', () => { if (linea.cantidad < MAX_CANTIDAD) { linea.cantidad += 1; renderizar(); } })
            );
            tdCantidad.appendChild(grupo);

            const precio = p ? centavosDesdeDecimal(p.precio) : 0;
            const tdPrecio = document.createElement('td');
            tdPrecio.className = 'text-right whitespace-nowrap';
            if (p) tdPrecio.append(...nodosPrecio(p)); else tdPrecio.textContent = pesos(precio);
            const tdSub = document.createElement('td');
            tdSub.className = 'caja-sub text-right whitespace-nowrap';
            tdSub.textContent = pesos(precio * linea.cantidad);
            const tdQuitar = document.createElement('td');
            tdQuitar.className = 'text-right';
            tdQuitar.appendChild(botonPequeno('Quitar', 'Quitar producto de la venta', () => quitar(indice), 'remove-row'));

            tr.append(tdNombre, tdCantidad, tdPrecio, tdSub, tdQuitar);
            el.cuerpo.appendChild(tr);
            if (p?.es_petaco && linea.abierta) {
                el.cuerpo.appendChild(filaComponentes(linea));
            }
        });
        el.vacio.classList.toggle('hidden', lineas.length > 0);
        if (mesa) {
            el.mesaNombre.textContent = mesa.nombre;
            el.mesa.classList.remove('hidden');
        } else {
            el.mesa.classList.add('hidden');
        }
        guardarBorrador();
        actualizarTotales();
        aplicarBloqueo();
    }

    // ---- Bloqueo por venta con resultado desconocido ------------------------------
    function bloqueado() {
        return enviando || !!pendiente();
    }
    function aplicarBloqueo() {
        const op = pendiente();
        const bloquear = enviando || !!op;
        el.formulario.classList.toggle('opacity-60', bloquear);
        el.formulario.querySelectorAll('input, select, button').forEach((c) => { c.disabled = bloquear; });
        el.cobrar.disabled = bloquear;
        if (op && !enviando) {
            const hora = new Date(op.creada).toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit' });
            el.pendienteTexto.textContent = `Hay una venta de ${pesos(op.total)} (iniciada a las ${hora}) cuyo resultado no se pudo confirmar. `
                + 'Verifícala antes de iniciar otra venta: se reenvía con los mismos datos y, si ya se registró, no se duplica.';
            el.pendiente.classList.remove('hidden');
            el.verificar.disabled = false;
        } else {
            el.pendiente.classList.add('hidden');
        }
    }

    // ---- Cobro ------------------------------------------------------------------------
    function validarVenta() {
        if (!lineas.length) return 'Agrega al menos un producto a la venta.';
        for (const l of lineas) {
            const p = porId.get(l.producto_id);
            if (!p) return 'Uno de los productos ya no está disponible. Quítalo de la venta.';
            if (!Number.isInteger(l.cantidad) || l.cantidad < 1 || l.cantidad > MAX_CANTIDAD) return `Cantidad inválida para ${p.nombre}.`;
            if (l.componentes.some((c) => !c.producto_id)) return `Selecciona la bebida de cada fila del petaco ${p.nombre} o quita la fila vacía.`;
            const ids = l.componentes.map((c) => c.producto_id);
            if (new Set(ids).size !== ids.length) return `Una bebida está repetida en el petaco ${p.nombre}: agrúpala en una sola fila.`;
        }
        const m = montos();
        if (m.efectivo === null || m.tarjeta === null || m.qr === null) return 'Revisa los montos: usa solo números (p. ej. 50.000).';
        const total = totalCentavos();
        const recibido = m.efectivo + m.tarjeta + m.qr;
        if (recibido < total) return `Falta dinero: se recibieron ${pesos(recibido)} de ${pesos(total)} (faltan ${pesos(total - recibido)}).`;
        if (m.tarjeta + m.qr > total) return `Tarjeta y QR no pueden superar el total (${pesos(total)}): el cambio solo se entrega en efectivo.`;
        return null;
    }

    /**
     * Precio vigente de un producto del catálogo: con promoción muestra el original
     * tachado, el porcentaje y el precio final (informativo; lo fija el servidor).
     */
    function nodosPrecio(p) {
        const final = document.createTextNode(pesos(centavosDesdeDecimal(p.precio)));
        if (!p.porcentaje) return [final];
        const original = document.createElement('s');
        original.className = 'text-slate-500 font-normal mr-1';
        original.textContent = pesos(centavosDesdeDecimal(p.precio_original));
        const badge = document.createElement('span');
        badge.className = 'px-1 rounded bg-primary/20 text-primary text-[10px] font-black mr-1';
        badge.textContent = '−' + String(Number(p.porcentaje)).replace('.', ',') + '%';
        badge.title = p.promocion || '';
        badge.dataset.promocion = p.promocion || '';
        return [original, badge, final];
    }

    function construirOperacion() {
        const m = montos();
        const total = totalCentavos();
        const invoice = {
            items: lineas.map((l) => ({
                producto_id: l.producto_id,
                cantidad: l.cantidad,
                componentes: l.componentes.map((c) => ({ producto_id: c.producto_id, cantidad: c.cantidad })),
                // Precio unitario que vio el cajero: si cambió (promoción o catálogo), el servidor rechaza
                ...(porId.get(Number(l.producto_id)) ? { precio_esperado: porId.get(Number(l.producto_id)).precio } : {}),
            })),
            monto_efectivo: decimalDesdeCentavos(m.efectivo),
            monto_tarjeta: decimalDesdeCentavos(m.tarjeta),
            monto_qr: decimalDesdeCentavos(m.qr),
            total: decimalDesdeCentavos(total),
            turno_id: cfg.turnoId,
        };
        if (mesa) invoice.mesa_id = mesa.id;
        return {
            clave: nuevaClave(),
            usuario: cfg.usuarioId,
            cuerpo: { invoice },
            total,
            montos: m,
            creada: Date.now(),
        };
    }

    async function enviar(op, ventana) {
        enviando = true;
        aplicarBloqueo();
        avisar('');
        if (window.showLoader) window.showLoader('Registrando la venta...');
        let respuesta = null;
        let lectura = { datos: {}, jsonValido: false };
        try {
            respuesta = await fetch(cfg.urlVenta, {
                method: 'POST',
                credentials: 'same-origin',
                noLoader: true,
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrf,
                    'Idempotency-Key': op.clave,
                },
                body: JSON.stringify(op.cuerpo),
            });
            lectura = await leerRespuesta(respuesta);
        } catch (e) {
            respuesta = null;
        } finally {
            if (window.hideLoader) window.hideLoader();
            enviando = false;
        }
        const datos = lectura.datos;
        const r = clasificarRespuesta(respuesta, datos, lectura.jsonValido);

        if (r.estado === 'confirmado') {
            escribirJson(localStorage, CLAVE_PENDIENTE, null);
            ventaConfirmada(op, datos, ventana);
            return;
        }

        if (r.estado === 'desconocido') {
            // Resultado desconocido (red, 5xx, saturación, sesión, 403, redirección, 200 sin
            // confirmación, JSON inválido): se conserva la operación (misma clave, mismos datos).
            cerrarVentana(ventana);
            aplicarBloqueo();
            const mensaje = mensajeDesconocido(r, 'la venta', datos) + ' Pulsa "Verificar venta" para comprobarla.';
            avisar(mensaje, 'error', r.motivo === 'sesion' ? recargar : undefined);
            return;
        }

        // Rechazo definitivo del servidor (JSON de error 400/404/409/410/422): la venta NO
        // se registró; se puede corregir y reintentar
        escribirJson(localStorage, CLAVE_PENDIENTE, null);
        cerrarVentana(ventana);
        aplicarBloqueo();
        ventaRechazada(r.status, datos);
    }

    function ventaRechazada(estado, datos) {
        let mensaje = datos?.message || '';
        if (datos?.errors) {
            const primero = Object.values(datos.errors)[0];
            if (Array.isArray(primero) && primero.length) mensaje = primero[0];
        }
        const codigo = datos?.codigo;
        if (estado === 419) {
            avisar('La sesión expiró. Recarga la pantalla e inicia sesión si es necesario: la venta NO se registró y tus productos se conservan.', 'error', recargar);
        } else if (estado === 401) {
            avisar('Tu sesión terminó. Inicia sesión de nuevo: la venta NO se registró.', 'error', recargar);
        } else if (codigo === 'caja_cerrada') {
            avisar('La caja está cerrada: la venta NO se registró. El administrador debe abrir caja.', 'error', recargar);
        } else if (codigo === 'turno_cambiado') {
            avisar(mensaje, 'error', recargar);
        } else if (codigo === 'precio_cambiado') {
            avisar(mensaje + ' Recarga para ver los precios vigentes (tus productos se conservan).', 'error', recargar);
        } else if (codigo === 'producto_no_disponible') {
            avisar(mensaje + ' Quítalo de la venta o recarga para actualizar el catálogo.', 'error', recargar);
        } else if (codigo === 'inventario_insuficiente') {
            avisar(mensaje);
        } else if (estado === 403) {
            avisar(mensaje || 'No tienes permisos para registrar esta venta.');
        } else {
            avisar(mensaje || `La venta no se registró (error ${estado}). Revisa los datos e inténtalo de nuevo.`);
        }
    }

    function ventaConfirmada(op, datos, ventana) {
        const ancho = el.ancho?.value || anchoPreferido();
        const url = urlRecibo(cfg.urlRecibo, datos.factura_id, { ancho });
        const quiereRecibo = !!ventana;
        const abierto = quiereRecibo ? mostrarRecibo(url, ventana) : false;

        const recibido = op.montos.efectivo + op.montos.tarjeta + op.montos.qr;
        const cambio = centavosDesdeDecimal(datos.cambio);
        const r = el.resultado;
        r.querySelector('[data-campo="titulo"]').textContent = datos.repetida
            ? 'Esta venta ya estaba registrada (no se duplicó)'
            : 'Venta registrada';
        r.querySelector('[data-campo="orden"]').textContent = '#' + (datos.numero_orden || datos.factura_id);
        r.querySelector('[data-campo="total"]').textContent = pesos(centavosDesdeDecimal(datos.total));
        r.querySelector('[data-campo="recibido"]').textContent = pesos(recibido);
        r.querySelector('[data-campo="cambio"]').textContent = pesos(cambio);
        r.querySelector('[data-campo="nota"]').textContent = quiereRecibo && !abierto
            ? 'El navegador bloqueó la ventana del recibo. La venta ya está registrada: usa "Imprimir recibo".'
            : 'Puedes imprimir o consultar el recibo cuantas veces necesites; no se registra otra venta.';
        r.dataset.facturaId = datos.factura_id;

        escribirJson(sessionStorage, CLAVE_ULTIMA, { factura_id: datos.factura_id, numero_orden: datos.numero_orden, total: datos.total });
        lineas = [];
        mesa = null;
        camposPago.forEach((c) => { c.value = ''; });
        renderizar();
        el.formulario.classList.add('hidden');
        r.classList.remove('hidden');
        mostrarUltima();
        el.nuevaVenta.focus();
    }

    function iniciarCobro() {
        if (bloqueado()) {
            aplicarBloqueo();
            return;
        }
        const error = validarVenta();
        if (error) {
            avisar(error);
            return;
        }
        const op = construirOperacion();
        // La operación se guarda ANTES de enviarla: si la respuesta se pierde o la
        // página se recarga, se reintenta con la misma clave y los mismos datos.
        escribirJson(localStorage, CLAVE_PENDIENTE, op);
        const ventana = el.abrirRecibo?.checked ? prepararVentana() : null;
        enviar(op, ventana);
    }

    function verificarPendiente() {
        const op = pendiente();
        if (!op || enviando) return;
        const ventana = el.abrirRecibo?.checked ? prepararVentana() : null;
        enviar(op, ventana);
    }

    function abrirReciboDe(facturaId, imprimir) {
        const url = urlRecibo(cfg.urlRecibo, facturaId, { ancho: el.ancho?.value || anchoPreferido(), imprimir });
        if (!mostrarRecibo(url)) {
            avisar('El navegador bloqueó la ventana del recibo. Permite las ventanas emergentes de este sitio; la venta sigue registrada.', 'info');
        }
    }

    function mostrarUltima() {
        const ultima = leerJson(sessionStorage, CLAVE_ULTIMA);
        if (!ultima || !el.ultima) return;
        el.ultimaTexto.textContent = `Última venta: #${ultima.numero_orden || ultima.factura_id} · ${pesos(centavosDesdeDecimal(ultima.total))}`;
        el.ultima.classList.remove('hidden');
    }

    // ---- Eventos -------------------------------------------------------------------------
    el.buscar.addEventListener('input', mostrarResultados);
    el.buscar.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            const primero = el.resultados.querySelector('.caja-resultado');
            if (primero) primero.click();
        } else if (e.key === 'Escape') {
            el.buscar.value = '';
            mostrarResultados();
        } else if (e.key === 'ArrowDown') {
            const primero = el.resultados.querySelector('.caja-resultado');
            if (primero) { e.preventDefault(); primero.focus(); }
        }
    });
    el.resultados.addEventListener('keydown', (e) => {
        const actual = document.activeElement;
        if (!actual?.classList.contains('caja-resultado')) return;
        if (e.key === 'ArrowDown' && actual.nextElementSibling) { e.preventDefault(); actual.nextElementSibling.focus(); }
        if (e.key === 'ArrowUp') { e.preventDefault(); (actual.previousElementSibling || el.buscar).focus(); }
    });
    document.addEventListener('click', (e) => {
        if (!el.resultados.contains(e.target) && e.target !== el.buscar) el.resultados.classList.add('hidden');
    });

    camposPago.forEach((input) => input.addEventListener('input', () => {
        formatearAlEscribir(input);
        actualizarTotales();
    }));
    document.querySelectorAll('[data-exacto]').forEach((b) => b.addEventListener('click', () => {
        if (bloqueado()) return;
        const total = totalCentavos();
        camposPago.forEach((c) => { c.value = ''; });
        escribirMonto({ efectivo: el.efectivo, tarjeta: el.tarjeta, qr: el.qr }[b.dataset.exacto], total);
        actualizarTotales();
    }));
    el.cobrar.addEventListener('click', iniciarCobro);
    el.vaciar.addEventListener('click', async () => {
        if (bloqueado() || !lineas.length) return;
        const vaciar = await EsenciaDialogo.confirmar({
            tipo: 'peligro',
            titulo: 'Vaciar venta',
            mensaje: '¿Quitar todos los productos de esta venta?',
            confirmar: 'Quitar todo',
        });
        if (!vaciar || bloqueado()) return;
        lineas = [];
        camposPago.forEach((c) => { c.value = ''; });
        avisar('');
        renderizar();
    });
    el.quitarMesa?.addEventListener('click', () => {
        if (bloqueado()) return;
        mesa = null;
        renderizar();
    });
    el.verificar.addEventListener('click', verificarPendiente);
    el.imprimir.addEventListener('click', () => abrirReciboDe(el.resultado.dataset.facturaId, true));
    el.consultar.addEventListener('click', () => abrirReciboDe(el.resultado.dataset.facturaId, false));
    el.reimprimirUltima?.addEventListener('click', () => {
        const ultima = leerJson(sessionStorage, CLAVE_ULTIMA);
        if (ultima) abrirReciboDe(ultima.factura_id, true);
    });
    el.nuevaVenta.addEventListener('click', () => {
        // Una venta nueva (y solo ella) tendrá una clave nueva al cobrar
        el.resultado.classList.add('hidden');
        el.formulario.classList.remove('hidden');
        avisar('');
        renderizar();
        el.buscar.focus();
    });
    if (el.ancho) {
        el.ancho.value = anchoPreferido();
        el.ancho.addEventListener('change', () => guardarAncho(el.ancho.value));
    }
    // Otra pestaña registró o resolvió una venta pendiente
    window.addEventListener('storage', (e) => {
        if (e.key === CLAVE_PENDIENTE) aplicarBloqueo();
    });
    document.querySelectorAll('[data-enfocar-busqueda]').forEach((a) => a.addEventListener('click', () => {
        el.resultado.classList.add('hidden');
        el.formulario.classList.remove('hidden');
        setTimeout(() => el.buscar.focus(), 50);
    }));

    // ---- Cobros de mesa sin confirmar (del usuario de esta sesión) -------------------------
    // Se verifican aquí porque, si el cobro sí se registró, el pedido ya no aparece en
    // "Cobrar mesas". Se reenvía la MISMA clave con los MISMOS datos: el servidor
    // devuelve el cobro registrado o lo ejecuta una sola vez.
    function filaCobroMesa(registro) {
        const fila = document.createElement('li');
        fila.className = 'p-3 rounded-xl bg-black/20 border border-amber-500/30 space-y-2';
        fila.dataset.factura = registro.factura;
        const texto = document.createElement('p');
        const m = registro.montos || {};
        const recibido = (Number(m.efectivo) || 0) + (Number(m.tarjeta) || 0) + (Number(m.qr) || 0);
        const hora = new Date(registro.creado).toLocaleTimeString('es-CO', { hour: '2-digit', minute: '2-digit' });
        texto.textContent = `${registro.mesaNombre || 'Mesa'} · pedido #${registro.factura} · recibido $${new Intl.NumberFormat('es-CO').format(recibido)} · iniciado a las ${hora}`;
        const estado = document.createElement('p');
        estado.className = 'text-xs';
        estado.dataset.campo = 'estado';
        const acciones = document.createElement('div');
        acciones.className = 'flex flex-wrap gap-2';
        const boton = document.createElement('button');
        boton.type = 'button';
        boton.className = 'px-3 py-1.5 rounded-lg bg-amber-500 text-black font-black text-xs';
        boton.dataset.accion = 'verificar-cobro-mesa';
        boton.textContent = 'Verificar cobro';
        acciones.append(boton);
        fila.append(texto, estado, acciones);

        boton.addEventListener('click', async () => {
            boton.disabled = true;
            estado.textContent = 'Verificando con el servidor...';
            const r = await enviarCobroPendiente(registro, csrf);
            if (r.estado === 'confirmado') {
                olvidarCobroPendiente(cfg.usuarioId, registro.factura);
                estado.textContent = (r.datos.repetida
                    ? 'Este cobro ya estaba registrado (no se cobró dos veces).'
                    : 'Cobro registrado.') + ` Factura #${r.datos.factura_id}.`;
                fila.dataset.resultado = 'confirmado';
                boton.hidden = true;
                const consultar = document.createElement('button');
                consultar.type = 'button';
                consultar.className = 'px-3 py-1.5 rounded-lg border border-white/20 text-white font-bold text-xs';
                consultar.textContent = 'Consultar recibo';
                consultar.addEventListener('click', () => abrirReciboDe(r.datos.factura_id, false));
                acciones.append(consultar);
            } else if (r.estado === 'rechazado') {
                olvidarCobroPendiente(cfg.usuarioId, registro.factura);
                fila.dataset.resultado = 'rechazado';
                estado.textContent = 'El cobro NO se registró: ' + mensajeDeRespuesta(r.datos, `error ${r.status}.`)
                    + ' Si el pedido sigue pendiente, cóbralo de nuevo desde "Cobrar mesas".';
                boton.hidden = true;
            } else {
                // Sin confirmación fiable: el cobro se conserva (misma clave y datos)
                boton.disabled = false;
                fila.dataset.resultado = 'desconocido';
                estado.textContent = mensajeDesconocido(r, 'el cobro', r.datos);
            }
        });
        return fila;
    }

    function mostrarCobrosMesaPendientes() {
        if (!el.cobrosMesa) return;
        const antiguos = descartarCobrosAntiguos();
        const lista = cobrosPendientesDe(cfg.usuarioId);
        el.cobrosMesaLista.replaceChildren(...lista.map(filaCobroMesa));
        if (antiguos) {
            const aviso = document.createElement('li');
            aviso.className = 'text-xs';
            aviso.textContent = 'Se descartó, sin reenviarlo, un cobro de mesa sin confirmar guardado por una versión anterior. Revisa en "Cobrar mesas" y en el arqueo que no esté ya cobrado antes de volver a cobrarlo.';
            el.cobrosMesaLista.append(aviso);
        }
        el.cobrosMesa.classList.toggle('hidden', !lista.length && !antiguos);
    }

    // ---- Estado inicial -------------------------------------------------------------------
    const borrador = leerJson(sessionStorage, CLAVE_BORRADOR);
    if (cfg.precarga) {
        const faltantes = [];
        lineas = (cfg.precarga.items || []).flatMap((it) => {
            const p = porId.get(Number(it.producto_id));
            if (!p) { faltantes.push(it.producto_id); return []; }
            return [{ producto_id: p.id, cantidad: Math.max(1, Math.min(MAX_CANTIDAD, Number(it.cantidad) || 1)), componentes: [], abierta: !!p.es_petaco }];
        });
        mesa = cfg.precarga.mesa_id ? { id: cfg.precarga.mesa_id, nombre: cfg.precarga.mesa_nombre } : null;
        if (faltantes.length) avisar('Algunos productos de la precarga ya no están disponibles y no se agregaron.', 'info');
        // La precarga ya se consumió en el servidor: se quita de la URL para no confundir al recargar
        window.history.replaceState(null, '', window.location.pathname);
    } else if (borrador && Array.isArray(borrador.lineas)) {
        lineas = borrador.lineas
            .filter((l) => porId.has(Number(l.producto_id)))
            .map((l) => ({
                producto_id: Number(l.producto_id),
                cantidad: Math.max(1, Math.min(MAX_CANTIDAD, Number(l.cantidad) || 1)),
                componentes: Array.isArray(l.componentes) ? l.componentes : [],
                abierta: !!l.abierta,
            }));
        mesa = borrador.mesa || null;
    }
    if (cfg.avisoPrecarga) avisar(cfg.avisoPrecarga, 'info');
    renderizar();
    mostrarUltima();
    mostrarCobrosMesaPendientes();
}
