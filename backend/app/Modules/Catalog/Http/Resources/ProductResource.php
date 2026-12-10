<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductAttributeValue;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\Catalog\Models\ProductVariant;
use App\Shared\Support\ImageUpload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A full product: details, breadcrumb, brand, images, variants (with their
 * offers when loaded), and specs. The same shape for customers, sellers and
 * reviewers; moderation fields are only included with [$withReview].
 *
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    public bool $withReview = false;

    public function withReview(): static
    {
        $this->withReview = true;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $variants = $this->whenLoaded('variants');
        $optionNames = $this->relationLoaded('variants')
            ? $this->variants->flatMap(fn (ProductVariant $v) => array_keys($v->options ?? []))->unique()->values()
            : [];

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'description_ar' => $this->description_ar,
            'description_en' => $this->description_en,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'category' => $this->whenLoaded('category', fn () => [
                'id' => $this->category->id,
                'slug' => $this->category->slug,
                'name_ar' => $this->category->name_ar,
                'name_en' => $this->category->name_en,
                'breadcrumb' => $this->category->lineage()->map(fn ($c) => ['slug' => $c->slug, 'name_ar' => $c->name_ar, 'name_en' => $c->name_en])->values(),
            ]),
            'brand' => $this->whenLoaded('brand', fn () => $this->brand ? [
                'id' => $this->brand->id,
                'slug' => $this->brand->slug,
                'name_ar' => $this->brand->name_ar,
                'name_en' => $this->brand->name_en,
                'logo_url' => ImageUpload::url($this->brand->logo_path),
            ] : null),
            'images' => $this->whenLoaded('images', fn () => $this->images->map(fn (ProductImage $i) => [
                'id' => $i->id,
                'url' => $i->url(),
                'width' => $i->width,
                'height' => $i->height,
                'variant_id' => $i->product_variant_id,
                'alt' => $i->alt_ar ?? $this->name_ar,
            ])->values()),
            'option_names' => $optionNames,
            'variants' => $this->whenLoaded('variants', fn () => $variants->map(fn (ProductVariant $v) => [
                'id' => $v->id,
                'sku' => $v->sku,
                'title_ar' => $v->title_ar,
                'title_en' => $v->title_en,
                'options' => (object) ($v->options ?? []),
                'barcode' => $v->barcode,
                'weight_grams' => $v->weight_grams,
                'is_default' => $v->is_default,
                'is_active' => $v->is_active,
                'offers' => $v->relationLoaded('offers') ? OfferResource::collection($v->offers)->resolve($request) : null,
            ])->values()),
            'specs' => $this->whenLoaded('attributeValues', fn () => $this->attributeValues
                ->filter(fn (ProductAttributeValue $v) => $v->attribute !== null)
                ->sortBy(fn (ProductAttributeValue $v) => [$v->attribute->sort_order, $v->attribute->id])
                ->map(fn (ProductAttributeValue $v) => [
                    'code' => $v->attribute->code,
                    'name_ar' => $v->attribute->name_ar,
                    'name_en' => $v->attribute->name_en,
                    'type' => $v->attribute->type->value,
                    'unit' => $v->attribute->unit,
                    'value' => $v->value(),
                    'is_comparable' => $v->attribute->is_comparable,
                    'better' => $v->attribute->better,
                ])->values()),
            'published_at' => $this->published_at?->toIso8601String(),
            $this->mergeWhen($this->withReview, fn () => [
                'rejection_reason' => $this->rejection_reason,
                'submitted_at' => $this->submitted_at?->toIso8601String(),
                'reviewed_at' => $this->reviewed_at?->toIso8601String(),
                'created_by_seller_id' => $this->created_by_seller_id,
                'seller' => $this->whenLoaded('createdBySeller', fn () => $this->createdBySeller ? [
                    'id' => $this->createdBySeller->id,
                    'legal_name' => $this->createdBySeller->legal_name,
                ] : null),
                'created_at' => $this->created_at?->toIso8601String(),
                'updated_at' => $this->updated_at?->toIso8601String(),
            ]),
        ];
    }
}
