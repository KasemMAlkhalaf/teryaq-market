<?php

namespace App\Modules\Sellers\Enums;

/**
 * A person's role inside one store.
 *
 * - owner: everything, including finance and managers. Exactly one, the
 *   seller's account; never added, changed or removed through the staff API.
 * - manager: runs the store day to day, and manages staff (not managers).
 * - staff: sees the store, plus the abilities granted to them one by one.
 */
enum StoreRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Staff = 'staff';

    /** @param list<string> $granted extra abilities stored on the membership (staff only) */
    public function can(StoreAbility $ability, array $granted = []): bool
    {
        return match ($this) {
            self::Owner => true,
            self::Manager => $ability !== StoreAbility::ViewFinance,
            self::Staff => $ability === StoreAbility::ViewStore
                || (in_array($ability, StoreAbility::grantable(), true) && in_array($ability->value, $granted, true)),
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'المالك',
            self::Manager => 'مدير',
            self::Staff => 'موظف',
        };
    }
}
