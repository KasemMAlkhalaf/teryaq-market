<?php

namespace App\Modules\Sellers\Enums;

enum SellerStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Suspended = 'suspended';

    /** Allowed moves; anything else is refused by the service layer. */
    public function canBecome(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Pending => [self::Approved, self::Rejected],
            self::Rejected => [self::Pending], // re-applies with fixes
            self::Approved => [self::Suspended],
            self::Suspended => [self::Approved],
        }, true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'قيد المراجعة',
            self::Approved => 'مقبول',
            self::Rejected => 'مرفوض',
            self::Suspended => 'موقوف',
        };
    }
}
