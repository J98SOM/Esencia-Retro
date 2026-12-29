import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                // Cobro de mesa: mismo tema con su escala de radios (ver resources/css/checkout.css)
                'resources/css/checkout.css',
                'resources/css/alquiler.css',
                'resources/js/alquiler.js',
                // Caja POS: venta directa y recibos (ver resources/views/alquiler/caja.blade.php)
                'resources/js/pages/caja.js',
                'resources/js/pos-printer.js',
                'resources/js/cobros-pendientes.js',
                // Confirmaciones y avisos propios (también en checkout, que no usa el layout admin)
                'resources/js/dialogo.js',
                // Cocina: lista de pedidos en tiempo real (ver resources/views/cocina/index.blade.php)
                'resources/js/pages/cocina.js',
                // Descuentos programados (ver resources/views/descuentos/index.blade.php)
                'resources/js/pages/descuentos.js',
                // Productos y Mesas (fase 07: antes incrustados en sus vistas)
                'resources/js/pages/productos.js',
                'resources/js/pages/mesas.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
        // Las páginas las sirve Laravel y llaman a /api en su mismo origen: no se
        // necesita proxy ni dirección fija de localhost para el backend.
    },
});
