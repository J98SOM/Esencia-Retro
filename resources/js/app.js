// Fase 06: el panel web usa la sesión de Laravel, así que ya no se cargan aquí:
//  - axios (window.axios no se usaba en ninguna vista ni script);
//  - auth.js (token de la API en localStorage; consultaba /api/me en cada página si existía
//    un token, sin uso en el panel web; la autenticación de la API no cambia);
//  - Echo y Pusher en todas las páginas: ahora se descargan solo en las pantallas que se
//    suscriben al tiempo real (ver tiempo-real.js y echo.js).
// Confirmaciones y avisos con el diseño de Esencia Retro (reemplazo de alert/confirm)
import './dialogo';
import './tiempo-real';
