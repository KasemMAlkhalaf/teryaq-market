<?php

namespace App\Modules\Sellers\Enums;

/**
 * inactive <-> active is the seller's own switch (closing the shop for a
 * while). suspended is set and lifted by marketplace staff only.
 */
enum StoreStatus: string
{
    case Inactive = 'inactive';
    case Active = 'active';
    case Suspended = 'suspended';

    /** Moves the seller may make themselves. */
    public function sellerCanBecome(self $next): bool
    {
        return match ($this) {
            self::Inactive => $next === self::Active,
            self::Active => $next === self::Inactive,
            self::Suspended => false,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Inactive => 'غير مفعّل',
            self::Active => 'فعّال',
            self::Suspended => 'موقوف',
        };
    }
}
