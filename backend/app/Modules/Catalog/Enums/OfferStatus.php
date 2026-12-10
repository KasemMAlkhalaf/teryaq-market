<?php

namespace App\Modules\Catalog\Enums;

enum OfferStatus: string
{
    case Active = 'active';
    case Paused = 'paused';
    /** Blocked by an administrator; the seller can't reactivate it. */
    case Blocked = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'معروض',
            self::Paused => 'متوقف مؤقتاً',
            self::Blocked => 'محظور من الإدارة',
        };
    }
}
