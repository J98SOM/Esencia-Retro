import './bootstrap';
// Confirmaciones y avisos con el diseño de Esencia Retro (reemplazo de alert/confirm)
import './dialogo';
import AuthService from './auth';

AuthService.initAuth().catch(() => {});
