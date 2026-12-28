<?php

namespace App\Support;

/**
 * Roles del sistema. La única fuente confiable del rol de un usuario es
 * users.role_id -> roles.name (ver User::rolNormalizado()).
 *
 * La columna heredada users.role (string, default 'user') NO se usa para
 * autorizar: se conserva solo por compatibilidad con migraciones históricas.
 */
final class Roles
{
    public const ADMIN = 'admin';
    public const COCINA = 'cocina';
    public const MESERO = 'mesero';

    /** Roles reconocidos. Cualquier otro nombre (o null) se trata como "sin rol": denegación por defecto. */
    public const TODOS = [self::ADMIN, self::COCINA, self::MESERO];

    /**
     * Normaliza un nombre de rol. Devuelve null si no es un rol reconocido.
     */
    public static function normalizar(?string $nombre): ?string
    {
        if ($nombre === null) {
            return null;
        }

        $nombre = strtolower(trim($nombre));

        return in_array($nombre, self::TODOS, true) ? $nombre : null;
    }

    /**
     * Los roles del sistema no se pueden renombrar ni eliminar, porque la
     * autorización depende de su nombre.
     */
    public static function esDeSistema(?string $nombre): bool
    {
        return self::normalizar($nombre) !== null;
    }
}
