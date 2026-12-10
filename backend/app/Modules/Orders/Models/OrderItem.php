<?php

namespace App\Modules\Orders\Models;

use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Inventory\Models\InventoryReservation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A bought line, with the name and price as they were at checkout. */
class OrderItem extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'unit_price_minor' => 'integer',
            'quantity' => 'integer',
            'cancelled_quantity' => 'integer',
            'warranty_months' => 'integer',
        ];
    }

    public function sellerOrder(): BelongsTo
    {
        return $this->belongsTo(SellerOrder::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(SellerOffer::class, 'seller_offer_id')->withTrashed();
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(InventoryReservation::class);
    }

    public function activeQuantity(): int
    {
        return $this->quantity - $this->cancelled_quantity;
    }
}
