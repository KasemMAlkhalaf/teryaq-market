<?php

namespace App\Modules\Orders\Enums;

/**
 * One store's part of an order:
 *
 *   pending ─► confirmed ─► processing ─► shipped ─► delivered ─► completed
 *      │           │            │
 *      └───────────┴────────────┴──► cancelled
 *
 * Who may make each move is decided by {@see self::allows()}.
 */
enum SellerOrderStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function canBecome(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Pending => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Processing, self::Shipped, self::Cancelled],
            self::Processing => [self::Shipped, self::Cancelled],
            self::Shipped => [self::Delivered],
            self::Delivered => [self::Completed],
            self::Completed, self::Cancelled => [],
        }, true);
    }

    /** customer | seller | admin | system */
    public function allows(string $actor, self $next): bool
    {
        if (! $this->canBecome($next)) {
            return false;
        }

        return match ($actor) {
            'admin' => true,
            // The store runs fulfilment (Teryaq Delivery comes later).
            'seller' => $next !== self::Completed,
            // Customers may cancel before the store starts preparing, and
            // confirm they received the parcel.
            'customer' => ($next === self::Cancelled && in_array($this, [self::Pending, self::Confirmed], true))
                || ($this === self::Delivered && $next === self::Completed),
            // Unconfirmed orders expire; delivered orders complete on their own.
            'system' => ($this === self::Pending && $next === self::Cancelled) || ($this === self::Delivered && $next === self::Completed),
            default => false,
        };
    }

    /** Still holding stock and expected to be delivered. */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Delivered, self::Completed, self::Cancelled], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'بانتظار تأكيد المتجر',
            self::Confirmed => 'تم التأكيد',
            self::Processing => 'قيد التجهيز',
            self::Shipped => 'في الطريق إليك',
            self::Delivered => 'تم التسليم',
            self::Completed => 'مكتمل',
            self::Cancelled => 'ملغى',
        };
    }

    /** Position on the customer's tracking timeline (cancelled: -1). */
    public function step(): int
    {
        return match ($this) {
            self::Pending => 0,
            self::Confirmed, self::Processing => 1,
            self::Shipped => 2,
            self::Delivered, self::Completed => 3,
            self::Cancelled => -1,
        };
    }
}
