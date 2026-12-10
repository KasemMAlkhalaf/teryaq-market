<?php

namespace App\Modules\Checkout\Http\Controllers;

use App\Modules\Checkout\Services\CheckoutService;
use App\Modules\Orders\Http\Resources\OrderPresenter;
use App\Modules\Payments\PaymentProviders;
use App\Shared\Exceptions\DomainException;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\ImageUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /checkout: preview the order, then place it. */
class CheckoutController
{
    public function __construct(
        private readonly CheckoutService $checkout,
        private readonly PaymentProviders $payments,
    ) {}

    /** GET /checkout?address_id=&coupon_code= : what the order would be, nothing saved. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate([
            'address_id' => ['nullable', 'integer'],
            'coupon_code' => ['nullable', 'string', 'max:40'],
        ]);
        $quote = $this->checkout->preview($request->user(), $data['address_id'] ?? null, $data['coupon_code'] ?? null);

        return ApiResponse::ok([
            'address' => $quote['address'] ? ['id' => $quote['address']->id, ...$quote['address']->snapshot(), 'one_line' => $quote['address']->oneLine()] : null,
            'groups' => array_map(fn ($g) => [
                'store' => ['id' => $g['store']->id, 'name' => $g['store']->name, 'city' => $g['store']->city],
                'items' => array_map(fn ($l) => [
                    'offer_id' => $l['offer']->id,
                    'name_ar' => $l['offer']->variant->product->name_ar,
                    'variant_title' => $l['offer']->variant->title_ar,
                    'image_url' => ImageUpload::url($l['offer']->variant->product->images->first()?->path),
                    'unit_price_minor' => $l['offer']->price_minor,
                    'quantity' => $l['quantity'],
                ], $g['lines']),
                'subtotal_minor' => $g['subtotal_minor'],
                'shipping_minor' => $g['shipping_minor'],
                'discount_minor' => $g['discount_minor'],
                'total_minor' => $g['total_minor'],
                'estimated_delivery_date' => now()->addDays($g['delivery_days'])->toDateString(),
            ], $quote['groups']),
            'totals' => $quote['totals'],
            'coupon' => $quote['coupon'] ? ['code' => $quote['coupon']->code, 'description_ar' => $quote['coupon']->description_ar] : null,
            'coupon_error' => $quote['coupon_error'],
            'problems' => $quote['problems'],
            'payment_methods' => $this->payments->available(),
            'can_place' => $quote['address'] !== null && $quote['groups'] !== [] && $quote['problems'] === [] && $quote['coupon_error'] === null,
        ]);
    }

    /**
     * POST /checkout, header Idempotency-Key (any unique string the app
     * makes per attempt). Sending the same key again returns the same order.
     */
    public function place(Request $request): JsonResponse
    {
        $key = (string) $request->header('Idempotency-Key');
        if (! preg_match('/^[A-Za-z0-9_\-:.]{8,80}$/', $key)) {
            throw new DomainException('idempotency_key_required', 'أعد المحاولة من التطبيق (مفتاح الطلب ناقص).', 400);
        }
        $data = $request->validate([
            'address_id' => ['required', 'integer'],
            'payment_method' => ['required', 'string', 'max:20'],
            'coupon_code' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:500'],
            // The total the customer saw; if it changed, they confirm again.
            'expected_total_minor' => ['nullable', 'integer', 'min:0'],
        ]);
        if (isset($data['notes'])) {
            $data['notes'] = trim(strip_tags($data['notes'])) ?: null;
        }

        [$order, $created] = $this->checkout->place($request->user(), $data, $key);

        return ApiResponse::ok(OrderPresenter::forCustomer($order->refresh()), ['created' => $created], $created ? 201 : 200);
    }
}
