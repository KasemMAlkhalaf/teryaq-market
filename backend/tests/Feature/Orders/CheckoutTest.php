<?php

namespace Tests\Feature\Orders;

use App\Modules\Checkout\Models\Coupon;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\SellerOrder;
use App\Modules\Payments\CashOnDelivery;
use App\Modules\Payments\Models\Payment;
use App\Shared\Exceptions\DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use OrderTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeOrderWorld();
    }

    public function test_preview_prices_delivery_per_store_and_a_coupon(): void
    {
        $phone = $this->publish('x5', 'هاتف', null, $this->phones, null, ['a' => [20000000, null, 5]]);   // 200,000 SYP in دمشق
        $pan = $this->publish('pan', 'طناجر', null, $this->kitchen, null, ['b' => [10000000, null, 5]]);  // 100,000 SYP in حلب
        $this->fillCart([$this->offerOf($phone, $this->storeA)->id => 1, $this->offerOf($pan, $this->storeB)->id => 2]);
        Coupon::create(['code' => 'teryaq10', 'type' => 'percent', 'value' => 10, 'max_discount_minor' => 3000000]);

        $preview = $this->getJson('/api/v1/checkout?coupon_code=TERYAQ10', $this->asUser($this->customer))->assertOk()->json('data');

        $this->assertSame($this->address->id, $preview['address']['id'], 'the default address');
        [$a, $b] = $preview['groups'];
        $this->assertSame(1000000, $a['shipping_minor'], 'same city');
        $this->assertSame(2500000, $b['shipping_minor'], 'other city');
        // 10% of 400,000 = 40,000, capped at 30,000; split by subtotal.
        $this->assertSame(3000000, $preview['totals']['discount_minor']);
        $this->assertSame(1500000, $a['discount_minor']);
        $this->assertSame(1500000, $b['discount_minor']);
        $this->assertSame(40000000 - 3000000 + 3500000, $preview['totals']['total_minor']);
        $this->assertSame([['method' => 'cod', 'label' => 'الدفع نقداً عند الاستلام']], $preview['payment_methods']);
        $this->assertTrue($preview['can_place']);

        $bad = $this->getJson('/api/v1/checkout?coupon_code=NOPE', $this->asUser($this->customer))->json('data');
        $this->assertSame('كود الخصم غير صحيح.', $bad['coupon_error']);
        $this->assertFalse($bad['can_place']);
    }

    public function test_placing_reserves_stock_splits_by_store_and_empties_the_cart(): void
    {
        $phone = $this->publish('x5', 'هاتف نوفا', null, $this->phones, null, ['a' => [20000000, null, 5]]);
        $pan = $this->publish('pan', 'طناجر', null, $this->kitchen, null, ['b' => [10000000, null, 3]]);
        $this->fillCart([$this->offerOf($phone, $this->storeA)->id => 2, $this->offerOf($pan, $this->storeB)->id => 3]);

        $order = $this->checkout(['notes' => 'اتصلوا قبل الوصول'])
            ->assertCreated()
            ->assertJsonPath('meta.created', true)
            ->assertJsonPath('data.status', 'placed')
            ->assertJsonPath('data.payment_status', 'pending')
            ->assertJsonPath('data.address.area', 'المزة')
            ->assertJsonCount(2, 'data.seller_orders')
            ->json('data');

        $this->assertMatchesRegularExpression('/^TM-\d{6}-[2-9A-HJ-NP-Z]{6}$/', $order['number']);
        $this->assertSame($order['number'].'-1', $order['seller_orders'][0]['number']);
        $this->assertSame(40000000 + 30000000 + 1000000 + 2500000, $order['totals']['total_minor']);

        // Stock is held, not yet removed.
        $this->assertSame(['quantity' => 5, 'reserved' => 2], $this->offerOf($phone, $this->storeA)->inventory()->first()->only(['quantity', 'reserved']));
        $this->assertSame(['quantity' => 3, 'reserved' => 3], $this->offerOf($pan, $this->storeB)->inventory()->first()->only(['quantity', 'reserved']));
        $this->assertSame(0, (int) DB::table('cart_items')->count());

        // Commission: 8% default, coupons paid by the marketplace.
        $so = SellerOrder::where('store_id', $this->storeA->id)->sole();
        $this->assertSame(3200000, $so->commission_minor);
        $this->assertSame(40000000 - 3200000 + 1000000, $so->seller_payable_minor);
        $this->assertSame(1, Payment::where('status', 'pending')->count());

        // The product page no longer offers what's reserved.
        $this->getJson('/api/v1/catalog/products/pan')->assertJsonPath('data.variants.0.offers.0.in_stock', false);
    }

    public function test_the_same_idempotency_key_never_places_twice(): void
    {
        $phone = $this->publish('x5', 'هاتف', null, $this->phones, null, ['a' => [20000000, null, 5]]);
        $this->fillCart([$this->offerOf($phone, $this->storeA)->id => 1]);

        $first = $this->checkout([], 'retry-key-123')->assertCreated()->json('data.number');
        // The network dropped; the app sends the same request again.
        $this->checkout([], 'retry-key-123')->assertOk()->assertJsonPath('meta.created', false)->assertJsonPath('data.number', $first);

        $this->assertSame(1, Order::count());
        $this->assertSame(1, InventoryItem::sum('reserved'));

        $this->postJson('/api/v1/checkout', ['address_id' => $this->address->id, 'payment_method' => 'cod'], $this->asUser($this->customer))
            ->assertStatus(400)->assertJsonPath('error.code', 'idempotency_key_required');
    }

    public function test_changed_stock_or_totals_stop_the_order_without_side_effects(): void
    {
        $phone = $this->publish('x5', 'هاتف', null, $this->phones, null, ['a' => [20000000, null, 3]]);
        $offer = $this->offerOf($phone, $this->storeA);
        $this->fillCart([$offer->id => 3]);

        // Someone else bought two in the meantime.
        InventoryItem::where('seller_offer_id', $offer->id)->update(['reserved' => 2]);
        $this->checkout()
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'cart_changed')
            ->assertJsonPath('error.details.problems.0.problem', 'not_enough_stock')
            ->assertJsonPath('error.details.problems.0.available', 1);
        InventoryItem::where('seller_offer_id', $offer->id)->update(['reserved' => 0]);

        // The price went up after the customer saw the total.
        $seen = $this->getJson('/api/v1/checkout', $this->asUser($this->customer))->json('data.totals.total_minor');
        $offer->forceFill(['price_minor' => 21000000])->save();
        $this->checkout(['expected_total_minor' => $seen])
            ->assertStatus(409)->assertJsonPath('error.code', 'totals_changed');

        $this->assertSame(0, Order::count());
        $this->assertSame(0, (int) InventoryItem::sum('reserved'));
        $this->assertSame(1, (int) DB::table('cart_items')->count(), 'the cart is kept');
    }

    public function test_coupon_limits_hold(): void
    {
        $phone = $this->publish('x5', 'هاتف', null, $this->phones, null, ['a' => [20000000, null, 9]]);
        $offer = $this->offerOf($phone, $this->storeA)->id;
        Coupon::create(['code' => 'ONCE', 'type' => 'fixed', 'value' => 500000, 'min_subtotal_minor' => 10000000]);

        $this->fillCart([$offer => 1]);
        $this->checkout(['coupon_code' => 'once'])->assertCreated()->assertJsonPath('data.totals.discount_minor', 500000);
        $this->assertSame(1, Coupon::sole()->used_count);

        $this->fillCart([$offer => 1]);
        $this->checkout(['coupon_code' => 'ONCE'])
            ->assertStatus(422)->assertJsonPath('error.code', 'coupon_invalid')->assertJsonPath('error.message', 'استخدمت هذا الكود من قبل.');
    }

    public function test_a_failing_payment_provider_rolls_everything_back(): void
    {
        $phone = $this->publish('x5', 'هاتف', null, $this->phones, null, ['a' => [20000000, null, 5]]);
        $this->fillCart([$this->offerOf($phone, $this->storeA)->id => 2]);
        $this->app->bind(CashOnDelivery::class, fn () => new class extends CashOnDelivery
        {
            public function start(Order $order): Payment
            {
                throw new DomainException('payment_failed', 'تعذّر بدء الدفع.', 402);
            }
        });

        $this->checkout()->assertStatus(402)->assertJsonPath('error.code', 'payment_failed');

        $this->assertSame(0, Order::count());
        $this->assertSame(0, (int) InventoryItem::sum('reserved'), 'no stock left held');
        $this->assertSame(1, (int) DB::table('cart_items')->count());
    }

    public function test_the_database_refuses_to_reserve_more_than_on_hand(): void
    {
        $phone = $this->publish('x5', 'هاتف', null, $this->phones, null, ['a' => [20000000, null, 1]]);
        $row = $this->offerOf($phone, $this->storeA)->inventory()->first();

        $this->assertDatabaseRejects(fn () => DB::table('inventory')->where('id', $row->id)->update(['reserved' => 2]));
    }

    public function test_addresses_are_private_and_keep_one_default(): void
    {
        $headers = $this->asUser($this->customer);
        $second = $this->postJson('/api/v1/me/addresses', [
            'recipient_name' => 'سارة', 'phone' => '0944 111 222', 'city' => 'حمص', 'area' => 'الحمرا', 'is_default' => true,
        ], $headers)->assertCreated()->assertJsonPath('data.phone', '+963944111222')->json('data');

        $list = $this->getJson('/api/v1/me/addresses', $headers)->json('data');
        $this->assertSame([$second['id'], $this->address->id], array_column($list, 'id'));
        $this->assertSame([true, false], array_column($list, 'is_default'));

        $other = $this->asUser($this->userWithRole(RoleName::Customer));
        $this->patchJson("/api/v1/me/addresses/{$second['id']}", ['city' => 'x'], $other)->assertNotFound();
        $this->getJson("/api/v1/checkout?address_id={$second['id']}", $other)->assertNotFound();

        $this->deleteJson("/api/v1/me/addresses/{$second['id']}", [], $this->asUser($this->customer))->assertNoContent();
        $this->assertTrue($this->address->fresh()->is_default, 'the remaining address becomes default');
    }
}
