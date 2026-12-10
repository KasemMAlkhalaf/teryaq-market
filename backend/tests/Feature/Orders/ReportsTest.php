<?php

namespace Tests\Feature\Orders;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Orders\Enums\SellerOrderStatus;
use App\Modules\Orders\Models\SellerOrder;
use App\Modules\Orders\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportsTest extends TestCase
{
    use OrderTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeOrderWorld();
    }

    public function test_store_and_marketplace_figures_agree(): void
    {
        $phone = $this->publish('x5', 'هاتف', null, $this->phones, null, ['a' => [20000000, null, 9]]);
        $pan = $this->publish('pan', 'طناجر', null, $this->kitchen, null, ['a' => [10000000, null, 9], 'b' => [12000000, null, 9]]);
        $orders = $this->app->make(OrderService::class);
        $owner = $this->storeA->seller->owner;

        // Order 1: 2 phones from A, delivered.
        $this->fillCart([$this->offerOf($phone, $this->storeA)->id => 2]);
        $this->checkout()->assertCreated();
        $delivered = SellerOrder::latest('id')->first();
        foreach (['confirmed', 'shipped', 'delivered'] as $s) {
            $orders->transition($delivered, SellerOrderStatus::from($s), 'seller', $owner);
        }
        // Order 2: 1 pan from A (pending) + 1 pan from B (cancelled).
        $this->fillCart([$this->offerOf($pan, $this->storeA)->id => 1, $this->offerOf($pan, $this->storeB)->id => 1]);
        $this->checkout()->assertCreated();
        $orders->transition(SellerOrder::where('store_id', $this->storeB->id)->sole(), SellerOrderStatus::Cancelled, 'seller', $this->storeB->seller->owner, 'نفد');

        $report = $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/reports?period=7d", $this->asUser($owner))->assertOk()->json('data');
        $this->assertSame(2, $report['orders']);
        $this->assertSame(1, $report['pending']);
        $this->assertSame(50000000, $report['gross_sales_minor']);
        $this->assertSame(40000000, $report['revenue_minor'], 'only delivered counts as revenue');
        $this->assertSame(3200000, $report['finance']['commission_minor']);
        $this->assertSame(40000000 - 3200000 + 1000000, $report['finance']['payable_minor']);
        $this->assertCount(7, $report['series']);
        $this->assertSame(50000000, array_sum(array_column($report['series'], 'gross_minor')));
        $this->assertSame([2, 1], array_column($report['best_sellers'], 'units'));

        $market = $this->getJson('/api/v1/admin/reports?period=30d', $this->asUser($this->userWithRole(RoleName::Admin)))->assertOk()->json('data');
        $this->assertSame(3, $market['orders']);
        $this->assertSame(1, $market['by_status']['cancelled']);
        $this->assertSame(50000000, $market['gmv_minor']);
        $this->assertSame(3200000, $market['marketplace_revenue_minor']);
        $this->assertSame(1, count(array_filter($market['top_stores'], fn ($s) => $s['store_id'] === $this->storeA->id)));
    }

    public function test_reports_respect_store_roles_and_staff_permissions(): void
    {
        $clerk = $this->userWithRole(RoleName::Seller);
        $this->storeA->members()->attach($clerk->id, ['role' => 'staff', 'permissions' => '["reports.view"]']);
        $manager = $this->userWithRole(RoleName::Seller);
        $this->storeA->members()->attach($manager->id, ['role' => 'manager', 'permissions' => '[]']);

        $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/reports", $this->asUser($clerk))->assertOk()->assertJsonPath('data.finance', null);
        $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/reports", $this->asUser($manager))->assertOk()->assertJsonPath('data.finance', null);
        $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/reports", $this->asUser($this->storeA->seller->owner))->assertOk()->assertJsonPath('data.finance.commission_minor', 0);
        $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/reports", $this->asUser($this->storeB->seller->owner))->assertNotFound();

        $this->getJson('/api/v1/admin/reports', $this->asUser($this->userWithRole(RoleName::Support)))->assertForbidden();
        $this->getJson('/api/v1/admin/queues', $this->asUser($this->userWithRole(RoleName::Support)))->assertOk()->assertJsonStructure(['data' => ['pending_sellers', 'pending_products', 'open_orders']]);
    }
}
