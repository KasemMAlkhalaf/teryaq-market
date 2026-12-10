<?php

namespace App\Modules\Checkout\Services;

use App\Modules\Cart\Models\Cart;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Catalog\Services\CatalogQuery;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserAddress;
use App\Modules\Inventory\Services\ReservationService;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderStatusHistory;
use App\Modules\Payments\PaymentProvider;
use App\Modules\Payments\PaymentProviders;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cart → order, following the spec's flow: validate, verify prices and
 * availability, reserve stock, create the parent order and one seller order
 * per store, start the payment, empty the cart. All in one transaction:
 * anything failing leaves no order and no reservation behind.
 *
 * Safe to retry: the same Idempotency-Key from the same customer returns the
 * order already placed instead of placing it twice.
 */
class CheckoutService
{
    public function __construct(
        private readonly ReservationService $reservations,
        private readonly CouponService $coupons,
        private readonly DeliveryQuote $delivery,
        private readonly PaymentProviders $payments,
        private readonly Audit $audit,
    ) {}

    /**
     * What the order would be right now (no locks, nothing saved).
     *
     * @return array<string, mixed>
     */
    public function preview(User $user, ?int $addressId, ?string $couponCode): array
    {
        $address = $this->address($user, $addressId, required: false);
        $items = $this->cartItems($user);
        $available = CatalogQuery::visibleOffers()->whereIn('seller_offers.id', $items->pluck('seller_offer_id'))
            ->withAvailable()->get()->mapWithKeys(fn (SellerOffer $o) => [$o->id => $o->availableQuantity()]);

        return $this->quote($user, $items, $address, $couponCode, fn (int $offerId) => $available[$offerId] ?? 0, lock: false);
    }

    /**
     * @param  array{address_id: int, payment_method: string, coupon_code?: ?string, notes?: ?string, expected_total_minor?: ?int}  $data
     * @return array{0: Order, 1: bool} the order and whether it was created now
     */
    public function place(User $user, array $data, string $idempotencyKey): array
    {
        if ($existing = Order::where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->first()) {
            return [$existing, false];
        }
        $provider = $this->payments->get($data['payment_method']);

        try {
            $order = DB::transaction(fn () => $this->placeLocked($user, $data, $idempotencyKey, $provider));
        } catch (UniqueConstraintViolationException $e) {
            // The same key raced in from a double tap: the other request won.
            $existing = Order::where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return [$existing, false];
            }
            throw $e;
        }

