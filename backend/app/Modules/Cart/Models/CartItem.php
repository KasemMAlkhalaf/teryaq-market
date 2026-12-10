<?php

namespace App\Modules\Cart\Models;

use App\Modules\Catalog\Models\SellerOffer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line: a store's offer and how many. added_price_minor is the price when
 * it was added, so the cart can say "the price changed".
 */
class CartItem extends Model
{
    protected $fillable = ['seller_offer_id', 'quantity', 'added_price_minor'];

    protected function casts(): array
    {
        return ['quantity' => 'integer', 'added_price_minor' => 'integer'];
    }

    public function cart(): BelongsTo
    {
        return $this->belongsTo(Cart::class);
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(SellerOffer::class, 'seller_offer_id')->withTrashed();
    }
}
