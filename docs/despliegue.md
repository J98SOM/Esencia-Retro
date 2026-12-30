# Despliegue e integración entre entornos

Este documento no contiene credenciales. Los valores reales se configuran como
variables del entorno de cada servicio, nunca en archivos versionados, informes
ni comandos que queden en el historial.

## Ramas y entornos

| Rama | Entorno | Uso |
|---|---|---|
| `EsenciaRetroDesarrollo` | Desarrollo | Trabajo diario; cada fase se publica aquí con autorización. |
| `Testing` | Testing (Railway) | Validación integrada de fases cerradas con una copia de datos. |
| `Production` | Production (Railway) | Operación real del bar. |
| `main` | — | Referencia; no se modifica sin decisión explícita. |

## Configuración necesaria

Variables (ver `.env.example`; los valores dependen del entorno):

- **Aplicación:** `APP_NAME`, `APP_ENV=production`, `APP_KEY`, `APP_DEBUG=false`,
  `APP_URL`, `APP_TIMEZONE`, `APP_LOCALE`.
- **Base de datos:** `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`,
  `DB_USERNAME`, `DB_PASSWORD` (o `DB_URL`). Aislamiento `READ COMMITTED` por
  defecto (`DB_ISOLATION_LEVEL`); no cambiarlo.
- **Sesión y caché:** `SESSION_DRIVER`, `SESSION_LIFETIME`, `CACHE_STORE`,
  `QUEUE_CONNECTION`.
- **Tiempo real:** `BROADCAST_CONNECTION=pusher`, `PUSHER_APP_ID`,
  `PUSHER_APP_KEY`, `PUSHER_APP_SECRET`, `PUSHER_APP_CLUSTER` y las variables
  `VITE_PUSHER_*`. Las `VITE_*` se incrustan **al compilar**: deben existir
  cuando se ejecuta `npm run build`.
- **Imágenes:** `CLOUDINARY_URL` (`cloudinary://<clave>:<secreto>@<cuenta>`).
  Se lee en `config/services.php` (`services.cloudinary.url`). Sin valor, las
  imágenes nuevas se guardan en `public/img/productos`, que no persiste entre
  despliegues de Railway.
- **Semilla inicial (solo instalaciones nuevas):** `SEED_ADMIN_EMAIL`,
  `SEED_ADMIN_PASSWORD`.

Pasos de construcción:

1. `composer install --no-dev --optimize-autoloader`
2. `npm ci && npm run build` (obligatorio: sin `public/build` las páginas no
   cargan estilos ni scripts; no se usa ningún CDN).
3. `php artisan migrate --force` (solo migraciones nuevas; con respaldo previo).
4. OPcache activo en PHP.

Cachés de Laravel (`config:cache`, `route:cache`, `view:cache`): desde la fase 07
el código no lee `env()` fuera de `config/` y no quedan rutas con closures
propias. Las tres cachés se comprobaron en local: 128 rutas, configuración de
Cloudinary leída desde la caché y 23 pantallas de los tres roles sin errores.
**Todavía no están activadas en Railway**: activarlas es una decisión de la fase
de infraestructura. Al activarlas, cualquier cambio de variables exige volver a
generar la caché (`php artisan config:cache`) o redeplegar.

## Procedimiento seguro de integración

Desarrollo → Testing → Production, siempre con autorización explícita para cada
publicación y sin `push --force`.

1. **Desarrollo.** Fase cerrada: suite completa (incluida concurrencia) en verde,
   `npm run build` por separado, árbol limpio, sin `.env`, respaldos, SQL ni
   herramientas temporales en los commits.
2. **Antes de Testing.** `git fetch` y comprobar que la rama remota está en el
   commit esperado. Respaldar la base de Testing y verificar que el respaldo se
   restaura en una base local desechable.
3. **Testing.** Integrar las fases (merge sin reescribir historia), desplegar,
   ejecutar `php artisan migrate --force` y validar con usuarios de prueba:
   pedidos, cocina, cobro, Caja POS (apertura, venta, cierre), inventario,
   descuentos, alquileres (anticipo y abono), recibos y PDF, y Pusher real.
   Ejecutar `php artisan auditoria:integridad`.
4. **Production.** Solo después de validar Testing y con autorización: respaldo
   verificado, ventana sin caja abierta (no cerrar cajas automáticamente),
   despliegue, `migrate --force`, verificación autenticada de solo lectura y
   auditoría de integridad. Nunca crear ventas, cobros ni movimientos de prueba
   en Production.
5. **Ante cualquier fallo:** detenerse, no corregir datos históricos
   automáticamente, informar y decidir. La reversión es un redespliegue del
   commit anterior. La base solo se restaura con autorización, desde el
   respaldo verificado y sobre el destino correcto.

Prohibido en bases remotas: `migrate:fresh`, `migrate:refresh`, `migrate:reset`,
`migrate:rollback`, `db:wipe`, `DROP DATABASE`, `TRUNCATE` de tablas existentes,
seeders de prueba y pruebas automatizadas.
