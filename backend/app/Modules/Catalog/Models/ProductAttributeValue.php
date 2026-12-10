<?php

namespace App\Modules\Catalog\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A product's value for one attribute, in the column that fits its type. */
class ProductAttributeValue extends Model
{
    protected $fillable = ['product_attribute_id', 'value_text', 'value_number', 'value_boolean'];

    protected function casts(): array
    {
        return ['value_number' => 'float', 'value_boolean' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function attribute(): BelongsTo
    {
        return $this->belongsTo(ProductAttribute::class, 'product_attribute_id');
    }

    public function value(): string|float|bool|null
    {
        return $this->value_number ?? $this->value_boolean ?? $this->value_text;
    }
}
