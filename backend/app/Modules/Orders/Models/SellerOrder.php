<?php

namespace App\Modules\Orders\Models;

use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One store's part of an order: what it prepares, ships, and is paid for. */
class SellerOrder extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => SellerOrderStatus::class,
            'subtotal_minor' => 'integer',
            'discount_minor' => 'integer',
            'shipping_minor' => 'integer',
            'total_minor' => 'integer',
            'commission_bp' => 'integer',
            'commission_minor' => 'integer',
            'seller_payable_minor' => 'integer',
            'estimated_delivery_date' => 'date',
            'confirmed_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    /**
     * Recomputes money after items were (partly) cancelled. The coupon
     * share shrinks with the subtotal, never above it.
     */
    public function recalculate(): void
    {
        $subtotal = (int) $this->items()->get()->sum(fn (OrderItem $i) => $i->unit_price_minor * ($i->quantity - $i->cancelled_quantity));
        $discount = $this->subtotal_minor > 0 ? (int) floor($this->discount_minor * $subtotal / $this->subtotal_minor) : 0;
        $shipping = $subtotal > 0 ? $this->shipping_minor : 0;
        $commission = (int) round($subtotal * $this->commission_bp / 10000);

        $this->forceFill([
            'subtotal_minor' => $subtotal,
            'discount_minor' => min($discount, $subtotal),
            'shipping_minor' => $shipping,
            'total_minor' => $subtotal - min($discount, $subtotal) + $shipping,
            'commission_minor' => $commission,
            'seller_payable_minor' => $subtotal - $commission + $shipping,
        ])->save();
    }
}
