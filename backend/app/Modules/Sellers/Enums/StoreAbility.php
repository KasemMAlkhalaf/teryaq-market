<?php

namespace App\Modules\Sellers\Enums;

/** What someone may do inside a store. Checked on the server by StoreAccess. */
enum StoreAbility: string
{
    case ViewStore = 'store.view';
    case EditStore = 'store.edit';
    case ManageStaff = 'staff.manage';
    case ManageProducts = 'products.manage';
    case ManageInventory = 'inventory.manage';
    case ProcessOrders = 'orders.process';
    case ViewReports = 'reports.view';
    case ViewFinance = 'finance.view';

    /** Abilities an owner or manager can hand to a staff member. @return list<self> */
    public static function grantable(): array
    {
        return [self::ManageProducts, self::ManageInventory, self::ProcessOrders, self::ViewReports];
    }

    public function label(): string
    {
        return match ($this) {
            self::ViewStore => 'عرض المتجر',
            self::EditStore => 'تعديل بيانات المتجر',
            self::ManageStaff => 'إدارة الموظفين',
            self::ManageProducts => 'إدارة المنتجات',
            self::ManageInventory => 'إدارة المخزون',
            self::ProcessOrders => 'تجهيز الطلبات',
            self::ViewReports => 'عرض التقارير',
            self::ViewFinance => 'الأمور المالية والتسويات',
        };
    }
}
