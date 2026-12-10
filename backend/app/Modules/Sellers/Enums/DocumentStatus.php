<?php

namespace App\Modules\Sellers\Enums;

enum DocumentStatus: string
{
    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'قيد المراجعة',
            self::Accepted => 'مقبولة',
            self::Rejected => 'مرفوضة',
        };
    }
}
