<?php

namespace App\Modules\Orders\Enums;

/** The whole order, derived from its seller orders (never set by hand). */
enum OrderStatus: string
{
    case Placed = 'placed';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /** @param list<SellerOrderStatus> $parts */
    public static function from_parts(array $parts): self
    {
        $active = array_values(array_filter($parts, fn (SellerOrderStatus $s) => $s !== SellerOrderStatus::Cancelled));
        if ($active === []) {
            return self::Cancelled;
        }
        $all = fn (SellerOrderStatus ...$in) => array_all($active, fn ($s) => in_array($s, $in, true));

        return match (true) {
            $all(SellerOrderStatus::Completed) => self::Completed,
            $all(SellerOrderStatus::Delivered, SellerOrderStatus::Completed) => self::Delivered,
            $all(SellerOrderStatus::Shipped, SellerOrderStatus::Delivered, SellerOrderStatus::Completed) => self::Shipped,
            $all(SellerOrderStatus::Pending) => self::Placed,
            default => self::Processing,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Placed => 'تم الطلب',
            self::Processing => 'قيد التنفيذ',
            self::Shipped => 'في الطريق',
            self::Delivered => 'تم التسليم',
            self::Completed => 'مكتمل',
            self::Cancelled => 'ملغى',
        };
    }
}
