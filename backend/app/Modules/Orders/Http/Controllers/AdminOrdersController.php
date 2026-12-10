<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Checkout\Models\Coupon;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Orders\Http\Resources\OrderPresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\SellerOrder;
use App\Modules\Orders\Services\OrderService;
use App\Shared\Audit\Audit;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /admin/orders (orders.view_all, orders.manage) and /admin/coupons (promotions.manage). */
class AdminOrdersController
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(OrderStatus::class)],
            'search' => ['nullable', 'string', 'max:60'],
            'store_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Order::query()
            ->with(['user', 'sellerOrders.items'])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['store_id'] ?? null, fn ($q, $id) => $q->whereHas('sellerOrders', fn ($s) => $s->where('store_id', $id)))
            ->when($filters['search'] ?? null, function ($q, string $s) {
                $phone = SyrianPhone::normalize($s);
                $q->where(fn ($w) => $w->where('number', 'ilike', '%'.addcslashes($s, '%_\\').'%')
                    ->when($phone, fn ($w) => $w->orWhereHas('user', fn ($u) => $u->where('phone', $phone))));
            })
            ->orderByDesc('placed_at')
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::ok(collect($page->items())->map(fn (Order $o) => [
            ...OrderPresenter::summary($o),
            'customer' => ['id' => $o->user->id, 'name' => $o->user->name, 'phone' => $o->user->phone],
            'payment_status' => $o->payment_status,
        ])->values(), [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function show(Order $order): JsonResponse
    {
        return ApiResponse::ok(OrderPresenter::forAdmin($order));
    }

    /** Staff may move a seller order along any valid path (e.g. a support case). */
    public function sellerOrderStatus(Request $request, SellerOrder $sellerOrder): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(SellerOrderStatus::class)],
            'note' => [Rule::requiredIf($request->input('status') === 'cancelled'), 'nullable', 'string', 'max:300'],
        ]);
        $this->orders->transition($sellerOrder, SellerOrderStatus::from($data['status']), 'admin', $request->user(), $data['note'] ?? null);

        return ApiResponse::ok(OrderPresenter::forAdmin($sellerOrder->order->refresh()));
    }

    // -------------------------------------------------------------- coupons

    public function coupons(): JsonResponse
    {
        return ApiResponse::ok(Coupon::orderByDesc('id')->get());
    }

    public function storeCoupon(Request $request): JsonResponse
    {
        $data = $request->validate($this->couponRules(true));
        $coupon = Coupon::create($data);
        $this->audit->record('coupon.created', $coupon, ['code' => $coupon->code], $request->user());

        return ApiResponse::created($coupon->refresh());
    }

    public function updateCoupon(Request $request, Coupon $coupon): JsonResponse
    {
        $data = $request->validate($this->couponRules(false, $coupon));
        $coupon->fill($data);
        $changed = array_keys($coupon->getDirty());
        $coupon->save();
        $this->audit->record('coupon.updated', $coupon, ['changed' => $changed], $request->user());

        return ApiResponse::ok($coupon);
    }

    /** @return array<string, mixed> */
    private function couponRules(bool $create, ?Coupon $coupon = null): array
    {
        $required = $create ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'min:3', 'max:40', 'regex:/^[A-Za-z0-9_-]+$/', Rule::unique('coupons', 'code')->ignore($coupon?->id)],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:200'],
            'type' => [$required, 'in:percent,fixed'],
            // Percent coupons: 1–90 (%); fixed: minor units.
            'value' => [$required, 'integer', 'min:1', 'max:'.(request('type', $coupon?->type) === 'percent' ? 90 : 1_000_000_000_000)],
            'max_discount_minor' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'min_subtotal_minor' => ['sometimes', 'integer', 'min:0'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],
            'usage_limit' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'per_user_limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
