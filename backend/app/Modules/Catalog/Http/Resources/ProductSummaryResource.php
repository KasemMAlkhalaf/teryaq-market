<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\Product;
use App\Shared\Support\ImageUpload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product card in a list: name, first image, brand, and the lowest price
 * among offers customers can buy now (columns added by the list query).
 *
 * @mixin Product
 */
class ProductSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $min = $this->min_price_minor ?? null;
        $was = $this->min_price_compare_minor ?? null;

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'image_url' => ImageUpload::url($this->relationLoaded('images') ? $this->images->first()?->path : null),
            'brand' => $this->whenLoaded('brand', fn () => $this->brand ? ['slug' => $this->brand->slug, 'name_ar' => $this->brand->name_ar, 'name_en' => $this->brand->name_en] : null),
            'category_id' => $this->category_id,
            'min_price_minor' => $min !== null ? (int) $min : null,
            'compare_at_price_minor' => $was !== null && $min !== null && (int) $was > (int) $min ? (int) $was : null,
            'currency' => config('market.currency'),
            'offers_count' => (int) ($this->offers_count ?? 0),
            'in_stock' => $min !== null,
            'variants_count' => $this->whenCounted('variants'),
            'rejection_reason' => $this->when($this->status->value === 'rejected', $this->rejection_reason),
        ];
    }
}
