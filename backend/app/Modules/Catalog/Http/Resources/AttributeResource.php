<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\ProductAttribute;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ProductAttribute */
class AttributeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'code' => $this->code,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'type' => $this->type->value,
            'unit' => $this->unit,
            'options' => $this->options,
            'is_filterable' => $this->is_filterable,
            'is_comparable' => $this->is_comparable,
            'is_required' => $this->is_required,
            'better' => $this->better,
            'sort_order' => $this->sort_order,
        ];
    }
}
