/**
 * Impresión de recibos POS desde el navegador (sin servicios externos).
 *
 * - El recibo es la página del servidor /admin/factura/{id}/pos-receipt: se abre
 *   SOLO con el id de una factura cuyo cobro el servidor ya confirmó. Consultarlo
 *   o imprimirlo no registra ninguna venta, así que se puede reimprimir siempre.
 * - La ventana se prepara dentro del clic del usuario (prepararVentana) para que
 *   el navegador no la bloquee mientras se espera la confirmación; si el cobro se
 *   rechaza se cierra sin mostrar nada.
 * - Si el navegador bloquea la ventana o el usuario cancela la impresión, la
 *   venta sigue registrada: la interfaz ofrece reimprimir.
 * - Esto solo controla el diálogo de impresión del navegador; que la impresora
 *   térmica física imprima bien depende de su controlador y configuración.
 */

export const ANCHOS = ['58', '80'];

const CLAVE_ANCHO = 'esencia.recibo.ancho';
const OPCIONES_VENTANA = 'width=420,height=680';

export function anchoPreferido() {
    try {
        const guardado = localStorage.getItem(CLAVE_ANCHO);
        return ANCHOS.includes(guardado) ? guardado : '58';
    } catch (e) {
        return '58';
    }
}

export function guardarAncho(ancho) {
    if (!ANCHOS.includes(String(ancho))) return;
    try { localStorage.setItem(CLAVE_ANCHO, String(ancho)); } catch (e) { /* sin almacenamiento */ }
}

/** URL del recibo de una factura confirmada. */
export function urlRecibo(plantilla, facturaId, { ancho = anchoPreferido(), imprimir = true } = {}) {
    const url = new URL(String(plantilla).replace('__FACTURA__', encodeURIComponent(facturaId)), window.location.origin);
    url.searchParams.set('ancho', ANCHOS.includes(String(ancho)) ? String(ancho) : '58');
    if (!imprimir) url.searchParams.set('imprimir', '0');
    return url.toString();
}

/** Abre una ventana vacía dentro del clic (null si el navegador la bloquea). */
export function prepararVentana(mensaje = 'Confirmando la venta con el servidor...') {
    try {
        const ventana = window.open('', '_blank', OPCIONES_VENTANA);
        if (ventana && ventana.document) {
            const p = ventana.document.createElement('p');
            p.style.cssText = 'font-family:monospace;padding:16px';
            p.textContent = mensaje;
            ventana.document.body.appendChild(p);
        }
        return ventana || null;
    } catch (e) {
        return null;
    }
}

export function cerrarVentana(ventana) {
    try {
        if (ventana && !ventana.closed) ventana.close();
    } catch (e) { /* ventana ya cerrada */ }
}

/**
 * Muestra el recibo en la ventana preparada o en una nueva.
 * Devuelve false si el navegador no permitió abrirla.
 */
export function mostrarRecibo(url, ventanaPreparada = null) {
    try {
        if (ventanaPreparada && !ventanaPreparada.closed) {
            ventanaPreparada.location.href = url;
            return true;
        }
        return !!window.open(url, '_blank', OPCIONES_VENTANA);
    } catch (e) {
        return false;
    }
}

// Disponible también para scripts clásicos de otras vistas (p. ej. la pantalla de cobro)
if (typeof window !== 'undefined') {
    window.PosPrinter = { ANCHOS, anchoPreferido, guardarAncho, urlRecibo, prepararVentana, cerrarVentana, mostrarRecibo };
}
