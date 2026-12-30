/**
 * Tiempo real compartido (fase 06).
 *
 * Antes cada pantalla (dashboard, mesas, pedido, cocina) se suscribía por su cuenta al
 * canal privado "pedidos" y, por cada evento, descargaba la página completa. Ahora:
 *
 *  - Pusher y Echo (echo.js) se descargan solo cuando una pantalla se suscribe; las demás
 *    pantallas no los cargan.
 *  - Una sola suscripción al canal reparte cada evento a las pantallas; los eventos repetidos
 *    (mismo eventoId) se descartan una vez.
 *  - crearActualizador agrupa los eventos seguidos en una sola petición, nunca lanza dos
 *    peticiones a la vez y repite una vez si llegaron cambios mientras tanto.
 *  - crearOrden descarta respuestas desactualizadas: una consulta iniciada antes de la
 *    respuesta de una operación propia no sobrescribe el estado más reciente.
 *  - Al reconectar se vuelve a consultar, por si se perdió algún evento.
 *
 * Si Pusher no está disponible, las pantallas siguen funcionando como siempre (cocina
 * conserva su consulta periódica de respaldo).
 *
 * Las pantallas se suscriben en DOMContentLoaded o después: este módulo se evalúa antes
 * (app.js es un módulo del <head>).
 */
const suscriptores = new Set();
const reconexiones = new Set();
const vistos = [];
let conexion = null;

function repetido(e) {
    const id = e && e.eventoId;
    if (!id) return false;
    if (vistos.includes(id)) return true;
    vistos.push(id);
    if (vistos.length > 200) vistos.shift();
    return false;
}

function conectar() {
    if (conexion) return conexion;
    conexion = import('./echo.js')
        .then(({ crearEcho }) => {
            const echo = crearEcho();
            window.Echo = echo;
            echo.private('pedidos').listen('.pedido.actualizado', (e) => {
                if (repetido(e)) return;
                for (const f of [...suscriptores]) {
                    try { f(e); } catch (err) { console.error('Error al procesar un evento en tiempo real:', err); }
                }
            });
            echo.connector?.pusher?.connection?.bind?.('connected', () => {
                for (const f of [...reconexiones]) {
                    try { f(); } catch (err) { console.error(err); }
                }
            });
            return echo;
        })
        .catch((err) => {
            console.warn('Tiempo real no disponible:', err);
            return null;
        });
    return conexion;
}

/** Recibe cada evento «pedido.actualizado» (una vez por eventoId). Devuelve la función para cancelar. */
export function suscribir(alEvento, { alReconectar } = {}) {
    suscriptores.add(alEvento);
    if (alReconectar) reconexiones.add(alReconectar);
    conectar();
    return () => {
        suscriptores.delete(alEvento);
        if (alReconectar) reconexiones.delete(alReconectar);
    };
}

export function conectado() {
    try {
        return window.Echo?.connector?.pusher?.connection?.state === 'connected';
    } catch (e) {
        return false;
    }
}

/**
 * Ejecuta `tarea` (async) agrupando las llamadas: programar() espera `espera` ms desde la
 * última llamada; si ya hay una ejecución en curso, se repite una vez al terminar.
 */
export function crearActualizador(tarea, { espera = 300 } = {}) {
    let temporizador = null;
    let enCurso = false;
    let pendiente = false;
    const ejecutar = async () => {
        if (temporizador) { clearTimeout(temporizador); temporizador = null; }
        if (enCurso) { pendiente = true; return; }
        enCurso = true;
        pendiente = false;
        try {
            await tarea();
        } catch (e) {
            console.error('Error al actualizar la pantalla:', e);
        } finally {
            enCurso = false;
            if (pendiente) programar();
        }
    };
    const programar = () => {
        if (temporizador) clearTimeout(temporizador);
        temporizador = setTimeout(ejecutar, espera);
    };
    return { programar, ahora: ejecutar };
}

/**
 * Orden de las respuestas que actualizan una misma zona de la pantalla.
 *  - iniciar(): número de una consulta al empezarla.
 *  - confirmar(): número de la respuesta de una operación propia (refleja el estado ya confirmado).
 *  - vigente(n): true si la respuesta n es más reciente que la última aplicada (y la registra).
 */
export function crearOrden() {
    let contador = 0;
    let aplicado = 0;
    return {
        iniciar: () => ++contador,
        confirmar() { aplicado = ++contador; return aplicado; },
        vigente(n) {
            if (n <= aplicado) return false;
            aplicado = n;
            return true;
        },
    };
}

/**
 * Descarga un fragmento HTML de la propia aplicación (sesión y cookies del navegador).
 * Devuelve el documento analizado, o null si la respuesta no es un fragmento válido
 * (error, sesión expirada, redirección, caja cerrada...): la pantalla conserva lo que muestra.
 */
export async function obtenerFragmento(url) {
    const respuesta = await fetch(url, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' },
    });
    if (!respuesta.ok || respuesta.redirected) return null;
    return new DOMParser().parseFromString(await respuesta.text(), 'text/html');
}

/** Sustituye el contenido de cada id presente en el documento recibido. */
export function reemplazarSecciones(doc, ids) {
    let cambiados = 0;
    for (const id of ids) {
        const nuevo = doc.getElementById(id);
        const actual = document.getElementById(id);
        if (nuevo && actual) {
            actual.innerHTML = nuevo.innerHTML;
            cambiados++;
        }
    }
    return cambiados;
}

// Al salir de la pantalla, el navegador puede guardarla congelada para «Atrás» (caché de ir y
// volver) con la conexión abierta: ocupaba una conexión de Pusher por página guardada. Se
// cierra al ocultarla y se reabre al volver; pusher-js recupera la suscripción y el evento
// «connected» vuelve a consultar el estado (alReconectar).
window.addEventListener('pagehide', (e) => {
    if (e.persisted) window.Echo?.connector?.pusher?.disconnect();
});
window.addEventListener('pageshow', (e) => {
    if (e.persisted && conexion) window.Echo?.connector?.pusher?.connect();
});

window.TiempoReal = { suscribir, conectado, crearActualizador, crearOrden, obtenerFragmento, reemplazarSecciones };
