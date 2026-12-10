<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Enums\RoleName;

/**
 * The permission catalogue and which role gets what. The seeder syncs the
 * database to this list, so adding a permission is a code change + reseed.
 * super_admin passes every check without being listed.
 */
final class Permissions
{
    public const USERS_VIEW = 'users.view';

    public const USERS_MANAGE = 'users.manage';

    public const SELLERS_REVIEW = 'sellers.review';

    public const STORES_MANAGE = 'stores.manage';

    public const CATALOG_MANAGE = 'catalog.manage';

    public const PRODUCTS_MODERATE = 'products.moderate';

    public const ORDERS_VIEW_ALL = 'orders.view_all';

    public const ORDERS_MANAGE = 'orders.manage';

    public const FINANCE_VIEW = 'finance.view';

    public const SETTINGS_MANAGE = 'settings.manage';

    public const AUDIT_VIEW = 'audit.view';

    public const SUPPORT_HANDLE = 'support.handle';

    public const PROMOTIONS_MANAGE = 'promotions.manage';

    /** Applies to sell; store-level rights come from store_users. */
    public const SELLER_PORTAL = 'seller.portal';

    /** @return array<string, string> name => Arabic label */
    public static function all(): array
    {
        return [
            self::USERS_VIEW => 'عرض المستخدمين',
            self::USERS_MANAGE => 'إدارة المستخدمين وإيقافهم',
            self::SELLERS_REVIEW => 'مراجعة طلبات البائعين وقبولها',
            self::STORES_MANAGE => 'إدارة المتاجر',
            self::CATALOG_MANAGE => 'إدارة الأقسام والعلامات التجارية',
            self::PRODUCTS_MODERATE => 'مراجعة المنتجات والتقييمات',
            self::ORDERS_VIEW_ALL => 'عرض كل الطلبات',
            self::ORDERS_MANAGE => 'التدخل بالطلبات والاسترجاع',
            self::FINANCE_VIEW => 'التقارير المالية والعمولات',
            self::SETTINGS_MANAGE => 'إعدادات المنصة',
            self::AUDIT_VIEW => 'سجل العمليات',
            self::SUPPORT_HANDLE => 'تذاكر الدعم',
            self::PROMOTIONS_MANAGE => 'أكواد الخصم والعروض',
            self::SELLER_PORTAL => 'الدخول للوحة البائع',
        ];
    }

    /** @return array<string, array<int, string>> role => permissions */
    public static function byRole(): array
    {
        return [
            RoleName::Customer->value => [],
            RoleName::Seller->value => [self::SELLER_PORTAL],
            RoleName::Support->value => [self::USERS_VIEW, self::ORDERS_VIEW_ALL, self::SUPPORT_HANDLE],
            RoleName::Admin->value => array_values(array_diff(array_keys(self::all()), [self::SELLER_PORTAL, self::SETTINGS_MANAGE])),
            RoleName::SuperAdmin->value => [],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> role => [ar, en] */
    public static function roleLabels(): array
    {
        return [
            RoleName::Customer->value => ['زبون', 'Customer'],
            RoleName::Seller->value => ['بائع', 'Seller'],
            RoleName::Support->value => ['دعم فني', 'Support'],
            RoleName::Admin->value => ['مدير', 'Administrator'],
            RoleName::SuperAdmin->value => ['مدير عام', 'Super administrator'],
        ];
    }
}
