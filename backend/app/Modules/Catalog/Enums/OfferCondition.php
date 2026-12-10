<?php

namespace App\Modules\Catalog\Enums;

enum OfferCondition: string
{
    case New = 'new';
    case Used = 'used';
    case Refurbished = 'refurbished';

    public function label(): string
    {
        return match ($this) {
            self::New => 'جديد',
            self::Used => 'مستعمل',
            self::Refurbished => 'مجدَّد',
        };
    }
}
