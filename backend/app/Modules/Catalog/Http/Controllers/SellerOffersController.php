<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Enums\OfferStatus;
use App\Modules\Catalog\Http\Requests\OfferRequest;
use App\Modules\Catalog\Http\Resources\SellerOfferResource;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Catalog\Services\OfferService;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Models\Store;
use App\Modules\Sellers\Services\StoreAccess;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /seller/stores/{store}/offers: what the store sells, at what price, with how much stock. */
class SellerOffersController
{
    public function __construct(
        private readonly OfferService $offers,
        private readonly StoreAccess $access,
    ) {}

    public function index(Request $request, Store $store): JsonResponse
    {
        $this->access->authorize($request->user(), $store, StoreAbility::ViewStore);
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(OfferStatus::class)],
            'low_stock' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = $store->offers()
            ->with(['inventory', 'variant.product.images'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['low_stock'] ?? false, fn ($q) => $q->whereHas('inventory', fn ($i) => $i->whereRaw('quantity - reserved <= low_stock_threshold')))
            ->orderByDesc('updated_at')
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::paginated($page, SellerOfferResource::class);
    }

    public function store(OfferRequest $request, Store $store): JsonResponse
    {
        return ApiResponse::created($this->full($this->offers->create($request->user(), $store, $request->validated())));
    }

    public function show(Request $request, Store $store, SellerOffer $offer): JsonResponse
    {
        $this->access->authorize($request->user(), $store, StoreAbility::ViewStore);

        return ApiResponse::ok($this->full($this->offers->owned($store, $offer)));
    }

    public function update(OfferRequest $request, Store $store, SellerOffer $offer): JsonResponse
    {
        return ApiResponse::ok($this->full($this->offers->update($request->user(), $store, $offer, $request->validated())));
    }

    public function status(Request $request, Store $store, SellerOffer $offer): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:active,paused']]);

        return ApiResponse::ok($this->full($this->offers->setStatus($request->user(), $store, $offer, OfferStatus::from($data['status']))));
    }

    public function stock(Request $request, Store $store, SellerOffer $offer): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:1000000'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);
        $this->offers->setStock($request->user(), $store, $offer, $data['quantity'], $data['low_stock_threshold'] ?? null);

        return ApiResponse::ok($this->full($offer));
    }

    public function destroy(Request $request, Store $store, SellerOffer $offer): JsonResponse
    {
        $this->offers->delete($request->user(), $store, $offer);

        return ApiResponse::noContent();
    }

    private function full(SellerOffer $offer): SellerOfferResource
    {
        return new SellerOfferResource($offer->refresh()->load(['inventory', 'variant.product.images']));
    }
}
