<?php

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Models\Brand;
use App\Shared\Support\ImageUpload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Brand */
class BrandResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'logo_url' => ImageUpload::url($this->logo_path),
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
        ];
    }
}
