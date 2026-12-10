<?php

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Enums\AttributeType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A specification defined for a category (RAM for phones, material for
 * shirts). A product gets the attributes of its category and of every
 * category above it, plus the global ones (category_id null).
 */
class ProductAttribute extends Model
{
    public const TYPES = ['text', 'number', 'boolean', 'option'];

    protected $fillable = [
        'category_id', 'code', 'name_ar', 'name_en', 'type', 'unit', 'options',
        'is_filterable', 'is_comparable', 'is_required', 'better', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'type' => AttributeType::class,
            'options' => 'array',
            'is_filterable' => 'boolean',
            'is_comparable' => 'boolean',
            'is_required' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function values(): HasMany
    {
        return $this->hasMany(ProductAttributeValue::class);
    }

    /**
     * The attributes that apply to products in [$category]: its own, its
     * ancestors', and the global ones.
     *
     * @param  Builder<ProductAttribute>  $query
     */
    public function scopeForCategory(Builder $query, Category $category): void
    {
        $ids = array_map('intval', array_filter(explode('/', $category->path)));
        $query->where(fn ($q) => $q->whereNull('category_id')->orWhereIn('category_id', $ids ?: [$category->id]))
            ->orderBy('sort_order')->orderBy('id');
    }
}
