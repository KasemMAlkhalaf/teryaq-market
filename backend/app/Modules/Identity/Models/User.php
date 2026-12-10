<?php

namespace App\Modules\Identity\Models;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\Store;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['name', 'phone', 'email', 'password', 'locale'])]
#[Hidden(['password', 'remember_token'])]
#[UseFactory(UserFactory::class)]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    /** Permission names, loaded once per request. */
    private ?array $permissionCache = null;

    protected function casts(): array
    {
        return [
            'phone_verified_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'suspended_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)->withPivot('created_at');
    }

    /** The seller business this user applied with, if any. */
    public function seller(): HasOne
    {
        return $this->hasOne(Seller::class, 'owner_id');
    }

    /** Stores this user works in (owner, manager or staff). */
    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class, 'store_users')
            ->withPivot(['role', 'permissions'])
            ->withTimestamps();
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function hasRole(RoleName|string ...$roles): bool
    {
        $names = array_map(fn ($r) => $r instanceof RoleName ? $r->value : $r, $roles);

        return $this->roles->pluck('name')->intersect($names)->isNotEmpty();
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->hasRole(RoleName::SuperAdmin)) {
            return true;
        }

        $this->permissionCache ??= $this->roles()
            ->with('permissions:id,name')
            ->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('name'))
            ->unique()
            ->values()
            ->all();

        return in_array($permission, $this->permissionCache, true);
    }

    public function assignRole(RoleName|string $role): void
    {
        $name = $role instanceof RoleName ? $role->value : $role;
        $roleId = Role::where('name', $name)->value('id');
        if ($roleId === null) {
            throw new \InvalidArgumentException("Unknown role [$name]. Run the RolesAndPermissionsSeeder.");
        }
        $this->roles()->syncWithoutDetaching([$roleId => ['created_at' => now()]]);
        $this->unsetRelation('roles');
        $this->permissionCache = null;
    }

    public function removeRole(RoleName|string $role): void
    {
        $name = $role instanceof RoleName ? $role->value : $role;
        $this->roles()->detach(Role::where('name', $name)->value('id'));
        $this->unsetRelation('roles');
        $this->permissionCache = null;
    }

    /** Blocks the account and signs it out of every device. */
    public function suspend(?string $reason = null): void
    {
        $this->forceFill([
            'status' => self::STATUS_SUSPENDED,
            'suspended_at' => now(),
            'suspension_reason' => $reason,
        ])->save();
        $this->tokens()->delete();
    }

    public function unsuspend(): void
    {
        $this->forceFill([
            'status' => self::STATUS_ACTIVE,
            'suspended_at' => null,
            'suspension_reason' => null,
        ])->save();
    }
}
