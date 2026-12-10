<?php

namespace App\Modules\Cart\Http\Controllers;

use App\Modules\Cart\Models\CartItem;
use App\Modules\Cart\Services\CartService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /cart: the signed-in customer's cart. Every write answers with the whole, re-priced cart. */
class CartController
{
    public function __construct(private readonly CartService $cart) {}

    public function show(Request $request): JsonResponse
    {
        return ApiResponse::ok($this->cart->view($request->user()));
    }

    public function add(Request $request): JsonResponse
    {
        $data = $request->validate([
            'offer_id' => ['required', 'integer'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:'.CartService::MAX_LINE_QUANTITY],
        ]);
        $this->cart->add($request->user(), $data['offer_id'], $data['quantity'] ?? 1);

        return ApiResponse::ok($this->cart->view($request->user()), status: 201);
    }

    public function update(Request $request, CartItem $item): JsonResponse
    {
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:1', 'max:'.CartService::MAX_LINE_QUANTITY]]);
        $this->cart->setQuantity($request->user(), $item, $data['quantity']);

        return ApiResponse::ok($this->cart->view($request->user()));
    }

    public function remove(Request $request, CartItem $item): JsonResponse
    {
        $this->cart->remove($request->user(), $item);

        return ApiResponse::ok($this->cart->view($request->user()));
    }

    public function clear(Request $request): JsonResponse
    {
        $this->cart->clear($request->user());

        return ApiResponse::ok($this->cart->view($request->user()));
    }
}
