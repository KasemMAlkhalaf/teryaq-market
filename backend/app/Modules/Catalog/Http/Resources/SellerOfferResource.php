<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\SellerOffer;
use App\Shared\Support\ImageUpload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An offer as its store sees it: terms, status and exact stock.
 *
 * @mixin SellerOffer
 */
class SellerOfferResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $stock = $this->relationLoaded('inventory') ? $this->inventory : $this->inventory()->get();
        $quantity = (int) $stock->sum('quantity');
        $reserved = (int) $stock->sum('reserved');
        $threshold = (int) ($stock->first()?->low_stock_threshold ?? 3);
        $variant = $this->relationLoaded('variant') ? $this->variant : null;
        $product = $variant?->relationLoaded('product') ? $variant->product : null;

        return [
            'id' => $this->id,
            'store_id' => $this->store_id,
            'variant_id' => $this->product_variant_id,
            'seller_sku' => $this->seller_sku,
            'price_minor' => $this->price_minor,
            'compare_at_price_minor' => $this->compare_at_price_minor,
            'discount_percent' => $this->discountPercent(),
            'currency' => $this->currency,
            'condition' => $this->condition->value,
            'condition_label' => $this->condition->label(),
            'warranty_months' => $this->warranty_months,
            'warranty_note' => $this->warranty_note,
            'handling_days' => $this->handling_days,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'stock' => [
                'quantity' => $quantity,
                'reserved' => $reserved,
                'available' => $quantity - $reserved,
                'low_stock_threshold' => $threshold,
                'is_low' => $quantity - $reserved <= $threshold,
            ],
            'variant' => $variant ? [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'title_ar' => $variant->title_ar,
                'options' => $variant->options,
                'is_active' => $variant->is_active,
            ] : null,
            'product' => $product ? [
                'id' => $product->id,
                'slug' => $product->slug,
                'name_ar' => $product->name_ar,
                'status' => $product->status->value,
                'status_label' => $product->status->label(),
                'image_url' => ImageUpload::url($product->images->first()?->path),
            ] : null,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
