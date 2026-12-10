<?php

namespace App\Modules\Sellers\Http\Resources;

use App\Modules\Sellers\Enums\StoreRole;
use App\Modules\Sellers\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * A store. When it comes through a user's membership (pivot loaded), also
 * says what that user is in the store.
 *
 * @mixin Store
 */
class StoreResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $pivot = $this->pivot ?? null;
        $permissions = $pivot ? (is_string($pivot->permissions) ? json_decode($pivot->permissions, true) : $pivot->permissions) : null;

        return [
            'id' => $this->id,
            'seller_id' => $this->seller_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'phone' => $this->phone,
            'city' => $this->city,
            'address' => $this->address,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'return_policy' => $this->return_policy,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'suspension_reason' => $this->suspension_reason,
            'logo_url' => self::mediaUrl($this->logo_path),
            'banner_url' => self::mediaUrl($this->banner_path),
            'rating_avg' => $this->rating_avg,
            'rating_count' => $this->rating_count,
            'created_at' => $this->created_at?->toIso8601String(),
            'my_role' => $this->when($pivot !== null, fn () => $pivot->role),
            'my_role_label' => $this->when($pivot !== null, fn () => StoreRole::from($pivot->role)->label()),
            'my_permissions' => $this->when($pivot !== null, fn () => array_values($permissions ?? [])),
        ];
    }

    public static function mediaUrl(?string $path): ?string
    {
        return $path ? Storage::disk('media')->url($path) : null;
    }
}
