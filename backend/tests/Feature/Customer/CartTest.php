<?php

namespace Tests\Feature\Customer;

use App\Modules\Cart\Models\CartItem;
use App\Modules\Identity\Enums\RoleName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CartTest extends TestCase
{
    use CustomerTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
    }

    public function test_one_cart_holds_items_from_several_stores_with_totals(): void
    {
        $phone = $this->publish('nova-x5', 'هاتف نوفا X5', null, $this->phones, 'nova', ['a' => [195000000, 215000000, 5], 'b' => [189000000, null, 2]]);
        $pan = $this->publish('pan', 'طقم طناجر', null, $this->kitchen, null, ['a' => [49900000, null, 3]]);
        $headers = $this->asUser($this->userWithRole(RoleName::Customer));

        $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($phone, $this->storeA)->id, 'quantity' => 2], $headers)->assertCreated();
        $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($pan, $this->storeA)->id], $headers)->assertCreated();
        $cart = $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($phone, $this->storeB)->id], $headers)->assertCreated()->json('data');

        $this->assertCount(2, $cart['groups'], 'grouped by store');
        $this->assertSame(2 * 195000000 + 49900000, $cart['groups'][0]['subtotal_minor']);
        $this->assertSame(2 * 195000000 + 49900000 + 189000000, $cart['totals']['subtotal_minor']);
        $this->assertSame(4, $cart['totals']['items_count']);
        $this->assertSame(2 * 20000000, $cart['totals']['savings_minor']);
        $this->assertTrue($cart['can_checkout']);

        // Adding the same offer again adds to the line.
        $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($pan, $this->storeA)->id, 'quantity' => 2], $headers)
            ->assertJsonPath('data.groups.0.items.1.quantity', 3);
    }

    public function test_quantities_are_limited_by_stock(): void
    {
        $phone = $this->publish('nova-x5', 'هاتف', null, $this->phones, null, ['b' => [189000000, null, 2]]);
        $headers = $this->asUser($this->userWithRole(RoleName::Customer));
        $offer = $this->offerOf($phone, $this->storeB);

        $this->postJson('/api/v1/cart/items', ['offer_id' => $offer->id, 'quantity' => 3], $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'quantity_unavailable')->assertJsonPath('error.details.available', 2);
        $this->postJson('/api/v1/cart/items', ['offer_id' => $offer->id, 'quantity' => 2], $headers)->assertCreated();
        $item = CartItem::sole();
        $this->patchJson("/api/v1/cart/items/{$item->id}", ['quantity' => 5], $headers)->assertStatus(422);
        $this->patchJson("/api/v1/cart/items/{$item->id}", ['quantity' => 1], $headers)->assertOk()->assertJsonPath('data.totals.items_count', 1);
    }

    public function test_the_cart_tells_what_changed_since_adding(): void
    {
        $phone = $this->publish('nova-x5', 'هاتف', null, $this->phones, null, ['a' => [195000000, null, 5]]);
        $pan = $this->publish('pan', 'طقم طناجر', null, $this->kitchen, null, ['b' => [49900000, null, 3]]);
        $headers = $this->asUser($this->userWithRole(RoleName::Customer));
        $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($phone, $this->storeA)->id, 'quantity' => 4], $headers);
        $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($pan, $this->storeB)->id], $headers);

        // The seller raises the price; stock drops; the other store is suspended.
        $this->offerOf($phone, $this->storeA)->forceFill(['price_minor' => 199000000])->save();
        $this->offerOf($phone, $this->storeA)->inventory()->update(['quantity' => 3]);
        $this->storeB->forceFill(['status' => 'suspended'])->save();

        $cart = $this->getJson('/api/v1/cart', $headers)->assertOk()->json('data');
        $phoneLine = $cart['groups'][0]['items'][0];
        $this->assertSame(195000000, $phoneLine['price_changed_from_minor']);
        $this->assertSame('not_enough_stock', $phoneLine['state']);
        $this->assertSame(3, $phoneLine['available_quantity']);
        $this->assertSame('unavailable', $cart['groups'][1]['items'][0]['state']);
        $this->assertSame(0, $cart['totals']['subtotal_minor'], 'only lines that can be bought count');
        $this->assertTrue($cart['has_problems']);
        $this->assertFalse($cart['can_checkout']);

        // Fixing the quantity accepts the new price.
        $this->patchJson("/api/v1/cart/items/{$phoneLine['id']}", ['quantity' => 3], $headers)
            ->assertOk()
            ->assertJsonPath('data.groups.0.items.0.state', 'ok')
            ->assertJsonPath('data.groups.0.items.0.price_changed_from_minor', null);
    }

    public function test_carts_are_private_and_need_sign_in(): void
    {
        $phone = $this->publish('nova-x5', 'هاتف', null, $this->phones, null, ['a' => [195000000, null, 5]]);
        $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($phone, $this->storeA)->id])->assertUnauthorized();

        $alice = $this->asUser($this->userWithRole(RoleName::Customer));
        $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($phone, $this->storeA)->id], $alice)->assertCreated();
        $item = CartItem::sole();

        $bob = $this->asUser($this->userWithRole(RoleName::Customer));
        $this->patchJson("/api/v1/cart/items/{$item->id}", ['quantity' => 2], $bob)->assertNotFound();
        $this->deleteJson("/api/v1/cart/items/{$item->id}", [], $bob)->assertNotFound();
        $this->getJson('/api/v1/cart', $bob)->assertJsonPath('data.groups', []);

        $this->deleteJson("/api/v1/cart/items/{$item->id}", [], $this->asUser($item->cart->user))->assertOk()->assertJsonPath('data.groups', []);
    }

    public function test_unbuyable_offers_cannot_be_added(): void
    {
        $empty = $this->publish('empty', 'نفد', null, $this->phones, null, ['a' => [100, null, 0]]);
        $headers = $this->asUser($this->userWithRole(RoleName::Customer));

        $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($empty, $this->storeA)->id], $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'out_of_stock');
        $this->offerOf($empty, $this->storeA)->forceFill(['status' => 'paused'])->save();
        $this->postJson('/api/v1/cart/items', ['offer_id' => $this->offerOf($empty, $this->storeA)->id], $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'offer_unavailable');
    }
}
