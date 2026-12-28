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

/*
 * Clasificación de la respuesta a una operación con clave de idempotencia (venta o
 * cobro). Una operación pendiente SOLO se descarta con una confirmación fiable:
 *
 *  - 'confirmado':  2xx, JSON válido, sin redirección, con factura_id y sin
 *                   success:false. El servidor la registró (ahora o antes).
 *  - 'rechazado':   400, 404, 409, 410 o 422 con un cuerpo JSON de error del
 *                   servidor (message, errors o success:false), sin redirección.
 *                   Estos rechazos revierten toda la transacción (y la clave), así
 *                   que la operación NO quedó registrada.
 *  - 'desconocido': todo lo demás. Sin respuesta (red), 5xx, 408, 429 (saturación),
 *                   401/419 (sesión), 403, una redirección a una pantalla HTML, un
 *                   200 sin JSON o sin los datos de confirmación, un JSON inválido.
 *                   Nada de eso demuestra que el envío original falló: la operación
 *                   se conserva con la MISMA clave y los MISMOS datos.
 */
export const ESTADOS_RECHAZO = [400, 404, 409, 410, 422];

/** Lee el cuerpo como JSON solo si el servidor declaró JSON y es un objeto. */
export async function leerRespuesta(respuesta) {
    const tipo = (respuesta.headers && respuesta.headers.get('content-type')) || '';
    if (!/application\/(.+\+)?json/i.test(tipo)) {
        return { datos: {}, jsonValido: false };
    }
    try {
        const datos = await respuesta.json();
        if (datos && typeof datos === 'object' && !Array.isArray(datos)) {
            return { datos, jsonValido: true };
        }
    } catch (e) { /* cuerpo truncado o no JSON */ }
    return { datos: {}, jsonValido: false };
}

/**
 * @returns {{estado: 'confirmado'|'rechazado'|'desconocido', motivo: string, status: number}}
 * motivo (solo desconocido): conexion, sesion, acceso, servidor, respuesta_invalida.
 */
export function clasificarRespuesta(respuesta, datos, jsonValido) {
    if (!respuesta) {
        return { estado: 'desconocido', motivo: 'conexion', status: 0 };
    }
    const status = respuesta.status;
    const fiable = jsonValido && !respuesta.redirected;
    if (fiable && respuesta.ok && entero(datos.factura_id) && datos.success !== false) {
        return { estado: 'confirmado', motivo: '', status };
    }
    if (fiable && ESTADOS_RECHAZO.includes(status) && datos.success !== true
        && (datos.success === false || typeof datos.message === 'string' || (datos.errors && typeof datos.errors === 'object'))) {
        return { estado: 'rechazado', motivo: '', status };
    }
    let motivo = 'respuesta_invalida';
    if (status === 401 || status === 419) motivo = 'sesion';
    else if (status === 403) motivo = 'acceso';
    else if (status >= 500 || status === 408 || status === 429) motivo = 'servidor';
    if (respuesta.redirected || !jsonValido) motivo = (status === 401 || status === 419) ? 'sesion' : 'respuesta_invalida';
    return { estado: 'desconocido', motivo, status };
}

/** Mensaje para un resultado desconocido ("la operación" = "la venta" / "el cobro"). */
export function mensajeDesconocido(r, operacion, datos = {}) {
    switch (r.motivo) {
        case 'conexion':
            return `No se pudo confirmar ${operacion} por un problema de conexión. Sigue pendiente de verificación con los mismos datos: no se registrará dos veces.`;
        case 'sesion':
            return `La sesión expiró. Recarga la página e inicia sesión: ${operacion} sigue pendiente de verificación con los mismos datos y no se registrará dos veces.`;
        case 'acceso':
            return mensajeDeRespuesta(datos, 'Acceso denegado.') + ` ${primeraMayuscula(operacion)} sigue pendiente de verificación.`;
        case 'servidor':
            return `El servidor está ocupado o falló (error ${r.status}) y no confirmó ${operacion}. Sigue pendiente: vuelve a verificarlo en unos momentos con los mismos datos.`;
        default:
            return `El servidor respondió de forma inesperada (${r.status ? 'código ' + r.status : 'sin datos'}) y no confirmó ${operacion}. `
                + 'Sigue pendiente de verificación con los mismos datos: no se registrará dos veces.';
    }
}

function primeraMayuscula(texto) {
    return texto.charAt(0).toUpperCase() + texto.slice(1);
}

/**
 * Reenvía EXACTAMENTE el mismo cobro (misma clave y datos) con el CSRF actual.
 * Devuelve la clasificación (ver clasificarRespuesta) más los datos recibidos.
 */
export async function enviarCobroPendiente(registro, csrf) {
    const cuerpo = new FormData();
    cuerpo.append('_token', csrf || '');
    Object.entries(registro.campos).forEach(([k, v]) => cuerpo.append(k, v));
    let respuesta = null;
    let lectura = { datos: {}, jsonValido: false };
    try {
        respuesta = await fetch(registro.url, {
            method: 'POST',
            body: cuerpo,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf || '' },
        });
        lectura = await leerRespuesta(respuesta);
    } catch (e) {
        respuesta = null;
    }
    return { ...clasificarRespuesta(respuesta, lectura.datos, lectura.jsonValido), datos: lectura.datos };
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
    leerRespuesta,
    clasificarRespuesta,
    mensajeDesconocido,
};
