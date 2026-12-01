<?php

namespace App\Models;

use App\Enums\Permission;
use App\Enums\Role;
use App\Support\BelongsToShop;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use BelongsToShop, HasApiTokens, HasUuids;

    protected $guarded = ['*'];

    protected $hidden = ['password', 'mfa_secret', 'remember_token'];

    protected function casts(): array
    {
        return [
            'role' => Role::class,
            'password' => 'hashed',
            'mfa_secret' => 'encrypted',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'mfa_enabled' => 'boolean',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function permissionRows(): HasMany
    {
        return $this->hasMany(EmployeePermission::class);
    }

    public function isSuperadmin(): bool
    {
        return $this->role === Role::Superadmin;
    }

    public function isOwner(): bool
    {
        return $this->role === Role::Owner;
    }

    public function isEmployee(): bool
    {
        return $this->role === Role::Employee;
    }

    /** @return list<string> */
    public function permissionList(): array
    {
        if ($this->isOwner()) {
            return Permission::values();
        }
        if (! $this->isEmployee()) {
            return [];
        }

        return $this->permissionRows()->pluck('permission')->all();
    }

    /** Refus par défaut : seul le propriétaire possède implicitement tous les droits de sa boutique. */
    public function hasPermission(Permission $permission): bool
    {
        if ($this->isOwner()) {
            return true;
        }

        return $this->isEmployee() && in_array($permission->value, $this->permissionList(), true);
    }
}
