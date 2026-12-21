<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Crea el administrador inicial si no existe.
 *
 * No hay contraseñas predefinidas en el código:
 *  - SEED_ADMIN_EMAIL    (opcional, por defecto admin@example.com)
 *  - SEED_ADMIN_PASSWORD (opcional; si no se define se genera una aleatoria
 *    y se muestra una sola vez en la consola)
 */
class UserSeeder extends Seeder
{
    public function run(): void
    {
        $adminRole = Role::where('name', 'admin')->first();
        $email = env('SEED_ADMIN_EMAIL', 'admin@example.com');

        if (User::where('email', $email)->exists()) {
            $this->command?->info("El usuario {$email} ya existe; no se modifica.");

            return;
        }

        $password = env('SEED_ADMIN_PASSWORD');
        $generada = empty($password);
        if ($generada) {
            $password = Str::password(20);
        }

        if (strlen($password) < 12) {
            throw new \RuntimeException('SEED_ADMIN_PASSWORD debe tener al menos 12 caracteres.');
        }

        User::create([
            'name' => 'Admin User',
            'email' => $email,
            'password' => $password,
            'role_id' => $adminRole?->id,
            'email_verified_at' => now(),
        ]);

        if ($generada) {
            $this->command?->warn("Administrador {$email} creado con contraseña generada: {$password}");
            $this->command?->warn('Guárdala en un lugar seguro y cámbiala tras el primer acceso. No se volverá a mostrar.');
        } else {
            $this->command?->info("Administrador {$email} creado con la contraseña de SEED_ADMIN_PASSWORD.");
        }
    }
}
