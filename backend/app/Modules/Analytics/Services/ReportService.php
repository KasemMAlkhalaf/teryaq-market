<?php

namespace App\Modules\Analytics\Services;

use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Orders\Models\SellerOrder;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\Store;
use App\Shared\Support\ImageUpload;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Numbers for the dashboards, computed from seller orders (the unit stores
 * are paid by). Definitions, so every screen agrees:
 *
 * - orders: seller orders placed in the period (any status).
 * - gross sales (GMV): subtotals of non-cancelled seller orders.
 * - revenue (a store's "sales"): subtotals of delivered and completed ones.
 * - discounts: coupon amounts on non-cancelled ones (paid by the marketplace).
 * - marketplace revenue: commission on delivered/completed minus their discounts.
 * - seller payables: what delivered/completed seller orders owe their stores.
 *
 * Refunds are 0 until returns exist (Phase 7). Days are counted in Damascus time.
 */
class ReportService
{
    public const PERIODS = ['7d' => 7, '30d' => 30, '90d' => 90];

    private const TZ = 'Asia/Damascus';

    private const DONE = ['delivered', 'completed'];

    /** @return array<string, mixed> */
    public function store(Store $store, string $period, bool $withFinance): array
    {
        [$from, $days] = $this->range($period);
        $base = fn () => SellerOrder::where('store_id', $store->id)->where('created_at', '>=', $from);

        $totals = $this->totals($base());
        $lowStock = DB::table('inventory')
            ->join('seller_offers', 'seller_offers.id', '=', 'inventory.seller_offer_id')
            ->join('product_variants', 'product_variants.id', '=', 'seller_offers.product_variant_id')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('seller_offers.store_id', $store->id)
            ->whereNull('seller_offers.deleted_at')
            ->where('seller_offers.status', 'active')
            ->whereRaw('inventory.quantity - inventory.reserved <= inventory.low_stock_threshold')
            ->orderByRaw('inventory.quantity - inventory.reserved')
            ->limit(10)
            ->get(['seller_offers.id as offer_id', 'products.name_ar', 'product_variants.title_ar as variant', DB::raw('inventory.quantity - inventory.reserved as available'), 'inventory.low_stock_threshold as threshold']);

        return [
            'period' => $period,
            'from' => $from->toDateString(),
            'orders' => $totals['orders'],
            'by_status' => $totals['by_status'],
            'pending' => (int) ($totals['by_status']['pending'] ?? 0),
            'gross_sales_minor' => $totals['gross'],
            'revenue_minor' => $totals['revenue'],
            'average_order_minor' => $totals['orders_active'] > 0 ? intdiv($totals['gross'], $totals['orders_active']) : 0,
            'cancellation_rate' => $totals['orders'] > 0 ? round(($totals['by_status']['cancelled'] ?? 0) / $totals['orders'], 3) : 0.0,
            'finance' => $withFinance ? [
                'commission_minor' => $totals['commission'],
                'payable_minor' => $totals['payable'],
            ] : null,
            'series' => $this->series($base(), $from, $days),
            'best_sellers' => $this->bestSellers(fn ($q) => $q->where('seller_orders.store_id', $store->id), $from),
            'low_stock' => $lowStock,
        ];
    }

    /** @return array<string, mixed> */
    public function marketplace(string $period): array
    {
        [$from, $days] = $this->range($period);
        $base = fn () => SellerOrder::where('created_at', '>=', $from);
        $totals = $this->totals($base());

        $topStores = SellerOrder::query()
            ->where('created_at', '>=', $from)
            ->where('status', '!=', 'cancelled')
            ->selectRaw('store_id, count(*) as orders, sum(subtotal_minor) as gross')
            ->groupBy('store_id')
            ->orderByDesc('gross')
            ->limit(5)
            ->get()
            ->map(fn ($row) => ['store_id' => $row->store_id, 'name' => Store::withTrashed()->find($row->store_id)?->name, 'orders' => (int) $row->orders, 'gross_minor' => (int) $row->gross]);

        return [
            'period' => $period,
            'from' => $from->toDateString(),
            'orders' => $totals['orders'],
            'by_status' => $totals['by_status'],
            'gmv_minor' => $totals['gross'],
            'delivered_sales_minor' => $totals['revenue'],
            'discounts_minor' => $totals['discounts'],
            'shipping_minor' => $totals['shipping'],
            'refunds_minor' => 0,
            'commission_minor' => $totals['commission'],
            'marketplace_revenue_minor' => $totals['commission'] - $totals['done_discounts'],
            'seller_payables_minor' => $totals['payable'],
            'new_customers' => User::whereHas('roles', fn ($q) => $q->where('name', RoleName::Customer->value))->where('created_at', '>=', $from)->count(),
            'series' => $this->series($base(), $from, $days),
            'top_stores' => $topStores,
            'best_sellers' => $this->bestSellers(fn ($q) => $q, $from),
        ];
    }

    /** What staff should look at now (badges on the admin home page). */
    public function queues(): array
    {
        return [
            'pending_sellers' => Seller::where('status', SellerStatus::Pending)->count(),
            'pending_products' => Product::where('status', ProductStatus::PendingReview)->count(),
            'open_orders' => SellerOrder::whereIn('status', ['pending', 'confirmed', 'processing'])->count(),
            'late_orders' => SellerOrder::where('status', SellerOrderStatus::Pending)->where('created_at', '<', now()->subHours(24))->count(),
            'stores' => Store::visible()->count(),
            'customers' => User::whereHas('roles', fn ($q) => $q->where('name', RoleName::Customer->value))->count(),
        ];
    }

    /** @return array{0: CarbonImmutable, 1: int} */
    private function range(string $period): array
    {
        $days = self::PERIODS[$period] ?? 30;

        return [CarbonImmutable::now(self::TZ)->startOfDay()->subDays($days - 1)->utc(), $days];
    }

    /** @return array<string, mixed> */
    private function totals(Builder $query): array
    {
        $rows = (clone $query)->selectRaw('status, count(*) as n, sum(subtotal_minor) as subtotal, sum(discount_minor) as discount, sum(shipping_minor) as shipping, sum(commission_minor) as commission, sum(seller_payable_minor) as payable')
            ->groupBy('status')->get()->keyBy(fn ($r) => $r->status instanceof SellerOrderStatus ? $r->status->value : $r->status);
        $sum = fn (string $col, array $statuses) => (int) $rows->filter(fn ($r, $s) => in_array($s, $statuses, true))->sum($col);
        $active = array_values(array_diff(array_map(fn ($c) => $c->value, SellerOrderStatus::cases()), ['cancelled']));

        return [
            'orders' => (int) $rows->sum('n'),
            'orders_active' => $sum('n', $active),
            'by_status' => $rows->map(fn ($r) => (int) $r->n)->all(),
            'gross' => $sum('subtotal', $active),
            'revenue' => $sum('subtotal', self::DONE),
            'discounts' => $sum('discount', $active),
            'done_discounts' => $sum('discount', self::DONE),
            'shipping' => $sum('shipping', $active),
            'commission' => $sum('commission', self::DONE),
            'payable' => $sum('payable', self::DONE),
        ];
    }

    /** One point per day (Damascus calendar): orders and gross sales. */
    private function series(Builder $query, CarbonImmutable $from, int $days): array
    {
        $rows = (clone $query)
            ->selectRaw("to_char(created_at at time zone 'UTC' at time zone '".self::TZ."', 'YYYY-MM-DD') as day, count(*) as orders, sum(case when status <> 'cancelled' then subtotal_minor else 0 end) as gross")
            ->groupBy('day')
            ->pluck('gross', 'day')
            ->map(fn ($g) => (int) $g);
        $counts = (clone $query)
            ->selectRaw("to_char(created_at at time zone 'UTC' at time zone '".self::TZ."', 'YYYY-MM-DD') as day, count(*) as orders")
            ->groupBy('day')
            ->pluck('orders', 'day');

        $start = $from->setTimezone(self::TZ);

        return collect(range(0, $days - 1))->map(function ($i) use ($start, $rows, $counts) {
            $day = $start->addDays($i)->toDateString();

            return ['date' => $day, 'orders' => (int) ($counts[$day] ?? 0), 'gross_minor' => (int) ($rows[$day] ?? 0)];
        })->all();
    }

    /** Top 5 products by units sold (not cancelled) since [$from]. */
    private function bestSellers(callable $scope, CarbonImmutable $from): array
    {
        return $scope(DB::table('order_items')
            ->join('seller_orders', 'seller_orders.id', '=', 'order_items.seller_order_id')
            ->where('seller_orders.created_at', '>=', $from)
            ->where('seller_orders.status', '!=', 'cancelled'))
            ->selectRaw('order_items.product_id, max(order_items.name_ar) as name_ar, max(order_items.image_path) as image_path, sum(order_items.quantity - order_items.cancelled_quantity) as units, sum((order_items.quantity - order_items.cancelled_quantity) * order_items.unit_price_minor) as gross')
            ->groupBy('order_items.product_id')
            ->orderByDesc('units')
            ->limit(5)
            ->get()
            ->map(fn ($r) => ['product_id' => $r->product_id, 'name_ar' => $r->name_ar, 'image_url' => ImageUpload::url($r->image_path), 'units' => (int) $r->units, 'gross_minor' => (int) $r->gross])
            ->all();
    }
}
