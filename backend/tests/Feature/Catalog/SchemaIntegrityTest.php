<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Inventory\Models\Warehouse;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The database itself refuses impossible states, so a bug in application
 * code can't oversell stock or break the offer model.
 */
class SchemaIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function store(string $slug): Store
    {
        $seller = new Seller([
            'type' => 'individual', 'legal_name' => 'بائع اختبار', 'contact_phone' => '+963999000000',
            'city' => 'دمشق', 'address' => 'اختبار',
        ]);
        $seller->owner_id = User::factory()->create()->id;
        $seller->save();

        $store = new Store(['name' => $slug, 'slug' => $slug, 'city' => 'دمشق']);
        $store->seller()->associate($seller)->save();

        return $store;
    }

    private function variant(): ProductVariant
    {
        $category = Category::create(['name_ar' => 'هواتف', 'name_en' => 'Phones', 'slug' => 'phones']);
        $product = Product::create(['category_id' => $category->id, 'name_ar' => 'هاتف', 'slug' => 'phone']);

        return $product->variants()->create(['sku' => 'SKU-1', 'is_default' => true]);
    }

    private function offer(Store $store, ProductVariant $variant, int $price = 100000): SellerOffer
    {
        $offer = new SellerOffer(['product_variant_id' => $variant->id, 'price_minor' => $price]);
        $offer->store()->associate($store)->save();

        return $offer;
    }

    public function test_the_same_variant_can_be_offered_by_several_stores_but_once_per_store(): void
    {
        $variant = $this->variant();
        $a = $this->store('a');
        $b = $this->store('b');

        $this->offer($a, $variant, 195000000);
        $this->offer($b, $variant, 189000000);
        $this->assertSame(2, $variant->offers()->count());

        $this->assertDatabaseRejects(fn () => $this->offer($a, $variant, 1));
    }

    public function test_prices_must_be_positive_and_the_was_price_higher(): void
    {
        $variant = $this->variant();
        $store = $this->store('a');

        $this->assertDatabaseRejects(fn () => $this->offer($store, $variant, 0));

        $offer = $this->offer($store, $variant, 1000);
        $this->assertDatabaseRejects(fn () => $offer->forceFill(['compare_at_price_minor' => 900])->save());
        $offer->forceFill(['compare_at_price_minor' => 1250])->save();
        $this->assertSame(20, $offer->discountPercent());
    }

    public function test_inventory_can_never_reserve_more_than_is_on_hand(): void
    {
        $store = $this->store('a');
        $offer = $this->offer($store, $this->variant());
        $warehouse = Warehouse::create(['store_id' => $store->id, 'code' => 'W1', 'name' => 'مستودع', 'city' => 'دمشق']);
        $item = InventoryItem::create(['seller_offer_id' => $offer->id, 'warehouse_id' => $warehouse->id, 'quantity' => 3]);

        $item->forceFill(['reserved' => 3])->save();
        $this->assertSame(0, $offer->availableQuantity());

        $this->assertDatabaseRejects(fn () => $item->fresh()->forceFill(['reserved' => 4])->save());
        $this->assertDatabaseRejects(fn () => $item->fresh()->forceFill(['reserved' => 0, 'quantity' => -1])->save());
        $this->assertDatabaseRejects(fn () => InventoryItem::whereKey($item->id)->update(['reserved' => -1]));
    }

    public function test_a_product_has_at_most_one_default_variant(): void
    {
        $variant = $this->variant();
        $variant->product->variants()->create(['sku' => 'SKU-2', 'is_default' => false]);

        $this->assertDatabaseRejects(fn () => $variant->product->variants()->create(['sku' => 'SKU-3', 'is_default' => true]));
    }

    public function test_categories_nest_without_limit_and_refuse_cycles(): void
    {
        $root = Category::create(['name_ar' => 'إلكترونيات', 'name_en' => 'Electronics', 'slug' => 'e']);
        $phones = Category::create(['parent_id' => $root->id, 'name_ar' => 'هواتف', 'name_en' => 'Phones', 'slug' => 'p']);
        $android = Category::create(['parent_id' => $phones->id, 'name_ar' => 'أندرويد', 'name_en' => 'Android', 'slug' => 'a']);

        $this->assertSame("/{$root->id}/{$phones->id}/{$android->id}/", $android->fresh()->path);
        $this->assertSame(2, $android->fresh()->depth);
        $this->assertEqualsCanonicalizing(
            [$root->id, $phones->id, $android->id],
            Category::subtreeOf($root->fresh())->pluck('id')->all(),
        );

        // Moving a branch re-roots its descendants.
        $other = Category::create(['name_ar' => 'أخرى', 'name_en' => 'Other', 'slug' => 'o']);
        $phones->fresh()->update(['parent_id' => $other->id]);
        $this->assertSame("/{$other->id}/{$phones->id}/{$android->id}/", $android->fresh()->path);

        $this->expectException(\InvalidArgumentException::class);
        $other->fresh()->update(['parent_id' => $android->id]); // android is under other
    }
}
