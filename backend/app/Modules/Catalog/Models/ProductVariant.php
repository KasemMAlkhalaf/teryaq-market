<?php

namespace App\Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One buyable form of a product: options like {"color": "أسود", "storage": "128GB"}. */
class ProductVariant extends Model
{
    protected $fillable = ['sku', 'title_ar', 'title_en', 'options', 'barcode', 'weight_grams', 'is_default', 'is_active'];

    protected $attributes = ['options' => '{}'];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'weight_grams' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(SellerOffer::class);
    }
}
