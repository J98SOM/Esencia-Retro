/*
 * Pantalla de cocina (/admin/cocina): actualización de la lista y cambios de estado.
 *
 * - Una sola actualización a la vez: si llegan eventos mientras se descarga la
 *   lista, se agrupan en UNA descarga posterior (nunca dos respuestas compitiendo,
 *   y una respuesta antigua nunca reemplaza a una más reciente).
 * - La lista solo se vuelve a pintar si cambió (cabecera X-Cocina-Version).
 * - Sin innerHTML: la lista llega como HTML renderizado (y escapado) por Blade, se
 *   analiza con DOMParser y se insertan sus nodos; los avisos usan textContent.
 * - Eventos en tiempo real (Laravel Echo, canal privado "pedidos"): se ignoran
 *   los repetidos (eventoId); los cambios de estado y los cobros no suenan ni
 *   muestran aviso (el pedido cobrado simplemente desaparece de la lista).
 * - Alternativa moderada si el tiempo real no está conectado: consulta cada 30 s,
 *   solo con la pestaña visible. Al volver a la pestaña se actualiza una vez.
 * - Cambios de estado por AJAX: un envío por producto a la vez; si el pedido se
 *   cobró o cambió (404/409), se muestra el motivo y se recarga la lista.
 */
const lista = document.getElementById('kitchen-list');
const INTERVALO_RESPALDO = 30000;
const ESPERA_AGRUPAR = 250;
// Cambios que solo refrescan la lista (sin sonido ni aviso): estados de preparación y cobros
const CAMBIOS_SILENCIOSOS = ['estado', 'cobrado'];

let marca = lista ? (lista.dataset.version || '') : '';
let descargando = false;
let repetir = false;
let temporizadorAgrupar = null;
const eventosVistos = [];
const enviando = new Set();

function token() {
    return document.querySelector('meta[name="csrf-token"]')?.content || '';
}

function contenedorAvisos() {
    let c = document.getElementById('toast-container');
    if (!c) {
        c = document.createElement('div');
        c.id = 'toast-container';
        c.className = 'fixed bottom-6 right-6 z-50 flex flex-col gap-3 max-w-sm w-full pointer-events-none';
        document.body.appendChild(c);
    }
    return c;
}

let ultimoAviso = { texto: '', hora: 0 };
export function avisar(texto, tipo = 'info') {
    const ahora = Date.now();
    if (texto === ultimoAviso.texto && ahora - ultimoAviso.hora < 4000) return; // aviso repetido
    ultimoAviso = { texto, hora: ahora };

    const iconos = { error: ['error', 'text-error'], success: ['check_circle', 'text-emerald-400'], info: ['info', 'text-sky-400'] };
    const [icono, color] = iconos[tipo] || iconos.info;
    const toast = document.createElement('div');
    toast.className = 'cocina-aviso transform translate-y-4 opacity-0 transition-all duration-300 pointer-events-auto bg-surface-container-high/90 border border-white/10 rounded-2xl p-4 shadow-2xl flex items-center gap-3 backdrop-blur-md';
    toast.dataset.tipo = tipo;

    const caja = document.createElement('div');
    caja.className = `w-10 h-10 rounded-xl bg-white/5 flex items-center justify-center flex-shrink-0 ${color}`;
    const simbolo = document.createElement('span');
    simbolo.className = 'material-symbols-outlined';
    simbolo.textContent = icono;
    caja.appendChild(simbolo);

    const cuerpo = document.createElement('div');
    cuerpo.className = 'flex-1 min-w-0';
    const p = document.createElement('p');
    p.className = 'text-sm font-bold text-white tracking-tight';
    p.textContent = texto;
    cuerpo.appendChild(p);

    const cerrar = document.createElement('button');
    cerrar.type = 'button';
    cerrar.className = 'text-slate-400 hover:text-white transition-colors';
    const x = document.createElement('span');
    x.className = 'material-symbols-outlined text-sm';
    x.textContent = 'close';
    cerrar.appendChild(x);
    cerrar.addEventListener('click', () => toast.remove());

    toast.append(caja, cuerpo, cerrar);
    contenedorAvisos().appendChild(toast);
    requestAnimationFrame(() => {
        toast.classList.remove('translate-y-4', 'opacity-0');
        toast.classList.add('translate-y-0', 'opacity-100');
    });
    setTimeout(() => {
        toast.classList.add('translate-y-4', 'opacity-0');
        setTimeout(() => toast.remove(), 300);
    }, 6000);
}

