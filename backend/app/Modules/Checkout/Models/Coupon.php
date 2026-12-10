<?php

namespace App\Modules\Checkout\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;

/** A discount code, paid for by the marketplace (sellers are paid in full). */
class Coupon extends Model
{
    protected $fillable = [
        'code', 'description_ar', 'type', 'value', 'max_discount_minor', 'min_subtotal_minor',
        'starts_at', 'ends_at', 'usage_limit', 'per_user_limit', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'integer',
            'max_discount_minor' => 'integer',
            'min_subtotal_minor' => 'integer',
            'usage_limit' => 'integer',
            'per_user_limit' => 'integer',
            'used_count' => 'integer',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    protected function code(): Attribute
    {
        return Attribute::make(set: fn (string $v) => mb_strtoupper(trim($v)));
    }

    /** The discount on [$subtotal], before checking limits. */
    public function discountFor(int $subtotal): int
    {
        $discount = $this->type === 'percent' ? intdiv($subtotal * $this->value, 100) : $this->value;
        if ($this->max_discount_minor !== null) {
            $discount = min($discount, $this->max_discount_minor);
        }

        return max(0, min($discount, $subtotal));
    }
}
