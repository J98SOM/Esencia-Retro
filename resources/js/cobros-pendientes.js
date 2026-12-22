/*
 * Cobros de mesa cuyo resultado se desconoce (la respuesta del servidor se perdió).
 *
 * Cada registro pertenece a UN usuario y a UNA factura:
 *   localStorage["esencia.cobroMesaPendiente.{usuario}.{factura}"]
 * y guarda dentro el usuario y la factura, que se comparan con la sesión al leerlo.
 * Así, si otra persona inicia sesión en el mismo navegador, no ve, no recupera y no
 * reenvía el cobro; el usuario original lo encuentra al volver a iniciar sesión (en
 * el cobro de la mesa o en Caja) y lo verifica con la MISMA clave y los MISMOS datos.
 *
 * Los registros antiguos (sin usuario: "esencia.cobroMesaPendiente.{factura}") nunca
 * se reenvían: se descartan y se avisa para revisar el pedido antes de cobrar.
 *
 * Nunca se guarda el token CSRF: el reenvío usa el de la página actual.
 */
const PREFIJO = 'esencia.cobroMesaPendiente.';
const VERSION = 2;
const CAMPOS = ['factura_id', 'total_esperado', 'idempotency_key', 'turno_id', 'huella_pedido', 'monto_efectivo', 'monto_tarjeta', 'monto_qr'];
const ANTIGUA = /^esencia\.cobroMesaPendiente\.\d+$/;

const entero = (v) => {
    const n = Number(v);
    return Number.isInteger(n) && n > 0 ? n : null;
};

export function claveCobroPendiente(usuarioId, facturaId) {
    return `${PREFIJO}${usuarioId}.${facturaId}`;
}

function valido(registro, usuarioId, facturaId) {
    if (!registro || typeof registro !== 'object' || registro.v !== VERSION) return false;
    if (entero(registro.usuario) !== entero(usuarioId) || entero(usuarioId) === null) return false;
    if (facturaId !== undefined && entero(registro.factura) !== entero(facturaId)) return false;
    if (typeof registro.url !== 'string' || !registro.url.startsWith(window.location.origin + '/')) return false;
    const c = registro.campos;
    if (!c || typeof c !== 'object' || String(c.factura_id) !== String(registro.factura)) return false;
    return typeof c.idempotency_key === 'string' && c.idempotency_key.length >= 8;
}

function leer(clave) {
    try { return JSON.parse(localStorage.getItem(clave) || 'null'); } catch (e) { return null; }
}

/** Cobro pendiente de ESTE usuario para ESTA factura (o null). */
export function leerCobroPendiente(usuarioId, facturaId) {
    const registro = leer(claveCobroPendiente(usuarioId, facturaId));
    return valido(registro, usuarioId, facturaId) ? registro : null;
}

/** Todos los cobros pendientes de ESTE usuario. */
export function cobrosPendientesDe(usuarioId) {
    const prefijo = `${PREFIJO}${usuarioId}.`;
    const lista = [];
    try {
        for (let i = 0; i < localStorage.length; i++) {
            const clave = localStorage.key(i);
            if (!clave || !clave.startsWith(prefijo)) continue;
            const registro = leer(clave);
            if (valido(registro, usuarioId) && clave === claveCobroPendiente(usuarioId, registro.factura)) lista.push(registro);
        }
    } catch (e) { /* almacenamiento no disponible */ }
    return lista.sort((a, b) => (a.creado || 0) - (b.creado || 0));
}

/**
 * Construye y guarda el registro ANTES de enviar el cobro. Solo copia los campos
 * de negocio del formulario (nunca _token).
 */
export function guardarCobroPendiente(usuarioId, { url, mesa, mesaNombre, campos, montos }) {
    const limpios = {};
    CAMPOS.forEach((k) => { if (campos[k] !== undefined && campos[k] !== null) limpios[k] = String(campos[k]); });
    const registro = {
        v: VERSION,
        usuario: entero(usuarioId),
        factura: entero(limpios.factura_id),
        mesa: entero(mesa),
        mesaNombre: String(mesaNombre || ''),
        url,
        campos: limpios,
        montos,
        creado: Date.now(),
    };
    if (!valido(registro, usuarioId, registro.factura)) return null;
    try { localStorage.setItem(claveCobroPendiente(usuarioId, registro.factura), JSON.stringify(registro)); } catch (e) { return null; }
    return registro;
}

export function olvidarCobroPendiente(usuarioId, facturaId) {
    try { localStorage.removeItem(claveCobroPendiente(usuarioId, facturaId)); } catch (e) { /* sin almacenamiento */ }
}

/**
 * Elimina los registros del formato anterior (sin usuario) sin reenviarlos.
 * Devuelve cuántos había, para avisar al cajero.
 */
export function descartarCobrosAntiguos() {
    let descartados = 0;
    [window.sessionStorage, window.localStorage].forEach((almacen) => {
        try {
            const claves = [];
            for (let i = 0; i < almacen.length; i++) {
                const clave = almacen.key(i);
                if (clave && ANTIGUA.test(clave)) claves.push(clave);
            }
            claves.forEach((clave) => { almacen.removeItem(clave); descartados++; });
        } catch (e) { /* almacenamiento no disponible */ }
    });
    return descartados;
}

/**
 * Reenvía EXACTAMENTE el mismo cobro (misma clave y datos) con el CSRF actual.
 * Resultado:
 *  - {estado:'confirmado', datos}  el servidor lo registró (ahora o antes)
 *  - {estado:'rechazado', ...}     el servidor respondió que NO se registró
 *  - {estado:'desconocido', ...}   sin respuesta, error 5xx, o sesión/permiso
 *                                  (401, 403, 419): no se sabe si se registró antes,
 *                                  así que el registro se conserva.
 */
export async function enviarCobroPendiente(registro, csrf) {
    const cuerpo = new FormData();
    cuerpo.append('_token', csrf || '');
    Object.entries(registro.campos).forEach(([k, v]) => cuerpo.append(k, v));
    let respuesta;
    let datos = {};
    try {
        respuesta = await fetch(registro.url, {
            method: 'POST',
            body: cuerpo,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf || '' },
        });
        datos = await respuesta.json().catch(() => ({}));
    } catch (e) {
        return { estado: 'desconocido', status: 0, datos };
    }
    if (respuesta.ok && datos && datos.success && datos.factura_id) {
        return { estado: 'confirmado', status: respuesta.status, datos };
    }
    if (respuesta.status >= 500 || [401, 403, 419].includes(respuesta.status)) {
        return { estado: 'desconocido', status: respuesta.status, datos };
    }
    return { estado: 'rechazado', status: respuesta.status, datos };
}

export function mensajeDeRespuesta(datos, porDefecto) {
    let mensaje = (datos && datos.message) || '';
    if (datos && datos.errors) {
        const primero = Object.values(datos.errors)[0];
        if (Array.isArray(primero) && primero.length) mensaje = primero[0];
    }
    return mensaje || porDefecto;
}

window.CobrosPendientes = {
    claveCobroPendiente,
    leerCobroPendiente,
    cobrosPendientesDe,
    guardarCobroPendiente,
    olvidarCobroPendiente,
    descartarCobrosAntiguos,
    enviarCobroPendiente,
    mensajeDeRespuesta,
};
