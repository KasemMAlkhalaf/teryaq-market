<?php

namespace App\Modules\Orders\Http\Resources;

use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderItem;
use App\Modules\Orders\Models\OrderStatusHistory;
use App\Modules\Orders\Models\SellerOrder;
use App\Modules\Payments\TeryaqPay;
use App\Shared\Support\ImageUpload;

/**
 * Orders as each side sees them. The customer sees their order and its
 * parts; a store sees only its part, with the customer's delivery details
 * and its money (commission, payable); staff see everything.
 */
final class OrderPresenter
{
    private const PAYMENT_LABELS = [
        'pending' => 'بانتظار الدفع عند الاستلام',
        'paid' => 'مدفوع',
        'failed' => 'فشل الدفع',
        'cancelled' => 'ملغى',
        'refunded' => 'مسترد',
    ];

    /** A row in the customer's order list. */
    public static function summary(Order $order): array
    {
        $parts = $order->relationLoaded('sellerOrders') ? $order->sellerOrders : $order->sellerOrders()->get();

        return [
            'number' => $order->number,
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'placed_at' => $order->placed_at->toIso8601String(),
            'total_minor' => $order->total_minor,
            'currency' => $order->currency,
            'items_count' => (int) $parts->sum(fn (SellerOrder $so) => $so->items->sum(fn (OrderItem $i) => $i->activeQuantity())),
            'stores_count' => $parts->count(),
            'image_url' => ImageUpload::url($parts->first()?->items->first()?->image_path),
        ];
    }

    /** The customer's full order. */
    public static function forCustomer(Order $order): array
    {
        $order->loadMissing(['sellerOrders.store', 'sellerOrders.items', 'sellerOrders.history', 'payments']);

        return [
            ...self::summary($order),
            'address' => $order->address,
            'payment_method' => $order->payment_method,
            'payment_status' => $order->payment_status,
            'payment_status_label' => $order->payment_method === 'teryaq_pay' && $order->payment_status === 'pending'
                ? 'بانتظار الدفع من ترياق بنك'
                : (self::PAYMENT_LABELS[$order->payment_status] ?? $order->payment_status),
            'payment_action' => self::paymentAction($order),
            'coupon_code' => $order->coupon_code,
            'notes' => $order->notes,
            'totals' => self::totals($order),
            'seller_orders' => $order->sellerOrders->map(fn (SellerOrder $so) => [
                ...self::part($so),
                'can_cancel' => $so->status->allows('customer', SellerOrderStatus::Cancelled),
            ])->values(),
            'can_cancel' => $order->sellerOrders->contains(fn (SellerOrder $so) => $so->status->allows('customer', SellerOrderStatus::Cancelled)),
            'can_confirm_receipt' => $order->sellerOrders->contains(fn (SellerOrder $so) => $so->status === SellerOrderStatus::Delivered),
        ];
    }

    /** For an unpaid Teryaq Bank order: what the app opens to pay. */
    private static function paymentAction(Order $order): ?array
    {
        $payment = $order->payments->sortByDesc('id')->first();
        if ($order->payment_method !== 'teryaq_pay' || $payment === null || $payment->status !== 'pending') {
            return null;
        }

        return [
            'type' => 'teryaq_pay',
            'payment_id' => $payment->reference,
            'qr_payload' => TeryaqPay::payload($payment->reference),
            'amount_minor' => $payment->amount_minor,
            'expires_at' => $payment->expires_at?->toIso8601String(),
        ];
    }

    /** A store's part, as the store sees it. */
    public static function forSeller(SellerOrder $so): array
    {
        $so->loadMissing(['order.user', 'items', 'history', 'store']);
        $order = $so->order;

        return [
            ...self::part($so),
            'order_number' => $order->number,
            'placed_at' => $order->placed_at->toIso8601String(),
            'payment_method' => $order->payment_method,
            'customer' => [
                'name' => $order->address['recipient_name'] ?? $order->user->name,
                'phone' => $order->address['phone'] ?? $order->user->phone,
            ],
            'address' => $order->address,
            'notes' => $order->notes,
            'commission_bp' => $so->commission_bp,
            'commission_minor' => $so->commission_minor,
            'seller_payable_minor' => $so->seller_payable_minor,
            // What the store can do next (the server checks again anyway).
            'next_statuses' => collect(SellerOrderStatus::cases())
                ->filter(fn (SellerOrderStatus $s) => $so->status->allows('seller', $s))
                ->map(fn (SellerOrderStatus $s) => ['value' => $s->value, 'label' => $s->label()])
                ->values(),
        ];
    }

    /** Staff: the whole order, with each part's money. */
    public static function forAdmin(Order $order): array
    {
        $order->loadMissing(['user', 'sellerOrders.store', 'sellerOrders.items', 'sellerOrders.history', 'payments']);

        return [
            ...self::forCustomer($order),
            'customer' => ['id' => $order->user->id, 'name' => $order->user->name, 'phone' => $order->user->phone],
            'seller_orders' => $order->sellerOrders->map(fn (SellerOrder $so) => [
                ...self::part($so),
                'commission_minor' => $so->commission_minor,
                'seller_payable_minor' => $so->seller_payable_minor,
                'cancelled_by' => $so->cancelled_by,
            ])->values(),
            'payments' => $order->payments->map(fn ($p) => $p->only(['method', 'provider', 'status', 'amount_minor', 'paid_at']))->values(),
        ];
    }

    private static function part(SellerOrder $so): array
    {
        return [
            'id' => $so->id,
            'number' => $so->number,
            'store' => $so->store ? ['id' => $so->store->id, 'slug' => $so->store->slug, 'name' => $so->store->name, 'city' => $so->store->city, 'phone' => $so->store->phone] : null,
            'status' => $so->status->value,
            'status_label' => $so->status->label(),
            'step' => $so->status->step(),
            'estimated_delivery_date' => $so->estimated_delivery_date?->toDateString(),
            'cancel_reason' => $so->cancel_reason,
            'subtotal_minor' => $so->subtotal_minor,
            'discount_minor' => $so->discount_minor,
            'shipping_minor' => $so->shipping_minor,
            'total_minor' => $so->total_minor,
            'items' => $so->items->map(fn (OrderItem $i) => [
                'id' => $i->id,
                'product_id' => $i->product_id,
                'name_ar' => $i->name_ar,
                'variant_title' => $i->variant_title,
                'sku' => $i->sku,
                'image_url' => ImageUpload::url($i->image_path),
                'unit_price_minor' => $i->unit_price_minor,
                'quantity' => $i->quantity,
                'cancelled_quantity' => $i->cancelled_quantity,
                'line_total_minor' => $i->unit_price_minor * $i->activeQuantity(),
                'warranty_months' => $i->warranty_months,
            ])->values(),
            'history' => $so->history->map(fn (OrderStatusHistory $h) => [
                'status' => $h->to_status,
                'status_label' => SellerOrderStatus::from($h->to_status)->label(),
                'by' => $h->actor_type,
                'note' => $h->note,
                'at' => $h->created_at->toIso8601String(),
            ])->values(),
        ];
    }

    private static function totals(Order $order): array
    {
        return [
            'subtotal_minor' => $order->subtotal_minor,
            'discount_minor' => $order->discount_minor,
            'shipping_minor' => $order->shipping_minor,
            'total_minor' => $order->total_minor,
            'currency' => $order->currency,
        ];
    }
}
