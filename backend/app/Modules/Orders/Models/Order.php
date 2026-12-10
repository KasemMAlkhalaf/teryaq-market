<?php

namespace App\Modules\Orders\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Orders\Enums\OrderStatus;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\OnlinePayments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One checkout: the customer's view. Money is in minor units. */
class Order extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'address' => 'array',
            'subtotal_minor' => 'integer',
            'discount_minor' => 'integer',
            'shipping_minor' => 'integer',
            'total_minor' => 'integer',
            'placed_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'number';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sellerOrders(): HasMany
    {
        return $this->hasMany(SellerOrder::class)->orderBy('id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('id');
    }

    /**
     * Re-derives status, totals and payment state from the seller orders
     * (after a cancellation, partial or not, or a delivery).
     */
    public function refreshFromParts(): void
    {
        $parts = $this->sellerOrders()->get();
        $active = $parts->where('status.value', '!=', 'cancelled');

        $this->forceFill([
            'status' => OrderStatus::from_parts($parts->pluck('status')->all()),
            'subtotal_minor' => (int) $active->sum('subtotal_minor'),
            'discount_minor' => (int) $active->sum('discount_minor'),
            'shipping_minor' => (int) $active->sum('shipping_minor'),
            'total_minor' => (int) $active->sum('total_minor'),
        ]);

        $payment = $this->payments()->latest('id')->first();
        if ($payment && $payment->method !== 'cod') {
            // Online (Teryaq Bank): status comes from the bank's webhooks;
            // whatever is no longer owed after a cancellation is refunded.
            app(OnlinePayments::class)->reconcile($this, $payment, $this->status === OrderStatus::Cancelled);
            $this->payment_status = $payment->status;
            $this->save();

            return;
        }
        if ($payment) {
            $paymentStatus = match (true) {
                $this->status === OrderStatus::Cancelled => 'cancelled',
                // Cash on delivery: paid once every remaining part is delivered.
                in_array($this->status, [OrderStatus::Delivered, OrderStatus::Completed], true) => 'paid',
                default => $payment->status,
            };
            if ($paymentStatus !== $payment->status || $payment->amount_minor !== $this->total_minor) {
                $payment->forceFill([
                    'status' => $paymentStatus,
                    'amount_minor' => $this->total_minor,
                    'paid_at' => $paymentStatus === 'paid' ? ($payment->paid_at ?? now()) : $payment->paid_at,
                ])->save();
            }
            $this->payment_status = $paymentStatus;
        }

        $this->save();
    }
}
