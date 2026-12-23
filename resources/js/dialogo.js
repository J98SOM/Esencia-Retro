/**
 * Diálogos de Esencia Retro: confirmaciones y avisos con el diseño de los
 * modales del layout (fondo oscuro, borde white/10, dorado primario). Es el
 * único reemplazo de window.alert / window.confirm / window.prompt en la
 * aplicación; no se usan librerías externas.
 *
 *   await EsenciaDialogo.confirmar({ titulo, mensaje, confirmar: 'Archivar', tipo: 'peligro' })
 *       -> true (confirmó) | false (Cancelar, Escape o clic fuera)
 *   await EsenciaDialogo.avisar({ titulo, mensaje, tipo: 'error' | 'aviso' | 'exito' | 'info', boton })
 *
 * Formularios con confirmación previa (sin JavaScript en línea):
 *   <form data-confirmar="¿Eliminar…?" data-confirmar-titulo="Eliminar" data-confirmar-boton="Eliminar">
 *   Cancelar no envía el formulario.
 *
 * Los textos se insertan con textContent (nunca como HTML). Si hay un diálogo
 * abierto, el siguiente espera su turno.
 */
const TIPOS = {
    peligro: { icono: 'warning', color: 'text-error', boton: 'bg-error text-on-error hover:brightness-110' },
    error: { icono: 'error', color: 'text-error', boton: 'bg-gradient-to-br from-primary to-primary-container text-on-primary-container hover:scale-[0.98]' },
    aviso: { icono: 'warning', color: 'text-primary', boton: 'bg-gradient-to-br from-primary to-primary-container text-on-primary-container hover:scale-[0.98]' },
    exito: { icono: 'check_circle', color: 'text-emerald-300', boton: 'bg-gradient-to-br from-primary to-primary-container text-on-primary-container hover:scale-[0.98]' },
    info: { icono: 'info', color: 'text-primary', boton: 'bg-gradient-to-br from-primary to-primary-container text-on-primary-container hover:scale-[0.98]' },
};

let raiz = null;
let cola = Promise.resolve();

function crear(etiqueta, clases, texto) {
    const n = document.createElement(etiqueta);
    if (clases) n.className = clases;
    if (texto !== undefined) n.textContent = texto;
    return n;
}

function asegurarRaiz() {
    if (raiz && document.body.contains(raiz)) return raiz;
    raiz = crear('div', 'fixed inset-0 z-[200] hidden items-center justify-center p-4 bg-black/70 backdrop-blur-sm opacity-0 transition-opacity duration-200');
    raiz.id = 'esencia-dialogo';
    document.body.appendChild(raiz);
    return raiz;
}

function mensajeEn(contenedor, mensaje) {
    const lista = Array.isArray(mensaje) ? mensaje.filter(Boolean) : null;
    if (lista && lista.length > 1) {
        const ul = crear('ul', 'list-disc pl-5 space-y-1 text-sm text-slate-300 leading-relaxed');
        lista.forEach((m) => ul.appendChild(crear('li', '', String(m))));
        contenedor.appendChild(ul);
        return;
    }
    contenedor.appendChild(crear('p', 'text-sm text-slate-300 leading-relaxed whitespace-pre-line', String(lista ? (lista[0] || '') : (mensaje ?? ''))));
}

