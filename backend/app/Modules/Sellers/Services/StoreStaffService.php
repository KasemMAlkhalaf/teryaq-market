<?php

namespace App\Modules\Sellers\Services;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Enums\StoreRole;
use App\Modules\Sellers\Models\Store;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Store employees. Rules:
 * - The owner is fixed: never added, changed or removed here.
 * - Only the owner manages managers. Owners and managers manage staff.
 * - Nobody changes their own membership.
 * - The person must already have a Teryaq Market account.
 */
class StoreStaffService
{
    public function __construct(
        private readonly StoreAccess $access,
        private readonly Audit $audit,
    ) {}

    /** @param list<string> $permissions extra abilities (staff only) */
    public function add(User $actor, Store $store, string $phone, StoreRole $role, array $permissions = []): User
    {
        $membership = $this->access->authorize($actor, $store, StoreAbility::ManageStaff);
        $this->access->assertWritable($store);
        $this->assertMayAssign($membership['role'], $role);

        $target = User::where('phone', $phone)->first();
        if (! $target) {
            throw new DomainException('user_not_found', 'لا يوجد حساب بهذا الرقم. اطلب من الشخص التسجيل في ترياق ماركت أولاً.', 404);
        }
        if (! $target->isActive()) {
            throw new DomainException('user_suspended', 'هذا الحساب موقوف.', 422);
        }
        if ($store->membershipOf($target) !== null) {
            throw new DomainException('already_member', 'هذا الشخص يعمل في المتجر مسبقاً.', 409);
        }

        $permissions = $role === StoreRole::Staff ? array_values(array_unique($permissions)) : [];

        DB::transaction(function () use ($actor, $store, $target, $role, $permissions) {
            $store->members()->attach($target->id, ['role' => $role->value, 'permissions' => json_encode($permissions)]);
            // The seller role opens the seller dashboard; what they see inside
            // is limited by this membership.
            $target->assignRole(RoleName::Seller);
            $this->audit->record('store.member_added', $store, [
                'user_id' => $target->id,
                'role' => $role->value,
                'permissions' => $permissions,
            ], $actor);
        });

        return $target;
    }

    /** @param list<string> $permissions */
    public function update(User $actor, Store $store, User $target, StoreRole $role, array $permissions = []): void
    {
        $membership = $this->access->authorize($actor, $store, StoreAbility::ManageStaff);
        $this->access->assertWritable($store);
        $current = $this->targetMembership($actor, $store, $target);
        $this->assertMayAssign($membership['role'], $current['role']);
        $this->assertMayAssign($membership['role'], $role);

        $permissions = $role === StoreRole::Staff ? array_values(array_unique($permissions)) : [];

        DB::transaction(function () use ($actor, $store, $target, $role, $permissions, $current) {
            $store->members()->updateExistingPivot($target->id, ['role' => $role->value, 'permissions' => json_encode($permissions)]);
            $this->audit->record('store.member_updated', $store, [
                'user_id' => $target->id,
                'from' => ['role' => $current['role']->value, 'permissions' => $current['permissions']],
                'to' => ['role' => $role->value, 'permissions' => $permissions],
            ], $actor);
        });
    }

    public function remove(User $actor, Store $store, User $target): void
    {
        $membership = $this->access->authorize($actor, $store, StoreAbility::ManageStaff);
        $current = $this->targetMembership($actor, $store, $target);
        $this->assertMayAssign($membership['role'], $current['role']);

        DB::transaction(function () use ($actor, $store, $target, $current) {
            $store->members()->detach($target->id);
            // No store left and no business of their own: no seller dashboard.
            if (! $target->stores()->exists() && ! $target->seller()->exists()) {
                $target->removeRole(RoleName::Seller);
            }
            $this->audit->record('store.member_removed', $store, ['user_id' => $target->id, 'role' => $current['role']->value], $actor);
        });
    }

    /** @return array{role: StoreRole, permissions: list<string>} */
    private function targetMembership(User $actor, Store $store, User $target): array
    {
        if ($actor->is($target)) {
            throw new DomainException('cannot_target_self', 'لا يمكنك تعديل عضويتك بنفسك.', 422);
        }
        $current = $store->membershipOf($target);
        if ($current === null) {
            throw (new ModelNotFoundException)->setModel(User::class, [$target->id]);
        }
        if ($current['role'] === StoreRole::Owner) {
            throw new DomainException('cannot_change_owner', 'لا يمكن تعديل مالك المتجر.', 403);
        }

        return $current;
    }

    private function assertMayAssign(StoreRole $actorRole, StoreRole $role): void
    {
        if ($role === StoreRole::Owner) {
            throw new DomainException('invalid_role', 'لا يمكن إضافة مالك ثانٍ للمتجر.', 422);
        }
        if ($role === StoreRole::Manager && $actorRole !== StoreRole::Owner) {
            throw new AuthorizationException;
        }
    }
}
