/**
 * Pantalla de mesas (resources/views/admin_mesas/index.blade.php).
 *
 * - Búsqueda y filtro por estado de las tarjetas de mesa.
 * - Tiempo real (fase 06): ante cada evento de pedido se piden solo los filtros y la
 *   cuadrícula (GET admin/mesas/secciones, URL en #mesas-config), no la página completa.
 *   Eventos seguidos se agrupan en una consulta y una respuesta desactualizada no
 *   sobrescribe a una más reciente (ver resources/js/tiempo-real.js).
 * - Contraseña de las mesas administrativas: el servidor verifica la contraseña y registra
 *   el desbloqueo en la sesión (POST admin/mesas/{id}/verify-password).
 *
 * openPasswordModal, closePasswordModal y verifyPassword se exponen en window porque las
 * usan los atributos onclick/onsubmit de las tarjetas (que se reemplazan en tiempo real) y
 * del modal. Fase 07: antes estaba incrustado en la vista.
 */
(function () {
    const nodoConfig = document.getElementById('mesas-config');
    const config = nodoConfig ? JSON.parse(nodoConfig.textContent || '{}') : {};
    let currentFilter = 'all';

    function initMesasFilters() {
        const searchInput = document.getElementById('mesas-search');
        const cards = document.querySelectorAll('.mesa-card-item');
        const filterButtons = document.querySelectorAll('#mesas-filters button');

        if (!searchInput) return;

        function filterList() {
            const query = searchInput.value.toLowerCase().trim();
            cards.forEach(card => {
                const status = card.getAttribute('data-status') || '';
                const nombre = card.getAttribute('data-nombre') || '';
                const matchesQuery = nombre.includes(query);
                const matchesFilter = (currentFilter === 'all') || (status === currentFilter);

                if (matchesQuery && matchesFilter) {
                    card.style.display = '';
                } else {
                    card.style.display = 'none';
                }
            });
        }

        searchInput.oninput = filterList;

        filterButtons.forEach(btn => {
            btn.onclick = () => {
                filterButtons.forEach(b => b.classList.remove('bg-primary', 'text-on-primary'));
                btn.classList.add('bg-primary', 'text-on-primary');
                currentFilter = btn.getAttribute('data-status');
                filterList();
            };
        });

        // Restaura visualmente el filtro activo
        filterButtons.forEach(b => {
            if (b.getAttribute('data-status') === currentFilter) {
                b.classList.add('bg-primary', 'text-on-primary');
            } else {
                b.classList.remove('bg-primary', 'text-on-primary');
            }
        });
        filterList();
    }

    document.addEventListener('DOMContentLoaded', () => {
        initMesasFilters();

        const TR = window.TiempoReal;
        if (TR && config.urlSecciones) {
            const orden = TR.crearOrden();
            const actualizar = TR.crearActualizador(async () => {
                const n = orden.iniciar();
                const doc = await TR.obtenerFragmento(config.urlSecciones);
                if (doc && orden.vigente(n) && TR.reemplazarSecciones(doc, ['mesas-grid', 'mesas-filters'])) {
                    initMesasFilters();
                }
            });
            TR.suscribir((e) => {
                console.log('Pedido actualizado recibido en mesas:', e);
                if (typeof window.playNotificationSound === 'function') {
                    window.playNotificationSound();
                }
                actualizar.programar();
            }, { alReconectar: actualizar.programar });
        }
    });

    function closePasswordModal() {
        document.getElementById('modalPasswordOverlay').classList.add('opacity-0', 'pointer-events-none');
        document.getElementById('modalPasswordContent').classList.add('scale-95', 'opacity-0');
        document.getElementById('password_input').value = '';
        document.getElementById('password_error').classList.add('hidden');
    }

    let currentAdminMesaUrl = '';
    let currentAdminMesaId = '';

    function openPasswordModal(id, url) {
        currentAdminMesaId = id;
        currentAdminMesaUrl = url;
        document.getElementById('password_error').classList.add('hidden');
        document.getElementById('password_input').value = '';

        document.getElementById('modalPasswordOverlay').classList.remove('opacity-0', 'pointer-events-none');
        document.getElementById('modalPasswordContent').classList.remove('scale-95', 'opacity-0');

        setTimeout(() => {
            document.getElementById('password_input').focus();
        }, 100);
    }

    function verifyPassword(e) {
        e.preventDefault();
        const password = document.getElementById('password_input').value;
        const btn = document.getElementById('verify_btn');

        if (!password) {
            document.getElementById('password_error').textContent = 'Ingresa la contraseña.';
            document.getElementById('password_error').classList.remove('hidden');
            return;
        }

        btn.innerHTML = '<span class="material-symbols-outlined animate-spin text-sm">autorenew</span> Validando...';
        btn.disabled = true;

        fetch('/admin/mesas/' + currentAdminMesaId + '/verify-password', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                // Mismo token de la sesión que antes se escribía en el script (meta del layout)
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || ''
            },
            body: JSON.stringify({ password: password })
        })
        .then(res => res.json().then(data => ({status: res.status, body: data})))
        .then(res => {
            if (res.status === 200 && res.body.success) {
                window.location.href = currentAdminMesaUrl;
            } else {
                document.getElementById('password_error').textContent = res.body.message || 'Contraseña incorrecta.';
                document.getElementById('password_error').classList.remove('hidden');
                btn.innerHTML = 'Verificar';
                btn.disabled = false;
            }
        })
        .catch(() => {
            document.getElementById('password_error').textContent = 'Error de conexión.';
            document.getElementById('password_error').classList.remove('hidden');
            btn.innerHTML = 'Verificar';
            btn.disabled = false;
        });
    }

    window.openPasswordModal = openPasswordModal;
    window.closePasswordModal = closePasswordModal;
    window.verifyPassword = verifyPassword;
})();
