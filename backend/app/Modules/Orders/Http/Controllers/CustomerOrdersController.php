<?php

namespace App\Modules\Orders\Http\Controllers;

use App\Modules\Orders\Http\Resources\OrderPresenter;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Services\OrderService;
use App\Shared\Http\ApiResponse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /orders: the signed-in customer's orders, by order number. */
class CustomerOrdersController
{
    public function __construct(private readonly OrderService $orders) {}

    public function index(Request $request): JsonResponse
    {
        $page = Order::where('user_id', $request->user()->id)
            ->with('sellerOrders.items')
            ->orderByDesc('placed_at')
            ->paginate(min(50, $request->integer('per_page', 20)));

        return ApiResponse::ok(collect($page->items())->map(OrderPresenter::summary(...))->values(), [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        return ApiResponse::ok(OrderPresenter::forCustomer($this->own($request, $order)));
    }

    /** Cancels every part the store hasn't started preparing. */
    public function cancel(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:300']]);
        $order = $this->orders->customerCancel($this->own($request, $order), $request->user(), $data['reason'] ?? null);

        return ApiResponse::ok(OrderPresenter::forCustomer($order));
    }

    public function confirmReceipt(Request $request, Order $order): JsonResponse
    {
        return ApiResponse::ok(OrderPresenter::forCustomer($this->orders->confirmReceipt($this->own($request, $order), $request->user())));
    }

    /** Someone else's order number answers 404, like an unknown one. */
    private function own(Request $request, Order $order): Order
    {
        if ($order->user_id !== $request->user()->id) {
            throw (new ModelNotFoundException)->setModel(Order::class);
        }

        return $order;
    }
}
