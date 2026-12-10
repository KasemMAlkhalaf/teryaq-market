<?php

namespace App\Modules\Sellers\Http\Controllers;

use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Enums\StoreStatus;
use App\Modules\Sellers\Http\Requests\StoreRequest;
use App\Modules\Sellers\Http\Resources\StoreResource;
use App\Modules\Sellers\Models\Store;
use App\Modules\Sellers\Services\StoreAccess;
use App\Modules\Sellers\Services\StoreService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\File;

/** /seller/stores: stores the signed-in user works in. */
class SellerStoresController
{
    public function __construct(
        private readonly StoreService $stores,
        private readonly StoreAccess $access,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::ok(StoreResource::collection($request->user()->stores()->orderBy('stores.id')->get()));
    }

    public function store(StoreRequest $request): JsonResponse
    {
        $store = $this->stores->create($request->user(), $request->validated());

        return ApiResponse::created(new StoreResource($this->withMembership($request, $store)));
    }

    public function show(Request $request, Store $store): JsonResponse
    {
        $this->access->authorize($request->user(), $store, StoreAbility::ViewStore);

        return ApiResponse::ok(new StoreResource($this->withMembership($request, $store)));
    }

    public function update(StoreRequest $request, Store $store): JsonResponse
    {
        $this->stores->update($request->user(), $store, $request->validated());

        return ApiResponse::ok(new StoreResource($this->withMembership($request, $store)));
    }

    public function status(Request $request, Store $store): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:active,inactive']]);
        $this->stores->setStatus($request->user(), $store, StoreStatus::from($data['status']));

        return ApiResponse::ok(new StoreResource($this->withMembership($request, $store)));
    }

    /** POST /seller/stores/{store}/logo and /banner, multipart field `image`. */
    public function image(Request $request, Store $store, string $kind): JsonResponse
    {
        $request->validate([
            'image' => ['required', File::image()->types(config('market.uploads.image_mimes'))->max(config('market.uploads.image_max_kb'))],
        ], [
            'image.image' => 'الملف يجب أن يكون صورة.',
            'image.mimes' => 'الصورة يجب أن تكون JPG أو PNG أو WEBP.',
            'image.max' => 'حجم الصورة أكبر من المسموح (5 ميغابايت).',
        ]);
        $this->stores->setImage($request->user(), $store, $kind, $request->file('image'));

        return ApiResponse::ok(new StoreResource($this->withMembership($request, $store)));
    }

    /** Reloads the store through the user's membership, so my_role is included. */
    private function withMembership(Request $request, Store $store): Store
    {
        return $request->user()->stores()->whereKey($store->id)->firstOrFail();
    }
}
