<?php

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Enums\OfferCondition;
use App\Modules\Catalog\Enums\OfferStatus;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Sellers\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One store's terms for one variant. Prices are integers in minor units
 * (see config/market.php).
 */
class SellerOffer extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'product_variant_id', 'seller_sku', 'price_minor', 'compare_at_price_minor',
        'currency', 'condition', 'warranty_months', 'warranty_note', 'handling_days',
    ];

    protected function casts(): array
    {
        return [
            'status' => OfferStatus::class,
            'condition' => OfferCondition::class,
            'price_minor' => 'integer',
            'compare_at_price_minor' => 'integer',
            'warranty_months' => 'integer',
            'handling_days' => 'integer',
        ];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function inventory(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('status', OfferStatus::Active);
    }

    /**
     * Adds `available_quantity` (on hand minus reserved, all warehouses).
     *
     * @param  Builder<SellerOffer>  $query
     */
    public function scopeWithAvailable(Builder $query): void
    {
        $query->addSelect([
            'available_quantity' => InventoryItem::query()
                ->selectRaw('coalesce(sum(quantity - reserved), 0)')
                ->whereColumn('inventory.seller_offer_id', 'seller_offers.id'),
        ]);
    }

    /** Units that can still be sold across all warehouses. */
    public function availableQuantity(): int
    {
        if (array_key_exists('available_quantity', $this->attributes)) {
            return (int) $this->attributes['available_quantity'];
        }

        return (int) $this->inventory()->selectRaw('coalesce(sum(quantity - reserved), 0) as available')->value('available');
    }

    /** Discount in whole percent, or null when there's no "was" price. */
    public function discountPercent(): ?int
    {
        if (! $this->compare_at_price_minor || $this->compare_at_price_minor <= $this->price_minor) {
            return null;
        }

        return (int) round(100 * (1 - $this->price_minor / $this->compare_at_price_minor));
    }
}
