<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\SellerOffer;
use App\Shared\Support\ImageUpload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An offer as customers see it. Exact stock is not shown, only whether it
 * can be bought and, when few are left, how many.
 *
 * @mixin SellerOffer
 */
class OfferResource extends JsonResource
{
    public const FEW_LEFT = 5;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $available = $this->availableQuantity();

        return [
            'id' => $this->id,
            'variant_id' => $this->product_variant_id,
            'store' => $this->whenLoaded('store', fn () => [
                'id' => $this->store->id,
                'slug' => $this->store->slug,
                'name' => $this->store->name,
                'city' => $this->store->city,
                'logo_url' => ImageUpload::url($this->store->logo_path),
                'rating_avg' => $this->store->rating_avg,
                'rating_count' => $this->store->rating_count,
                'return_policy' => $this->store->return_policy,
            ]),
            'price_minor' => $this->price_minor,
            'compare_at_price_minor' => $this->compare_at_price_minor,
            'discount_percent' => $this->discountPercent(),
            'currency' => $this->currency,
            'condition' => $this->condition->value,
            'condition_label' => $this->condition->label(),
            'warranty_months' => $this->warranty_months,
            'warranty_note' => $this->warranty_note,
            'handling_days' => $this->handling_days,
            'in_stock' => $available > 0,
            'few_left' => $available > 0 && $available <= self::FEW_LEFT ? $available : null,
        ];
    }
}
