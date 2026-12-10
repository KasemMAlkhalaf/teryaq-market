<?php

namespace App\Modules\Checkout\Services;

use App\Modules\Checkout\Models\Coupon;
use App\Modules\Identity\Models\User;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

class CouponService
{
    /**
     * Checks a code for this customer and subtotal. With [$lock] (checkout),
     * the coupon row is locked so usage limits hold under concurrent orders.
     *
     * @return array{0: Coupon, 1: int} the coupon and its discount
     */
    public function apply(string $code, User $user, int $subtotal, bool $lock = false): array
    {
        $query = Coupon::where('code', mb_strtoupper(trim($code)));
        $coupon = $lock ? $query->lockForUpdate()->first() : $query->first();

        $fail = fn (string $why) => throw new DomainException('coupon_invalid', $why, 422, ['coupon_code' => $code]);

        if (! $coupon || ! $coupon->is_active) {
            $fail('كود الخصم غير صحيح.');
        }
        if ($coupon->starts_at && $coupon->starts_at->isFuture()) {
            $fail('كود الخصم لم يبدأ بعد.');
        }
        if ($coupon->ends_at && $coupon->ends_at->isPast()) {
            $fail('انتهت صلاحية كود الخصم.');
        }
        if ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit) {
            $fail('نفدت مرات استخدام كود الخصم.');
        }
        $usedByUser = DB::table('coupon_redemptions')->where('coupon_id', $coupon->id)->where('user_id', $user->id)->count();
        if ($usedByUser >= $coupon->per_user_limit) {
            $fail('استخدمت هذا الكود من قبل.');
        }
        if ($subtotal < $coupon->min_subtotal_minor) {
            $fail('الحد الأدنى للطلب مع هذا الكود '.number_format(intdiv($coupon->min_subtotal_minor, 100)).' ل.س.');
        }

        return [$coupon, $coupon->discountFor($subtotal)];
    }
}
