<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Support\Roles;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'email', 'password', 'role_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Get the role relationship.
     */
    public function rol(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    /**
     * Alias for rol relationship.
     */
    public function role(): BelongsTo
    {
        return $this->rol();
    }

    /**
     * Rol del usuario para decisiones de autorización.
     *
     * Única fuente confiable: role_id -> roles.name. La columna heredada
     * "role" (string) se ignora deliberadamente, porque además oculta a la
     * relación role() cuando se accede como $user->role.
     * Devuelve null si el rol es nulo o no reconocido (denegación por defecto).
     */
    public function rolNormalizado(): ?string
    {
        return Roles::normalizar($this->rol?->name);
    }

    public function tieneRol(string ...$roles): bool
    {
        $rol = $this->rolNormalizado();

        return $rol !== null && in_array($rol, $roles, true);
    }

    public function esAdmin(): bool
    {
        return $this->tieneRol(Roles::ADMIN);
    }

    /**
     * Get the API tokens relationship.
     */
    public function apiTokens(): HasMany
    {
        return $this->hasMany(ApiToken::class);
    }
}
