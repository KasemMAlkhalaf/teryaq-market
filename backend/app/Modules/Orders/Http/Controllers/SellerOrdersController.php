<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Orders\Http\Resources\OrderPresenter;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\SellerOrder;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Models\Store;
use App\Modules\Sellers\Services\StoreAccess;
use App\Shared\Http\ApiResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /seller/stores/{store}/orders: what the store has to prepare (ability orders.process). */
class SellerOrdersController
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly StoreAccess $access,
    ) {}

    /** Oldest first for open orders (a work queue), newest first otherwise. */
    public function index(Request $request, Store $store): JsonResponse
    {
        $this->access->authorize($request->user(), $store, StoreAbility::ProcessOrders);
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(SellerOrderStatus::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $open = in_array($filters['status'] ?? null, ['pending', 'confirmed', 'processing'], true);

        $page = SellerOrder::where('store_id', $store->id)
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->with(['order.user', 'items', 'history', 'store'])
            ->orderBy('created_at', $open ? 'asc' : 'desc')
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::ok(collect($page->items())->map(OrderPresenter::forSeller(...))->values(), [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
            'counts' => SellerOrder::where('store_id', $store->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
        ]);
    }

    public function show(Request $request, Store $store, SellerOrder $sellerOrder): JsonResponse
    {
        $this->guard($request, $store, $sellerOrder);

        return ApiResponse::ok(OrderPresenter::forSeller($sellerOrder));
    }

    /** {"status": "confirmed" | "processing" | "shipped" | "delivered", "note"?} */
    public function status(Request $request, Store $store, SellerOrder $sellerOrder): JsonResponse
    {
        $this->guard($request, $store, $sellerOrder);
        $data = $request->validate([
            'status' => ['required', Rule::in(['confirmed', 'processing', 'shipped', 'delivered'])],
            'note' => ['nullable', 'string', 'max:300'],
        ]);
        $so = $this->orders->transition($sellerOrder, SellerOrderStatus::from($data['status']), 'seller', $request->user(), $data['note'] ?? null);

        return ApiResponse::ok(OrderPresenter::forSeller($so->refresh()));
    }

    public function cancel(Request $request, Store $store, SellerOrder $sellerOrder): JsonResponse
    {
        $this->guard($request, $store, $sellerOrder);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']], [
            'reason.required' => 'اكتب سبب الإلغاء؛ سيراه الزبون.',
        ]);
        $so = $this->orders->transition($sellerOrder, SellerOrderStatus::Cancelled, 'seller', $request->user(), $data['reason']);

        return ApiResponse::ok(OrderPresenter::forSeller($so->refresh()));
    }

    /** Partial fulfilment: {"quantity": n, "reason": "..."} */
    public function cancelItem(Request $request, Store $store, SellerOrder $sellerOrder, OrderItem $item): JsonResponse
    {
        $this->guard($request, $store, $sellerOrder);
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
        ]);
        $so = $this->orders->cancelItem($sellerOrder, $item, $data['quantity'], 'seller', $request->user(), $data['reason']);

        return ApiResponse::ok(OrderPresenter::forSeller($so->refresh()));
    }

    private function guard(Request $request, Store $store, SellerOrder $sellerOrder): void
    {
        $this->access->authorize($request->user(), $store, StoreAbility::ProcessOrders);
        if ($sellerOrder->store_id !== $store->id) {
            throw (new ModelNotFoundException)->setModel(SellerOrder::class, [$sellerOrder->id]);
        }
    }
}