function abrir(op) {
    const tipo = TIPOS[op.tipo] || TIPOS.info;
    const fondo = asegurarRaiz();
    const anterior = document.activeElement;

    return new Promise((resolver) => {
        fondo.replaceChildren();
        const caja = crear('div', 'bg-surface-container-low border border-white/10 p-6 sm:p-8 rounded-3xl w-full max-w-md shadow-2xl transform scale-95 transition-transform duration-200 max-h-[90vh] overflow-y-auto');
        caja.setAttribute('role', 'alertdialog');
        caja.setAttribute('aria-modal', 'true');
        caja.dataset.dialogoTipo = op.tipo || 'info';

        const cabecera = crear('div', 'flex justify-between items-start gap-3 mb-4');
        const titulo = crear('h3', 'text-xl sm:text-2xl font-black text-white flex items-center gap-2');
        titulo.id = 'esencia-dialogo-titulo';
        titulo.append(crear('span', `material-symbols-outlined ${tipo.color}`, tipo.icono), crear('span', '', op.titulo || 'Esencia Retro'));
        caja.setAttribute('aria-labelledby', titulo.id);
        cabecera.appendChild(titulo);
        caja.appendChild(cabecera);

        const cuerpo = crear('div', 'mb-6');
        cuerpo.id = 'esencia-dialogo-mensaje';
        caja.setAttribute('aria-describedby', cuerpo.id);
        mensajeEn(cuerpo, op.mensaje);
        caja.appendChild(cuerpo);

        const acciones = crear('div', 'flex flex-col-reverse sm:flex-row gap-3 pt-4 border-t border-white/10');
        let btnCancelar = null;
        if (op.cancelar !== false) {
            btnCancelar = crear('button', 'flex-1 py-3 rounded-xl border border-white/10 hover:bg-white/5 transition-colors font-bold text-sm text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-primary', op.cancelar || 'Cancelar');
            btnCancelar.type = 'button';
            btnCancelar.dataset.dialogo = 'cancelar';
            acciones.appendChild(btnCancelar);
        }
        const btnAceptar = crear('button', `flex-1 py-3 rounded-xl font-bold text-sm transition-transform focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2 focus-visible:ring-offset-black ${tipo.boton}`, op.confirmar || 'Entendido');
        btnAceptar.type = 'button';
        btnAceptar.dataset.dialogo = 'confirmar';
        acciones.appendChild(btnAceptar);
        caja.appendChild(acciones);
        fondo.appendChild(caja);

        let cerrado = false;
        function cerrar(valor) {
            if (cerrado) return;
            cerrado = true;
            document.removeEventListener('keydown', teclas, true);
            fondo.classList.remove('opacity-100');
            fondo.classList.add('opacity-0');
            caja.classList.remove('scale-100');
            caja.classList.add('scale-95');
            setTimeout(() => {
                fondo.classList.add('hidden');
                fondo.classList.remove('flex');
                fondo.replaceChildren();
                if (anterior && typeof anterior.focus === 'function' && document.body.contains(anterior)) {
                    try { anterior.focus({ preventScroll: true }); } catch (e) { /* sin foco */ }
                }
                resolver(valor);
            }, 180);
        }
        function teclas(e) {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                cerrar(false);
            } else if (e.key === 'Tab') {
                // El foco no sale del diálogo
                const focos = [btnCancelar, btnAceptar].filter(Boolean);
                const i = focos.indexOf(document.activeElement);
                e.preventDefault();
                focos[(i + (e.shiftKey ? focos.length - 1 : 1)) % focos.length].focus();
            }
        }
        btnAceptar.addEventListener('click', () => cerrar(true));
        if (btnCancelar) btnCancelar.addEventListener('click', () => cerrar(false));
        fondo.onclick = (e) => { if (e.target === fondo) cerrar(false); };
        document.addEventListener('keydown', teclas, true);

        fondo.classList.remove('hidden');
        fondo.classList.add('flex');
        requestAnimationFrame(() => {
            fondo.classList.remove('opacity-0');
            fondo.classList.add('opacity-100');
            caja.classList.remove('scale-95');
            caja.classList.add('scale-100');
            // En acciones destructivas el foco inicial queda en Cancelar
            ((op.tipo === 'peligro' && btnCancelar) ? btnCancelar : btnAceptar).focus({ preventScroll: true });
        });
    });
}

function enCola(op) {
    const turno = cola.then(() => abrir(op));
    cola = turno.catch(() => {});
    return turno;
}

const EsenciaDialogo = {
    /** Resuelve true solo si se pulsa el botón de confirmar. */
    confirmar(op = {}) {
        return enCola({ tipo: 'aviso', confirmar: 'Aceptar', ...op });
    },
    /** Aviso con un solo botón; resuelve al cerrarse. */
    avisar(op = {}) {
        if (typeof op === 'string') op = { mensaje: op };
        return enCola({ tipo: 'info', ...op, cancelar: false }).then(() => undefined);
    },
};

window.EsenciaDialogo = EsenciaDialogo;

// Formularios con data-confirmar: se intercepta en captura (antes del cargador
// global de envío) y solo se envía si se confirma.
document.addEventListener('submit', (e) => {
    const form = e.target;
    if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-confirmar')) return;
    if (form.dataset.confirmado === '1') {
        delete form.dataset.confirmado;
        return;
    }
    e.preventDefault();
    e.stopImmediatePropagation();
    const boton = e.submitter || null;
    EsenciaDialogo.confirmar({
        titulo: form.dataset.confirmarTitulo || 'Confirmar',
        mensaje: form.dataset.confirmar,
        confirmar: form.dataset.confirmarBoton || 'Aceptar',
        tipo: form.dataset.confirmarTipo || 'peligro',
    }).then((ok) => {
        if (!ok) return;
        form.dataset.confirmado = '1';
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(boton && boton.form === form ? boton : undefined);
        } else {
            form.submit();
        }
    });
}, true);

export default EsenciaDialogo;
