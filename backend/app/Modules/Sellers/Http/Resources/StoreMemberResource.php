<?php

namespace App\Modules\Sellers\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Enums\StoreRole;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A person working in a store (a User loaded through store_users).
 *
 * @mixin User
 */
class StoreMemberResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $permissions = is_string($this->pivot->permissions) ? json_decode($this->pivot->permissions, true) : $this->pivot->permissions;

        return [
            'user_id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'role' => $this->pivot->role,
            'role_label' => StoreRole::from($this->pivot->role)->label(),
            'permissions' => array_values($permissions ?? []),
            'added_at' => $this->pivot->created_at?->toIso8601String(),
        ];
    }
}
