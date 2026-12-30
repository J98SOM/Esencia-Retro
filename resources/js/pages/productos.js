/**
 * Pantalla de productos (resources/views/productos/index.blade.php): búsqueda y filtro por
 * categoría, vista previa de la imagen elegida y categoría personalizada en los formularios.
 * window.openEditModal se usa desde los botones «Editar» de cada producto.
 * Fase 07: antes estaba incrustado en la vista.
 */
(function(){
    const searchInput = document.getElementById('productos-search');
    const countEl = document.getElementById('productos-count');
    const gridItems = document.querySelectorAll('.product-item-card');
    const categoryButtons = document.querySelectorAll('#productos-categories button');
    let currentCategory = 'Todas';

    function filterList() {
        const query = searchInput.value.toLowerCase().trim();
        let count = 0;
        gridItems.forEach(item => {
            const nombre = item.getAttribute('data-nombre') || '';
            const categoria = item.getAttribute('data-categoria') || '';
            const matchesQuery = nombre.includes(query);
            const matchesCategory = (currentCategory === 'Todas') || (categoria === currentCategory);

            if (matchesQuery && matchesCategory) {
                item.style.display = '';
                count++;
            } else {
                item.style.display = 'none';
            }
        });
        countEl.textContent = count;
    }

    searchInput.addEventListener('input', filterList);

    categoryButtons.forEach(btn => {
        btn.addEventListener('click', () => {
            categoryButtons.forEach(b => b.classList.remove('bg-surface-container-highest', 'text-primary', 'font-semibold'));
            btn.classList.add('bg-surface-container-highest', 'text-primary', 'font-semibold');
            currentCategory = btn.getAttribute('data-cat');
            filterList();
        });
    });

    // Image preview handlers
    const newImgInput = document.getElementById('new-product-image');
    if (newImgInput) {
        newImgInput.addEventListener('change', () => {
            const area = newImgInput.closest('form').querySelector('.w-32');
            if (area && newImgInput.files && newImgInput.files[0]) {
                const url = URL.createObjectURL(newImgInput.files[0]);
                area.innerHTML = `<img src="${url}" class="w-full h-full object-cover rounded-2xl" />`;
            }
        });
    }

    const editImgInput = document.getElementById('edit-product-image');
    if (editImgInput) {
        editImgInput.addEventListener('change', () => {
            const area = editImgInput.closest('form').querySelector('.w-32');
            if (area && editImgInput.files && editImgInput.files[0]) {
                const url = URL.createObjectURL(editImgInput.files[0]);
                area.innerHTML = `<img src="${url}" class="w-full h-full object-cover rounded-2xl" />`;
            }
        });
    }

    // Eventos para el select de categoría en Añadir
    const addCatSelect = document.getElementById('add-categoria-select');
    const addOtraContainer = document.getElementById('add-otra-categoria-container');

    if (addCatSelect) {
        addCatSelect.addEventListener('change', function() {
            if (this.value === 'otra') {
                addOtraContainer.classList.remove('hidden');
                document.getElementById('add-nueva-categoria').required = true;
            } else {
                addOtraContainer.classList.add('hidden');
                document.getElementById('add-nueva-categoria').required = false;
            }
        });
    }

    // Eventos para el select de categoría en Editar
    const editCatSelect = document.getElementById('edit-categoria-select');
    const editOtraContainer = document.getElementById('edit-otra-categoria-container');

    if (editCatSelect) {
        editCatSelect.addEventListener('change', function() {
            if (this.value === 'otra') {
                editOtraContainer.classList.remove('hidden');
                document.getElementById('edit-nueva-categoria').required = true;
            } else {
                editOtraContainer.classList.add('hidden');
                document.getElementById('edit-nueva-categoria').required = false;
            }
        });
    }

    window.openEditModal = function(id, nombre, precio, categoria) {
        const form = document.getElementById('form-edit-product');
        form.action = "/admin/productos/" + id;
        document.getElementById('edit-nombre').value = nombre;
        document.getElementById('edit-precio').value = precio;
        
        // Chequear si la categoría actual está en las opciones
        let foundOption = false;
        for (let i = 0; i < editCatSelect.options.length; i++) {
            if (editCatSelect.options[i].value.toLowerCase() === (categoria || '').toLowerCase()) {
                editCatSelect.selectedIndex = i;
                foundOption = true;
                break;
            }
        }

        if (!foundOption) {
            editCatSelect.value = 'otra';
            editOtraContainer.classList.remove('hidden');
            document.getElementById('edit-nueva-categoria').value = categoria;
        } else {
            editOtraContainer.classList.add('hidden');
        }

        openModal('modal-edit-product');
    };
})();
