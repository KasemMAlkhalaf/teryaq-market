<?php

namespace App\Modules\Cart\Services;

use App\Modules\Cart\Models\Cart;
use App\Modules\Cart\Models\CartItem;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Catalog\Services\CatalogQuery;
use App\Modules\Identity\Models\User;
use App\Shared\Exceptions\DomainException;
use App\Shared\Support\ImageUpload;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The cart holds offers, so one cart spans many sellers. Nothing is reserved
 * here: stock is only reserved at checkout (Phase 5). The cart is re-priced
 * every time it is read, and says what changed since items were added.
 */
class CartService
{
    public const MAX_LINE_QUANTITY = 50;

    public const MAX_LINES = 100;

    public function cartFor(User $user): Cart
    {
        return Cart::firstOrCreate(['user_id' => $user->id]);
    }

    public function add(User $user, int $offerId, int $quantity): CartItem
    {
        $offer = $this->buyable($offerId);

        return DB::transaction(function () use ($user, $offer, $quantity) {
            $cart = Cart::whereKey($this->cartFor($user)->id)->lockForUpdate()->first();
            $item = $cart->items()->where('seller_offer_id', $offer->id)->first();
            $total = ($item?->quantity ?? 0) + $quantity;

            if (! $item && $cart->items()->count() >= self::MAX_LINES) {
                throw new DomainException('cart_full', 'السلة ممتلئة.', 422);
            }
            $this->assertQuantity($offer, $total);

            $item ??= new CartItem(['seller_offer_id' => $offer->id]);
            $item->fill(['quantity' => $total, 'added_price_minor' => $item->added_price_minor ?? $offer->price_minor]);
            $cart->items()->save($item);
            $cart->touch();

            return $item;
        });
    }

    public function setQuantity(User $user, CartItem $item, int $quantity): CartItem
    {
        $this->assertOwn($user, $item);
        $offer = $this->buyable($item->seller_offer_id);
        $this->assertQuantity($offer, $quantity);
        // Accepting the new quantity also accepts today's price.
        $item->forceFill(['quantity' => $quantity, 'added_price_minor' => $offer->price_minor])->save();

        return $item;
    }

    public function remove(User $user, CartItem $item): void
    {
        $this->assertOwn($user, $item);
        $item->delete();
    }

    public function clear(User $user): void
    {
        $this->cartFor($user)->items()->delete();
    }

    /**
     * The cart as the customer sees it: lines grouped by store, each re-priced
     * and checked, and totals over what can actually be bought.
     *
     * @return array<string, mixed>
     */
    public function view(User $user): array
    {
        $cart = $this->cartFor($user);
        $items = $cart->items()->with(['offer.store', 'offer.variant.product.images'])->get();
        $buyable = CatalogQuery::visibleOffers()
            ->whereIn('seller_offers.id', $items->pluck('seller_offer_id'))
            ->withAvailable()
            ->get()
            ->keyBy('id');

        $lines = $items->map(function (CartItem $item) use ($buyable) {
            $offer = $item->offer;
            $live = $buyable->get($item->seller_offer_id);
            $available = $live?->availableQuantity() ?? 0;
            $product = $offer?->variant?->product;
            $state = match (true) {
                $live === null || $product?->status->value !== 'active' => 'unavailable',
                $available <= 0 => 'out_of_stock',
                $item->quantity > $available => 'not_enough_stock',
                default => 'ok',
            };

            return [
                'id' => $item->id,
                'offer_id' => $item->seller_offer_id,
                'store_id' => $offer?->store_id,
                'quantity' => $item->quantity,
                'unit_price_minor' => $offer?->price_minor,
                'compare_at_price_minor' => $offer?->compare_at_price_minor,
                'line_total_minor' => $state === 'ok' ? $offer->price_minor * $item->quantity : 0,
                'price_changed_from_minor' => $offer && $offer->price_minor !== $item->added_price_minor ? $item->added_price_minor : null,
                'state' => $state,
                'available_quantity' => $state === 'not_enough_stock' ? $available : null,
                'product' => $product ? [
                    'id' => $product->id,
                    'slug' => $product->slug,
                    'name_ar' => $product->name_ar,
                    'image_url' => ImageUpload::url($product->images->first()?->path),
                ] : null,
                'variant' => $offer?->variant ? ['id' => $offer->variant->id, 'title_ar' => $offer->variant->title_ar, 'options' => (object) ($offer->variant->options ?? [])] : null,
                'condition_label' => $offer?->condition->label(),
                'warranty_months' => $offer?->warranty_months,
            ];
        });

        $groups = $lines->groupBy('store_id')->map(function ($storeLines, $storeId) use ($items) {
            $store = $items->firstWhere('offer.store_id', $storeId)?->offer?->store;

            return [
                'store' => $store ? ['id' => $store->id, 'slug' => $store->slug, 'name' => $store->name, 'city' => $store->city, 'return_policy' => $store->return_policy] : null,
                'items' => $storeLines->values(),
                'subtotal_minor' => $storeLines->sum('line_total_minor'),
            ];
        })->values();

        $ok = $lines->where('state', 'ok');
        $savings = $ok->sum(fn ($l) => $l['compare_at_price_minor'] ? ($l['compare_at_price_minor'] - $l['unit_price_minor']) * $l['quantity'] : 0);

        return [
            'groups' => $groups,
            'totals' => [
                'items_count' => (int) $ok->sum('quantity'),
                'lines_count' => $lines->count(),
                'subtotal_minor' => (int) $ok->sum('line_total_minor'),
                'savings_minor' => (int) $savings,
                // Delivery is priced at checkout (Phase 5) per seller and zone.
                'shipping_minor' => null,
                'currency' => config('market.currency'),
            ],
            'has_problems' => $lines->contains(fn ($l) => $l['state'] !== 'ok' || $l['price_changed_from_minor'] !== null),
            'can_checkout' => $ok->isNotEmpty() && $lines->every(fn ($l) => $l['state'] === 'ok'),
        ];
    }

    private function buyable(int $offerId): SellerOffer
    {
        $offer = CatalogQuery::visibleOffers()
            ->whereKey($offerId)
            ->whereHas('variant.product', fn ($q) => $q->active())
            ->withAvailable()
            ->first();
        if (! $offer) {
            throw new DomainException('offer_unavailable', 'هذا العرض غير متاح حالياً.', 422);
        }

        return $offer;
    }

    private function assertQuantity(SellerOffer $offer, int $quantity): void
    {
        $available = $offer->availableQuantity();
        if ($available <= 0) {
            throw new DomainException('out_of_stock', 'نفدت الكمية من هذا المتجر.', 422);
        }
        $max = min(self::MAX_LINE_QUANTITY, $available);
        if ($quantity > $max) {
            throw new DomainException('quantity_unavailable', "المتوفر حالياً {$max} فقط.", 422, ['available' => $max]);
        }
    }

    private function assertOwn(User $user, CartItem $item): void
    {
        if ($item->cart->user_id !== $user->id) {
            throw (new ModelNotFoundException)->setModel(CartItem::class, [$item->id]);
        }
    }
}
