<?php

namespace App\Modules\Sellers\Services;

use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Enums\StoreRole;
use App\Modules\Sellers\Enums\StoreStatus;
use App\Modules\Sellers\Models\Store;
use App\Shared\Exceptions\DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Seller data isolation: who may do what inside one store, decided on the
 * server from store_users. Someone who doesn't work in a store gets 404,
 * not 403, so store ids can't be probed.
 */
class StoreAccess
{
    /** @return array{role: StoreRole, permissions: list<string>} */
    public function authorize(User $user, Store $store, StoreAbility $ability): array
    {
        $membership = $store->membershipOf($user);
        if ($membership === null) {
            throw (new ModelNotFoundException)->setModel(Store::class, [$store->id]);
        }
        if (! $membership['role']->can($ability, $membership['permissions'])) {
            throw new AuthorizationException;
        }

        return $membership;
    }

    /** Changes are refused while the store or its seller is suspended. Reading still works. */
    public function assertWritable(Store $store): void
    {
        if ($store->seller->status !== SellerStatus::Approved) {
            throw new DomainException('seller_not_approved', 'حساب البائع غير مفعّل حالياً، لا يمكن تعديل المتجر.', 403);
        }
        if ($store->status === StoreStatus::Suspended) {
            throw new DomainException('store_suspended', 'المتجر موقوف من إدارة ترياق ماركت.', 403);
        }
    }
}