/** Descarga la lista; si ya hay una descarga en curso, se repite UNA vez al terminar. */
export async function actualizar() {
    if (!lista) return;
    if (descargando) {
        repetir = true;
        return;
    }
    descargando = true;
    try {
        do {
            repetir = false;
            let respuesta;
            try {
                respuesta = await fetch(`${window.location.pathname}?partial=1`, {
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' },
                    cache: 'no-store',
                });
            } catch (e) {
                break; // sin conexión: se reintentará con el siguiente evento o consulta
            }
            const tipo = respuesta.headers.get('content-type') || '';
            if (!respuesta.ok || respuesta.redirected || !tipo.includes('text/html')) {
                if (respuesta.status === 401 || respuesta.status === 419 || respuesta.redirected) {
                    avisar('La sesión expiró: recarga la página para seguir viendo los pedidos.', 'error');
                }
                break;
            }
            const version = respuesta.headers.get('X-Cocina-Version') || '';
            const html = await respuesta.text();
            if (version && version === marca) continue; // nada cambió
            const doc = new DOMParser().parseFromString(`<div id="raiz">${html}</div>`, 'text/html');
            const raiz = doc.getElementById('raiz');
            lista.replaceChildren(...Array.from(raiz.childNodes).map((n) => document.importNode(n, true)));
            marca = version;
            lista.dataset.version = version;
        } while (repetir);
    } finally {
        descargando = false;
    }
}

/** Agrupa ráfagas de eventos en una sola actualización. */
function programarActualizacion() {
    clearTimeout(temporizadorAgrupar);
    temporizadorAgrupar = setTimeout(actualizar, ESPERA_AGRUPAR);
}

function eventoRepetido(e) {
    const id = e && e.eventoId;
    if (!id) return false;
    if (eventosVistos.includes(id)) return true;
    eventosVistos.push(id);
    if (eventosVistos.length > 100) eventosVistos.shift();
    return false;
}

function alRecibirEvento(e) {
    if (eventoRepetido(e)) return;
    // Estados de preparación (de esta u otra pantalla) y cobros solo refrescan la lista:
    // un pedido cobrado desaparece de cocina sin aviso repetido
    if (e && !CAMBIOS_SILENCIOSOS.includes(e.tipoCambio)) {
        if (typeof window.playNotificationSound === 'function') window.playNotificationSound();
        if (e.message) {
            avisar(e.message, e.tipoCambio === 'eliminado' ? 'error' : 'success');
        } else {
            avisar('Pedido actualizado en cocina', 'info');
        }
    }
    programarActualizacion();
}

function tiempoRealConectado() {
    try {
        return window.Echo?.connector?.pusher?.connection?.state === 'connected';
    } catch (e) {
        return false;
    }
}

async function enviarEstado(form, boton) {
    const item = form.closest('.cocina-item')?.dataset.item || form.action;
    if (enviando.has(item)) return;
    enviando.add(item);
    const botones = form.closest('.cocina-item')?.querySelectorAll('button[type=submit]') || [boton];
    botones.forEach((b) => { b.disabled = true; });

    const cuerpo = new FormData(form);
    cuerpo.set('_token', token());
    let respuesta = null;
    let datos = {};
    try {
        respuesta = await fetch(form.action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json', 'X-CSRF-TOKEN': token() },
            body: cuerpo,
        });
        datos = await respuesta.json().catch(() => ({}));
    } catch (e) {
        respuesta = null;
    }
    enviando.delete(item);

    if (!respuesta) {
        botones.forEach((b) => { b.disabled = false; });
        avisar('No se pudo conectar con el servidor. Vuelve a intentarlo: repetir el mismo estado no duplica nada.', 'error');
        return;
    }
    if (respuesta.ok && datos && datos.success) {
        if (datos.cambio === false) avisar(datos.message || 'El producto ya estaba en ese estado.', 'info');
    } else if (respuesta.status === 419 || respuesta.status === 401) {
        avisar('La sesión expiró: recarga la página e inicia sesión.', 'error');
    } else {
        let mensaje = datos && datos.message;
        if (datos && datos.errors) {
            const primero = Object.values(datos.errors)[0];
            if (Array.isArray(primero) && primero.length) mensaje = primero[0];
        }
        avisar(mensaje || `No se cambió el estado (error ${respuesta.status}).`, 'error');
    }
    botones.forEach((b) => { b.disabled = false; });
    await actualizar();
}

function iniciar() {
    if (!lista) return;

    lista.addEventListener('submit', (ev) => {
        const form = ev.target;
        if (!(form instanceof HTMLFormElement) || !form.classList.contains('cocina-estado-form')) return;
        ev.preventDefault();
        enviarEstado(form, ev.submitter);
    });

    if (window.Echo) {
        try {
            window.Echo.private('pedidos').listen('.pedido.actualizado', alRecibirEvento);
            // Al reconectar, se recupera lo que pudo perderse mientras tanto
            window.Echo.connector?.pusher?.connection?.bind?.('connected', () => programarActualizacion());
        } catch (e) { /* sin tiempo real: queda la consulta de respaldo */ }
    }

    setInterval(() => {
        if (document.hidden || tiempoRealConectado()) return;
        actualizar();
    }, INTERVALO_RESPALDO);

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) programarActualizacion();
    });
}

window.CocinaPedidos = { actualizar, avisar, tiempoRealConectado, recibirEvento: alRecibirEvento };

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', iniciar);
} else {
    iniciar();
}
