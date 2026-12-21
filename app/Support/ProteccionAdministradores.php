<?php

namespace App\Support;

use App\Models\Role;
use App\Models\User;

/**
 * Evita que el sistema quede sin ningún administrador.
 * Llamar dentro de una transacción para que el bloqueo sea efectivo.
 */
final class ProteccionAdministradores
{
    public const MENSAJE = 'No se puede eliminar ni cambiar el rol del último administrador.';

    public static function totalAdministradores(): int
    {
        return User::query()
            ->whereHas('rol', fn ($q) => $q->where('name', Roles::ADMIN))
            ->lockForUpdate()
            ->count();
    }

    /** ¿Eliminar a $usuario dejaría el sistema sin administradores? */
    public static function bloqueaEliminacion(User $usuario): bool
    {
        return $usuario->esAdmin() && self::totalAdministradores() <= 1;
    }

    /** ¿Asignar $nuevoRoleId a $usuario dejaría el sistema sin administradores? */
    public static function bloqueaCambioDeRol(User $usuario, $nuevoRoleId): bool
    {
        if (! $usuario->esAdmin()) {
            return false;
        }

        $nuevoRol = $nuevoRoleId ? Role::find($nuevoRoleId) : null;
        if (Roles::normalizar($nuevoRol?->name) === Roles::ADMIN) {
            return false;
        }

        return self::totalAdministradores() <= 1;
    }
}
