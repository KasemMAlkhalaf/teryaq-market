<?php

namespace App\Modules\Sellers\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Enums\StoreRole;
use App\Modules\Sellers\Http\Requests\StoreMemberRequest;
use App\Modules\Sellers\Http\Resources\StoreMemberResource;
use App\Modules\Sellers\Models\Store;
use App\Modules\Sellers\Services\StoreAccess;
use App\Modules\Sellers\Services\StoreStaffService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /seller/stores/{store}/members: the store's employees. */
class StoreMembersController
{
    public function __construct(
        private readonly StoreStaffService $staff,
        private readonly StoreAccess $access,
    ) {}

    /** Everyone who works in the store may see who else does. */
    public function index(Request $request, Store $store): JsonResponse
    {
        $this->access->authorize($request->user(), $store, StoreAbility::ViewStore);

        return ApiResponse::ok(StoreMemberResource::collection($this->members($store)->get()), [
            'roles' => collect(StoreRole::cases())->map(fn (StoreRole $r) => ['value' => $r->value, 'label' => $r->label()]),
            'grantable_permissions' => collect(StoreAbility::grantable())->map(fn (StoreAbility $a) => ['value' => $a->value, 'label' => $a->label()]),
        ]);
    }

    public function store(StoreMemberRequest $request, Store $store): JsonResponse
    {
        $user = $this->staff->add(
            $request->user(),
            $store,
            $request->validated('phone'),
            StoreRole::from($request->validated('role')),
            $request->validated('permissions', []),
        );

        return ApiResponse::created(new StoreMemberResource($this->members($store)->whereKey($user->id)->firstOrFail()));
    }

    public function update(StoreMemberRequest $request, Store $store, User $user): JsonResponse
    {
        $this->staff->update(
            $request->user(),
            $store,
            $user,
            StoreRole::from($request->validated('role')),
            $request->validated('permissions', []),
        );

        return ApiResponse::ok(new StoreMemberResource($this->members($store)->whereKey($user->id)->firstOrFail()));
    }

    public function destroy(Request $request, Store $store, User $user): JsonResponse
    {
        $this->staff->remove($request->user(), $store, $user);

        return ApiResponse::noContent();
    }

    private function members(Store $store)
    {
        return $store->members()
            ->select(['users.id', 'users.name', 'users.phone'])
            ->orderByRaw("CASE store_users.role WHEN 'owner' THEN 0 WHEN 'manager' THEN 1 ELSE 2 END")
            ->orderBy('users.name');
    }
}
