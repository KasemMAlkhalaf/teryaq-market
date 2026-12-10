<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Catalog\Models\SellerOffer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stock of one offer in one warehouse. Change quantity/reserved only
 * through the Inventory module's services, which lock the row; the
 * database CHECKs (reserved <= quantity, both >= 0) are the last line.
 */
class InventoryItem extends Model
{
    protected $table = 'inventory';

    protected $fillable = ['seller_offer_id', 'warehouse_id', 'quantity', 'low_stock_threshold'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'reserved' => 'integer', 'low_stock_threshold' => 'integer'];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(SellerOffer::class, 'seller_offer_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function available(): int
    {
        return $this->quantity - $this->reserved;
    }

    public function isLow(): bool
    {
        return $this->available() <= $this->low_stock_threshold;
    }
}
