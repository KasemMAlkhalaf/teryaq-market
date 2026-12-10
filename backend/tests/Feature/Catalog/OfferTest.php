<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Sellers\Enums\StoreStatus;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OfferTest extends TestCase
{
    use CatalogTestHelpers, RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeCatalog();
        $this->product = new Product(['category_id' => $this->phones->id, 'brand_id' => $this->brand->id, 'name_ar' => 'هاتف منشور', 'slug' => 'published-phone']);
        $this->product->forceFill(['status' => ProductStatus::Active, 'published_at' => now()])->save();
        $this->product->variants()->create(['sku' => 'PUB-1', 'title_ar' => 'أسود', 'options' => ['color' => 'أسود'], 'is_default' => true]);
        $this->product->variants()->create(['sku' => 'PUB-2', 'title_ar' => 'أبيض', 'options' => ['color' => 'أبيض']]);
    }

    private function variant(int $i = 0): ProductVariant
    {
        return $this->product->variants()->get()[$i];
    }

    public function test_two_stores_offer_the_same_variant_and_customers_see_both_cheapest_first(): void
    {
        [$ownerA, , $storeA] = $this->approvedSeller(name: 'متجر أ');
        [$ownerB, , $storeB] = $this->approvedSeller(name: 'متجر ب');

        $this->postJson("/api/v1/seller/stores/{$storeA->id}/offers", [
            'product_variant_id' => $this->variant()->id,
            'price_minor' => 200000000,
            'compare_at_price_minor' => 250000000,
            'warranty_months' => 12,
            'quantity' => 10,
        ], $this->asUser($ownerA))
            ->assertCreated()
            ->assertJsonPath('data.discount_percent', 20)
            ->assertJsonPath('data.stock.available', 10)
            ->assertJsonPath('data.product.slug', 'published-phone');

        $this->postJson("/api/v1/seller/stores/{$storeB->id}/offers", [
            'product_variant_id' => $this->variant()->id,
            'price_minor' => 190000000,
            'condition' => 'refurbished',
            'quantity' => 3,
        ], $this->asUser($ownerB))->assertCreated();

        // One offer per store per variant.
        $this->postJson("/api/v1/seller/stores/{$storeB->id}/offers", ['product_variant_id' => $this->variant()->id, 'price_minor' => 1], $this->asUser($ownerB))
            ->assertStatus(409)->assertJsonPath('error.code', 'offer_exists');

        $page = $this->getJson('/api/v1/catalog/products/published-phone')->assertOk();
        $page->assertJsonPath('data.variants.0.offers.0.store.name', 'متجر ب')
            ->assertJsonPath('data.variants.0.offers.0.condition_label', 'مجدَّد')
            ->assertJsonPath('data.variants.0.offers.0.few_left', 3)
            ->assertJsonPath('data.variants.0.offers.1.few_left', null)
            ->assertJsonPath('data.variants.0.offers.1.discount_percent', 20)
            ->assertJsonMissingPath('data.variants.0.offers.0.stock');

        $this->getJson('/api/v1/catalog/products?category=electronics')
            ->assertOk()
            ->assertJsonPath('data.0.min_price_minor', 190000000)
            ->assertJsonPath('data.0.offers_count', 2)
            ->assertJsonPath('data.0.in_stock', true);
    }

    public function test_prices_and_stock_are_validated_and_audited(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $base = "/api/v1/seller/stores/{$store->id}/offers";

        $this->postJson($base, ['product_variant_id' => $this->variant()->id, 'price_minor' => 100, 'compare_at_price_minor' => 90], $this->asUser($owner))
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['compare_at_price_minor']]]);
        $this->postJson($base, ['product_variant_id' => $this->variant()->id, 'price_minor' => 0], $this->asUser($owner))->assertStatus(422);

        $id = $this->postJson($base, ['product_variant_id' => $this->variant()->id, 'price_minor' => 100000, 'quantity' => 5], $this->asUser($owner))
            ->assertCreated()->json('data.id');

        $this->patchJson("$base/$id", ['price_minor' => 90000], $this->asUser($owner))->assertOk()->assertJsonPath('data.price_minor', 90000);
        $price = AuditLog::where('action', 'offer.updated')->sole();
        $this->assertSame(['price_minor' => 100000, 'compare_at_price_minor' => null], $price->properties['from']);

        // Orders hold 4: stock can't drop below that.
        InventoryItem::where('seller_offer_id', $id)->update(['reserved' => 4]);
        $this->putJson("$base/$id/stock", ['quantity' => 3], $this->asUser($owner))
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['quantity']]]);
        $this->putJson("$base/$id/stock", ['quantity' => 20, 'low_stock_threshold' => 2], $this->asUser($owner))
            ->assertOk()->assertJsonPath('data.stock.available', 16)->assertJsonPath('data.stock.is_low', false);
        $this->deleteJson("$base/$id", [], $this->asUser($owner))->assertStatus(409)->assertJsonPath('error.code', 'offer_has_reservations');
    }

    public function test_store_staff_permissions_split_pricing_and_stock(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $id = $this->postJson("/api/v1/seller/stores/{$store->id}/offers", ['product_variant_id' => $this->variant()->id, 'price_minor' => 100000], $this->asUser($owner))->json('data.id');

        $stockKeeper = $this->userWithRole(RoleName::Seller);
        $store->members()->attach($stockKeeper->id, ['role' => 'staff', 'permissions' => '["inventory.manage"]']);

        $this->putJson("/api/v1/seller/stores/{$store->id}/offers/$id/stock", ['quantity' => 7], $this->asUser($stockKeeper))->assertOk();
        $this->patchJson("/api/v1/seller/stores/{$store->id}/offers/$id", ['price_minor' => 1], $this->asUser($stockKeeper))->assertForbidden();

        // Another store can't touch it.
        [$other, , $otherStore] = $this->approvedSeller(name: 'آخر');
        $this->patchJson("/api/v1/seller/stores/{$otherStore->id}/offers/$id", ['price_minor' => 1], $this->asUser($other))->assertNotFound();
    }

    public function test_customers_only_see_buyable_offers_from_visible_stores(): void
    {
        [$owner, $seller, $store] = $this->approvedSeller();
        $base = "/api/v1/seller/stores/{$store->id}/offers";
        $id = $this->postJson($base, ['product_variant_id' => $this->variant()->id, 'price_minor' => 100000, 'quantity' => 2], $this->asUser($owner))->json('data.id');
        $offers = fn () => $this->getJson('/api/v1/catalog/products/published-phone')->json('data.variants.0.offers');

        $this->assertCount(1, $offers());

        // Paused by the seller: gone.
        $this->postJson("$base/$id/status", ['status' => 'paused'], $this->asUser($owner))->assertOk();
        $this->assertCount(0, $offers());
        $this->postJson("$base/$id/status", ['status' => 'active'], $this->asUser($owner))->assertOk();

        // Out of stock: still listed on the product page, but not counted as buyable.
        $this->putJson("$base/$id/stock", ['quantity' => 0], $this->asUser($owner))->assertOk();
        $this->assertFalse($offers()[0]['in_stock']);
        $this->getJson('/api/v1/catalog/products')->assertJsonPath('data.0.in_stock', false)->assertJsonPath('data.0.min_price_minor', null);
        $this->putJson("$base/$id/stock", ['quantity' => 2], $this->asUser($owner))->assertOk();

        // Store suspended, or seller suspended: gone.
        $store->forceFill(['status' => StoreStatus::Suspended])->save();
        $this->assertCount(0, $offers());
        $store->forceFill(['status' => StoreStatus::Active])->save();
        $seller->forceFill(['status' => 'suspended'])->save();
        $this->assertCount(0, $offers());
    }

    public function test_an_admin_block_cannot_be_undone_by_the_seller(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $admin = $this->userWithRole(RoleName::Admin);
        $id = $this->postJson("/api/v1/seller/stores/{$store->id}/offers", ['product_variant_id' => $this->variant()->id, 'price_minor' => 100000, 'quantity' => 1], $this->asUser($owner))->json('data.id');

        $this->postJson("/api/v1/admin/offers/$id/block", ['reason' => 'سعر مضلل'], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'blocked');
        $this->postJson("/api/v1/seller/stores/{$store->id}/offers/$id/status", ['status' => 'active'], $this->asUser($owner))
            ->assertForbidden()->assertJsonPath('error.code', 'offer_blocked');
        $this->postJson("/api/v1/admin/offers/$id/unblock", [], $this->asUser($admin))
            ->assertOk()->assertJsonPath('data.status', 'paused');
    }

    public function test_offers_need_a_published_product_unless_it_is_the_sellers_own(): void
    {
        [$owner, , $store] = $this->approvedSeller();
        $draft = $this->postJson("/api/v1/seller/stores/{$store->id}/products", $this->productPayload(), $this->asUser($owner))->json('data');

        [$other, , $otherStore] = $this->approvedSeller(name: 'آخر');
        $this->postJson("/api/v1/seller/stores/{$otherStore->id}/offers", ['product_variant_id' => $draft['variants'][0]['id'], 'price_minor' => 1000], $this->asUser($other))
            ->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['product_variant_id']]]);

        // Its own draft: allowed (ready when the product is approved).
        $this->postJson("/api/v1/seller/stores/{$store->id}/offers", ['product_variant_id' => $draft['variants'][0]['id'], 'price_minor' => 1000], $this->asUser($owner))
            ->assertCreated();

        // Finding existing products to offer on.
        $this->getJson("/api/v1/seller/stores/{$otherStore->id}/catalog-search?q=منشور", $this->asUser($other))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.slug', 'published-phone');
        $this->getJson("/api/v1/seller/stores/{$otherStore->id}/catalog-search?q=pub-2", $this->asUser($other))
            ->assertOk()->assertJsonCount(1, 'data');
    }
}
