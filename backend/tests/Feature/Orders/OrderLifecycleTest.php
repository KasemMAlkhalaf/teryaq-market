<?php

namespace Tests\Feature\Orders;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderStatusHistory;
use App\Modules\Orders\Models\SellerOrder;
use App\Modules\Orders\Services\OrderService;
use App\Modules\Sellers\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderLifecycleTest extends TestCase
{
    use OrderTestHelpers, RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeOrderWorld();
        $phone = $this->publish('x5', 'هاتف', null, $this->phones, null, ['a' => [20000000, null, 5]]);
        $pan = $this->publish('pan', 'طناجر', null, $this->kitchen, null, ['b' => [10000000, null, 4]]);
        $this->fillCart([$this->offerOf($phone, $this->storeA)->id => 2, $this->offerOf($pan, $this->storeB)->id => 3]);
        $this->order = Order::where('number', $this->checkout()->assertCreated()->json('data.number'))->sole();
    }

    private function part(Store $store): SellerOrder
    {
        return SellerOrder::where('order_id', $this->order->id)->where('store_id', $store->id)->sole();
    }

    private function owner(Store $store)
    {
        return $store->seller->owner;
    }

    private function sellerUrl(Store $store, string $suffix = ''): string
    {
        return "/api/v1/seller/stores/{$store->id}/orders/{$this->part($store)->id}{$suffix}";
    }

    public function test_the_store_ships_and_delivers_and_cash_is_collected(): void
    {
        $a = $this->asUser($this->owner($this->storeA));
        $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/orders?status=pending", $a)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.customer.phone', '+963933123456')
            ->assertJsonPath('data.0.next_statuses.0.value', 'confirmed')
            ->assertJsonMissingPath('data.0.items.1');

        $this->postJson($this->sellerUrl($this->storeA, '/status'), ['status' => 'confirmed'], $a)->assertOk();
        $this->postJson($this->sellerUrl($this->storeA, '/status'), ['status' => 'shipped'], $a)->assertOk();
        // Shipping takes the units out of stock for good.
        $this->assertSame(['quantity' => 3, 'reserved' => 0], InventoryItem::whereHas('offer', fn ($q) => $q->where('store_id', $this->storeA->id))->first()->only(['quantity', 'reserved']));
        $this->assertSame('processing', $this->order->fresh()->status->value, 'one part shipped, the other not yet');

        $this->postJson($this->sellerUrl($this->storeA, '/status'), ['status' => 'delivered'], $a)->assertOk();
        $b = $this->asUser($this->owner($this->storeB));
        foreach (['confirmed', 'processing', 'shipped', 'delivered'] as $status) {
            $this->postJson($this->sellerUrl($this->storeB, '/status'), ['status' => $status], $b)->assertOk();
        }

        $order = $this->getJson("/api/v1/orders/{$this->order->number}", $this->asUser($this->customer))
            ->assertOk()
            ->assertJsonPath('data.status', 'delivered')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.can_confirm_receipt', true)
            ->assertJsonPath('data.seller_orders.0.step', 3)
            ->json('data');
        $this->assertSame(['pending', 'confirmed', 'shipped', 'delivered'], array_column($order['seller_orders'][0]['history'], 'status'));

        $this->postJson("/api/v1/orders/{$this->order->number}/confirm-receipt", [], $this->asUser($this->customer))
            ->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_status_moves_follow_the_rules_for_each_side(): void
    {
        $a = $this->asUser($this->owner($this->storeA));
        // A store can't skip ahead to delivered, or complete on the customer's behalf.
        $this->postJson($this->sellerUrl($this->storeA, '/status'), ['status' => 'delivered'], $a)
            ->assertStatus(409)->assertJsonPath('error.code', 'invalid_transition');
        $this->postJson($this->sellerUrl($this->storeA, '/status'), ['status' => 'completed'], $a)->assertStatus(422);

        // Other stores and other customers see nothing.
        $this->getJson($this->sellerUrl($this->storeA), $this->asUser($this->owner($this->storeB)))->assertNotFound();
        $this->getJson("/api/v1/seller/stores/{$this->storeB->id}/orders/{$this->part($this->storeA)->id}", $this->asUser($this->owner($this->storeB)))->assertNotFound();
        $this->getJson("/api/v1/orders/{$this->order->number}", $this->asUser($this->userWithRole(RoleName::Customer)))->assertNotFound();

        // Staff with orders.process can work orders; staff without it can't.
        $clerk = $this->userWithRole(RoleName::Seller);
        $this->storeA->members()->attach($clerk->id, ['role' => 'staff', 'permissions' => '["products.manage"]']);
        $this->getJson("/api/v1/seller/stores/{$this->storeA->id}/orders", $this->asUser($clerk))->assertForbidden();
    }

    public function test_the_customer_cancels_before_preparation_and_stock_returns(): void
    {
        $this->postJson($this->sellerUrl($this->storeB, '/status'), ['status' => 'confirmed'], $this->asUser($this->owner($this->storeB)))->assertOk();
        $this->postJson($this->sellerUrl($this->storeB, '/status'), ['status' => 'processing'], $this->asUser($this->owner($this->storeB)))->assertOk();

        // Store A's part is still pending: cancelled. Store B already started: kept.
        $this->postJson("/api/v1/orders/{$this->order->number}/cancel", ['reason' => 'غيّرت رأيي'], $this->asUser($this->customer))
            ->assertOk()
            ->assertJsonPath('data.seller_orders.0.status', 'cancelled')
            ->assertJsonPath('data.seller_orders.1.status', 'processing')
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.totals.total_minor', 30000000 + 2500000);

        $this->assertSame(0, (int) InventoryItem::whereHas('offer', fn ($q) => $q->where('store_id', $this->storeA->id))->sum('reserved'));
        $this->postJson("/api/v1/orders/{$this->order->number}/cancel", [], $this->asUser($this->customer))
            ->assertStatus(409)->assertJsonPath('error.code', 'not_cancellable');
    }

    public function test_partial_fulfilment_shrinks_the_order(): void
    {
        $b = $this->asUser($this->owner($this->storeB));
        $item = $this->part($this->storeB)->items()->sole();

        $this->postJson($this->sellerUrl($this->storeB, "/items/{$item->id}/cancel"), ['quantity' => 2, 'reason' => 'تالف بالمستودع'], $b)
            ->assertOk()
            ->assertJsonPath('data.items.0.cancelled_quantity', 2)
            ->assertJsonPath('data.history.1.note', 'إلغاء 2 من «طناجر»: تالف بالمستودع');

        $part = $this->part($this->storeB);
        $this->assertSame(10000000, $part->subtotal_minor);
        $this->assertSame(10000000 + 2500000, $part->total_minor);
        $this->assertSame(1, (int) InventoryItem::whereHas('offer', fn ($q) => $q->where('store_id', $this->storeB->id))->sum('reserved'));
        $this->assertSame(40000000 + 1000000 + 10000000 + 2500000, $this->order->fresh()->total_minor);

        // Cancelling the last unit cancels the part.
        $this->postJson($this->sellerUrl($this->storeB, "/items/{$item->id}/cancel"), ['quantity' => 1, 'reason' => 'نفد'], $b)->assertOk();
        $this->assertSame('cancelled', $this->part($this->storeB)->status->value);
        $this->postJson($this->sellerUrl($this->storeB, "/items/{$item->id}/cancel"), ['quantity' => 1, 'reason' => 'x x'], $b)->assertStatus(409);
    }

    public function test_unconfirmed_orders_expire_and_admins_see_everything(): void
    {
        $this->postJson($this->sellerUrl($this->storeB, '/status'), ['status' => 'confirmed'], $this->asUser($this->owner($this->storeB)))->assertOk();
        $this->travel(49)->hours();

        $this->assertSame(1, $this->app->make(OrderService::class)->expireUnconfirmed());
        $this->assertSame('cancelled', $this->part($this->storeA)->status->value);
        $this->assertSame('system', $this->part($this->storeA)->cancelled_by);
        $this->assertTrue(OrderStatusHistory::where('actor_type', 'system')->exists());

        $admin = $this->asUser($this->userWithRole(RoleName::Admin));
        $this->getJson('/api/v1/admin/orders?search='.$this->order->number, $admin)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/admin/orders/{$this->order->number}", $admin)
            ->assertOk()
            ->assertJsonPath('data.customer.id', $this->customer->id)
            ->assertJsonPath('data.seller_orders.0.cancelled_by', 'system');
        $this->getJson('/api/v1/admin/orders', $this->asUser($this->userWithRole(RoleName::Customer)))->assertForbidden();
    }
}