        return [$order, true];
    }

    private function placeLocked(User $user, array $data, string $key, PaymentProvider $provider): Order
    {
        // One checkout per customer at a time.
        Cart::where('user_id', $user->id)->lockForUpdate()->first();
        $address = $this->address($user, $data['address_id'], required: true);
        $items = $this->cartItems($user);
        if ($items->isEmpty()) {
            throw new DomainException('cart_empty', 'السلة فارغة.', 422);
        }

        // Lock every stock row involved, in id order, then decide.
        $stock = $this->reservations->lock($items->pluck('seller_offer_id')->all());
        $quote = $this->quote($user, $items, $address, $data['coupon_code'] ?? null,
            fn (int $offerId) => ReservationService::available($stock->get($offerId, collect())), lock: true);

        if ($quote['problems'] !== []) {
            throw new DomainException('cart_changed', 'تغيّرت السلة: بعض المنتجات لم تعد متوفرة بالكمية المطلوبة.', 409, ['problems' => $quote['problems']]);
        }
        if (isset($data['expected_total_minor']) && (int) $data['expected_total_minor'] !== $quote['totals']['total_minor']) {
            throw new DomainException('totals_changed', 'تغيّر المجموع منذ عرضه. راجع الطلب وأكّد من جديد.', 409, ['total_minor' => $quote['totals']['total_minor']]);
        }

        $order = Order::create([
            'number' => $this->number(),
            'user_id' => $user->id,
            'status' => OrderStatus::Placed,
            'address' => $address->snapshot(),
            'delivery_method' => 'standard',
            'payment_method' => $provider->method(),
            'payment_status' => 'pending',
            'currency' => config('market.currency'),
            'subtotal_minor' => $quote['totals']['subtotal_minor'],
            'discount_minor' => $quote['totals']['discount_minor'],
            'shipping_minor' => $quote['totals']['shipping_minor'],
            'total_minor' => $quote['totals']['total_minor'],
            'coupon_id' => $quote['coupon']?->id,
            'coupon_code' => $quote['coupon']?->code,
            'notes' => $data['notes'] ?? null,
            'idempotency_key' => $key,
            'placed_at' => now(),
        ]);

        foreach ($quote['groups'] as $i => $group) {
            $store = $group['store'];
            $commissionBp = $store->seller->commissionRateBp();
            $commission = (int) round($group['subtotal_minor'] * $commissionBp / 10000);
            $sellerOrder = $order->sellerOrders()->create([
                'store_id' => $store->id,
                'seller_id' => $store->seller_id,
                'number' => $order->number.'-'.($i + 1),
                'status' => SellerOrderStatus::Pending,
                'subtotal_minor' => $group['subtotal_minor'],
                'discount_minor' => $group['discount_minor'],
                'shipping_minor' => $group['shipping_minor'],
                'total_minor' => $group['total_minor'],
                'commission_bp' => $commissionBp,
                'commission_minor' => $commission,
                // The marketplace pays for coupons; the seller gets the full price.
                'seller_payable_minor' => $group['subtotal_minor'] - $commission + $group['shipping_minor'],
                'estimated_delivery_date' => now()->addDays($group['delivery_days'])->toDateString(),
            ]);

            foreach ($group['lines'] as $line) {
                /** @var SellerOffer $offer */
                $offer = $line['offer'];
                $variant = $offer->variant;
                $item = $sellerOrder->items()->create([
                    'seller_offer_id' => $offer->id,
                    'product_id' => $variant->product_id,
                    'product_variant_id' => $variant->id,
                    'name_ar' => $variant->product->name_ar,
                    'variant_title' => $variant->title_ar,
                    'sku' => $variant->sku,
                    'image_path' => $variant->product->images->first()?->path,
                    'unit_price_minor' => $offer->price_minor,
                    'quantity' => $line['quantity'],
                    'warranty_months' => $offer->warranty_months,
                ]);
                $this->reservations->reserve($item, $stock->get($offer->id), $line['quantity']);
            }

            OrderStatusHistory::create([
                'order_id' => $order->id,
                'seller_order_id' => $sellerOrder->id,
                'from_status' => null,
                'to_status' => SellerOrderStatus::Pending->value,
                'actor_id' => $user->id,
                'actor_type' => 'customer',
            ]);
        }

        if ($quote['coupon']) {
            $quote['coupon']->increment('used_count');
            DB::table('coupon_redemptions')->insert([
                'coupon_id' => $quote['coupon']->id,
                'user_id' => $user->id,
                'order_id' => $order->id,
                'discount_minor' => $quote['totals']['discount_minor'],
                'created_at' => now(),
            ]);
        }

        // Inside the transaction: a provider that fails rolls everything back.
        $provider->start($order);

        CartItem::whereIn('id', $items->pluck('id'))->delete();
        $this->audit->record('order.placed', $order, [
            'total_minor' => $order->total_minor,
            'stores' => count($quote['groups']),
            'payment_method' => $provider->method(),
        ], $user);

        return $order;
    }

    /**
     * Prices, delivery and discount per store.
     *
     * @param  Collection<int, CartItem>  $items
     * @param  callable(int): int  $availableFor  units available for an offer
     * @return array<string, mixed>
     */
    private function quote(User $user, Collection $items, ?UserAddress $address, ?string $couponCode, callable $availableFor, bool $lock): array
    {
        $offers = SellerOffer::with(['store.seller', 'variant.product.images'])
            ->whereIn('id', $items->pluck('seller_offer_id'))->get()->keyBy('id');
        $visible = CatalogQuery::visibleOffers()->whereIn('seller_offers.id', $items->pluck('seller_offer_id'))->pluck('seller_offers.id')->flip();

        $problems = [];
        $byStore = [];
        foreach ($items as $item) {
            $offer = $offers->get($item->seller_offer_id);
            $available = $availableFor($item->seller_offer_id);
            $problem = match (true) {
                ! $offer || ! isset($visible[$offer->id]) || $offer->variant->product->status !== ProductStatus::Active => 'unavailable',
                $available <= 0 => 'out_of_stock',
                $available < $item->quantity => 'not_enough_stock',
                default => null,
            };
            if ($problem) {
                $problems[] = ['cart_item_id' => $item->id, 'offer_id' => $item->seller_offer_id, 'problem' => $problem, 'available' => max(0, $available)];

                continue;
            }
            $byStore[$offer->store_id][] = ['offer' => $offer, 'quantity' => $item->quantity, 'cart_item_id' => $item->id];
        }

        $groups = [];
        foreach ($byStore as $lines) {
            $store = $lines[0]['offer']->store;
            $subtotal = array_sum(array_map(fn ($l) => $l['offer']->price_minor * $l['quantity'], $lines));
            $handling = max(array_map(fn ($l) => $l['offer']->handling_days, $lines));
            $delivery = $address ? $this->delivery->forStore($store, $address->city, $subtotal, $handling) : ['shipping_minor' => 0, 'days' => $handling, 'same_city' => true];
            $groups[] = [
                'store' => $store,
                'lines' => $lines,
                'subtotal_minor' => $subtotal,
                'shipping_minor' => $delivery['shipping_minor'],
                'delivery_days' => $delivery['days'],
                'discount_minor' => 0,
            ];
        }

        $subtotal = array_sum(array_column($groups, 'subtotal_minor'));
        [$coupon, $discount, $couponError] = [null, 0, null];
        if ($couponCode !== null && $couponCode !== '' && $groups !== []) {
            try {
                [$coupon, $discount] = $this->coupons->apply($couponCode, $user, $subtotal, $lock);
            } catch (DomainException $e) {
                if ($lock) {
                    throw $e;
                }
                $couponError = $e->getMessage();
            }
        }

        // Share the discount across stores by subtotal; the last takes the rounding.
        $left = $discount;
        foreach ($groups as $i => &$group) {
            $share = $i === array_key_last($groups) ? $left : intdiv($discount * $group['subtotal_minor'], max(1, $subtotal));
            $group['discount_minor'] = $share;
            $group['total_minor'] = $group['subtotal_minor'] - $share + $group['shipping_minor'];
            $left -= $share;
        }
        unset($group);

        $shipping = array_sum(array_column($groups, 'shipping_minor'));

        return [
            'groups' => $groups,
            'problems' => $problems,
            'coupon' => $coupon,
            'coupon_error' => $couponError,
            'address' => $address,
            'totals' => [
                'subtotal_minor' => $subtotal,
                'discount_minor' => $discount,
                'shipping_minor' => $shipping,
                'total_minor' => $subtotal - $discount + $shipping,
                'currency' => config('market.currency'),
            ],
        ];
    }

    /** @return Collection<int, CartItem> */
    private function cartItems(User $user): Collection
    {
        $cart = Cart::where('user_id', $user->id)->first();

        return $cart ? $cart->items()->get() : collect();
    }

    private function address(User $user, ?int $id, bool $required): ?UserAddress
    {
        if ($id === null) {
            if ($required) {
                throw new DomainException('address_required', 'اختر عنوان التوصيل.', 422);
            }

            return UserAddress::where('user_id', $user->id)->where('is_default', true)->first();
        }
        $address = UserAddress::where('user_id', $user->id)->find($id);
        if (! $address) {
            throw (new ModelNotFoundException)->setModel(UserAddress::class, [$id]);
        }

        return $address;
    }

    /** TM-261116-7K3QX9: date, then 6 characters that can't be confused (no 0/O, 1/I). */
    private function number(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        do {
            $suffix = '';
            for ($i = 0; $i < 6; $i++) {
                $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $number = 'TM-'.now()->format('ymd').'-'.$suffix;
        } while (Order::where('number', $number)->exists());

        return $number;
    }
}
