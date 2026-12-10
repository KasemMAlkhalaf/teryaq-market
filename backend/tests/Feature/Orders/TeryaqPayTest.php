<?php

namespace Tests\Feature\Orders;

use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\SellerOrder;
use App\Modules\Payments\Models\Payment;
use App\Modules\Sellers\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Paying market orders with Teryaq Bank (the bank's API is faked here). */
class TeryaqPayTest extends TestCase
{
    use OrderTestHelpers, RefreshDatabase;

    private const SECRET = 'whsec_test_secret';

    private int $bankStatus = 201;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'market.payment_methods' => ['cod', 'teryaq_pay'],
            'services.teryaq_bank.url' => 'https://bank.test',
            'services.teryaq_bank.api_key' => 'tbk_test.secret',
            'services.teryaq_bank.webhook_secret' => self::SECRET,
        ]);
        Http::fake([
            'bank.test/api/v1/merchant-api/payments' => fn (HttpRequest $r) => $this->bankStatus === 201
                ? Http::response(['data' => ['id' => 'pi_test1', 'status' => 'requires_payment', 'amount_minor' => $r['amount_minor'], 'expires_at' => now()->addMinutes(30)->toIso8601String()]], 201)
                : Http::response(['error' => ['code' => 'merchant_inactive', 'message' => 'حساب التاجر غير فعّال.']], $this->bankStatus),
            'bank.test/api/v1/merchant-api/payments/*/refunds' => fn (HttpRequest $r) => Http::response(['data' => ['id' => 're_'.substr(md5($r->body()), 0, 8), 'amount_minor' => $r['amount_minor']]], 201),
            'bank.test/api/v1/merchant-api/payments/*/cancel' => Http::response(['data' => ['status' => 'cancelled']], 200),
        ]);
        $this->makeOrderWorld();
        $phone = $this->publish('x5', 'هاتف', null, $this->phones, null, ['a' => [20000000, null, 5]]);
        $pan = $this->publish('pan', 'طناجر', null, $this->kitchen, null, ['b' => [10000000, null, 4]]);
        $this->fillCart([$this->offerOf($phone, $this->storeA)->id => 2, $this->offerOf($pan, $this->storeB)->id => 3]);
    }

    private function placed(): Order
    {
        return Order::where('number', $this->checkout(['payment_method' => 'teryaq_pay'])->assertCreated()->json('data.number'))->sole();
    }

    private function webhook(string $type, array $data, ?string $secret = self::SECRET)
    {
        $body = json_encode(['id' => 'evt_1', 'type' => $type, 'data' => $data]);
        $t = now()->getTimestamp();

        return $this->call('POST', '/api/v1/payments/teryaq-bank/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_TERYAQ_SIGNATURE' => "t=$t,v1=".hash_hmac('sha256', "$t.$body", $secret),
        ], $body);
    }

    private function sellerStatus(Store $store, Order $order, string $status)
    {
        $part = SellerOrder::where('order_id', $order->id)->where('store_id', $store->id)->sole();

        return $this->postJson("/api/v1/seller/stores/{$store->id}/orders/{$part->id}/status", ['status' => $status], $this->asUser($store->seller->owner));
    }

    public function test_checkout_creates_a_bank_payment_and_stores_wait_for_it(): void
    {
        $this->getJson('/api/v1/checkout?address_id='.$this->address->id, $this->asUser($this->customer))
            ->assertJsonPath('data.payment_methods.1.method', 'teryaq_pay');
        $order = $this->placed();

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/merchant-api/payments')
            && $r['amount_minor'] === $order->total_minor && $r['reference'] === $order->number
            && $r->header('Idempotency-Key')[0] === "market-order-{$order->id}"
            && $r->header('Authorization')[0] === 'Bearer tbk_test.secret');
        $this->getJson("/api/v1/orders/{$order->number}", $this->asUser($this->customer))
            ->assertJsonPath('data.payment_status', 'pending')
            ->assertJsonPath('data.payment_action.qr_payload', 'teryaqpay://pay/pi_test1');

        $this->sellerStatus($this->storeA, $order, 'confirmed')->assertStatus(409)->assertJsonPath('error.code', 'awaiting_payment');
    }

    public function test_if_the_bank_refuses_no_order_is_placed(): void
    {
        $this->bankStatus = 403;

        $this->checkout(['payment_method' => 'teryaq_pay'])->assertStatus(502)->assertJsonPath('error.code', 'payment_provider_error');
        $this->assertSame(0, Order::count());
        $this->assertSame(0, (int) InventoryItem::sum('reserved'));
    }

    public function test_only_signed_webhooks_mark_the_order_paid_and_repeats_are_harmless(): void
    {
        $order = $this->placed();
        $paid = ['id' => 'pi_test1', 'amount_minor' => $order->total_minor, 'status' => 'succeeded'];

        $this->webhook('payment.succeeded', $paid, 'whsec_wrong')->assertStatus(400);
        $this->assertSame('pending', $order->fresh()->payment_status);

        $this->webhook('payment.succeeded', ['id' => 'pi_test1', 'amount_minor' => 1] + $paid)->assertStatus(422);
        $this->webhook('payment.succeeded', $paid)->assertOk();
        $this->webhook('payment.succeeded', $paid)->assertOk();
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame($order->total_minor, Payment::sole()->paid_minor);

        $this->sellerStatus($this->storeA, $order, 'confirmed')->assertOk();
    }

    public function test_cancellations_after_payment_refund_exactly_what_is_no_longer_owed(): void
    {
        $order = $this->placed();
        $this->webhook('payment.succeeded', ['id' => 'pi_test1', 'amount_minor' => $order->total_minor])->assertOk();
        $paidTotal = $order->total_minor;

        // Store B cancels its whole part: its share comes back.
        $partB = SellerOrder::where('order_id', $order->id)->where('store_id', $this->storeB->id)->sole();
        $this->postJson("/api/v1/seller/stores/{$this->storeB->id}/orders/{$partB->id}/cancel", ['reason' => 'نفد المخزون'], $this->asUser($this->storeB->seller->owner))
            ->assertOk();
        $order->refresh();
        $payment = Payment::sole();
        $this->assertSame($paidTotal - $order->total_minor, $payment->refunded_minor);
        $this->assertSame('paid', $order->payment_status);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/pi_test1/refunds') && $r['amount_minor'] === $payment->refunded_minor);

        // The customer cancels the rest: everything is refunded.
        $this->postJson("/api/v1/orders/{$order->number}/cancel", ['reason' => 'غيّرت رأيي'], $this->asUser($this->customer))->assertOk();
        $payment->refresh();
        $this->assertSame([$paidTotal, 'refunded'], [$payment->refunded_minor, $payment->status]);
        $this->assertSame('refunded', $order->fresh()->payment_status);
        $this->assertCount(2, Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/refunds')));
    }

    public function test_an_expired_payment_cancels_the_order_and_frees_the_stock(): void
    {
        $order = $this->placed();
        $this->assertSame(5, (int) InventoryItem::sum('reserved'));

        $this->webhook('payment.expired', ['id' => 'pi_test1', 'amount_minor' => $order->total_minor])->assertOk();

        $this->assertSame('cancelled', $order->fresh()->status->value);
        $this->assertSame('failed', Payment::sole()->status);
        $this->assertSame(0, (int) InventoryItem::sum('reserved'));
    }

    public function test_paid_after_the_order_was_cancelled_is_refunded_in_full(): void
    {
        $order = $this->placed();
        $this->postJson("/api/v1/orders/{$order->number}/cancel", ['reason' => 'غيّرت رأيي'], $this->asUser($this->customer))->assertOk();
        $this->assertSame('cancelled', Payment::sole()->status);

        // The customer had already confirmed in the bank app.
        $this->webhook('payment.succeeded', ['id' => 'pi_test1', 'amount_minor' => $order->total_minor])->assertOk();

        $payment = Payment::sole();
        $this->assertSame(['refunded', $order->total_minor], [$payment->status, $payment->refunded_minor]);
    }
}
