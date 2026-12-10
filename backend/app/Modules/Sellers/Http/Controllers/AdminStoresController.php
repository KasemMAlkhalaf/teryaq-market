<?php

namespace App\Modules\Sellers\Http\Controllers;

use App\Modules\Sellers\Enums\StoreStatus;
use App\Modules\Sellers\Http\Resources\StoreResource;
use App\Modules\Sellers\Models\Store;
use App\Modules\Sellers\Services\StoreService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /admin/stores: every store on the marketplace (permission stores.manage). */
class AdminStoresController
{
    public function __construct(private readonly StoreService $stores) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(StoreStatus::class)],
            'seller_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Store::query()
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['seller_id'] ?? null, fn ($q, $id) => $q->where('seller_id', $id))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where('name', 'ilike', '%'.addcslashes($s, '%_\\').'%'))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::paginated($page, StoreResource::class);
    }

    public function show(Store $store): JsonResponse
    {
        return ApiResponse::ok(new StoreResource($store));
    }

    public function suspend(Request $request, Store $store): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return ApiResponse::ok(new StoreResource($this->stores->suspend($request->user(), $store, $data['reason'])));
    }

    public function reinstate(Request $request, Store $store): JsonResponse
    {
        return ApiResponse::ok(new StoreResource($this->stores->reinstate($request->user(), $store)));
    }
}
