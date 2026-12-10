<?php

namespace App\Modules\Sellers\Models;

use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Enums\StoreRole;
use App\Modules\Sellers\Enums\StoreStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** What customers see and buy from. Belongs to a seller. */
class Store extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name', 'slug', 'description', 'logo_path', 'banner_path', 'phone',
        'city', 'address', 'lat', 'lng', 'return_policy',
    ];

    protected function casts(): array
    {
        return [
            'status' => StoreStatus::class,
            'lat' => 'float',
            'lng' => 'float',
            'rating_avg' => 'float',
        ];
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'store_users')
            ->withPivot(['role', 'permissions'])
            ->withTimestamps();
    }

    public function offers(): HasMany
    {
        return $this->hasMany(SellerOffer::class);
    }

    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class);
    }

    /** @param Builder<Store> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', StoreStatus::Active);
    }

    /**
     * What customers may see: an active store of an approved seller. A
     * suspended seller's stores disappear without touching their own status.
     *
     * @param  Builder<Store>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        $query->active()->whereHas('seller', fn ($q) => $q->where('status', SellerStatus::Approved));
    }

    public function isVisible(): bool
    {
        return $this->status === StoreStatus::Active && $this->seller?->status === SellerStatus::Approved;
    }

    /** The owner's account (through the seller). */
    public function owner(): ?User
    {
        return $this->seller?->owner;
    }

    /** The user's role in this store, or null if they don't work here. */
    public function roleOf(User $user): ?StoreRole
    {
        $role = $this->members()->whereKey($user->id)->first()?->pivot->role;

        return $role ? StoreRole::from($role) : null;
    }

    /** @return array{role: StoreRole, permissions: list<string>}|null */
    public function membershipOf(User $user): ?array
    {
        $pivot = $this->members()->whereKey($user->id)->first()?->pivot;
        if (! $pivot) {
            return null;
        }

        $permissions = is_string($pivot->permissions) ? json_decode($pivot->permissions, true) : $pivot->permissions;

        return ['role' => StoreRole::from($pivot->role), 'permissions' => array_values($permissions ?? [])];
    }
}
