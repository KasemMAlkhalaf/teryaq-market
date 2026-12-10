<?php

namespace Tests\Feature;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\InventoryItem;
use App\Modules\Orders\Models\Order;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\SellerDocument;
use App\Modules\Sellers\Models\Store;
use Database\Seeders\DemoMarketplaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DemoDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_marketplace_is_complete_labelled_and_idempotent(): void
    {
        Storage::fake('private');
        Storage::fake('media');
        $this->seed(DemoMarketplaceSeeder::class);
        $counts = fn () => [User::count(), Seller::count(), Store::count(), Product::count(), SellerOffer::count(), InventoryItem::count(), Category::count(), SellerDocument::count(), Order::count()];
        $first = $counts();

        // Two sample orders through the real checkout: one completed, one waiting.
        $this->assertEqualsCanonicalizing(['completed', 'placed'], Order::pluck('status')->map->value->all());
        $this->assertSame('paid', Order::where('status', 'completed')->value('payment_status'));

        $this->seed(DemoMarketplaceSeeder::class);
        $this->assertSame($first, $counts(), 're-seeding updates, never duplicates');

        // Every seller and product is marked as fictional.
        Seller::all()->each(fn ($s) => $this->assertStringContainsString(DemoMarketplaceSeeder::TAG, $s->legal_name));
        Product::all()->each(fn ($p) => $this->assertStringContainsString('تجريبي', $p->description_ar));

        // Nested categories, a default variant per product, and at least one
        // variant sold by two different stores.
        $this->assertTrue(Category::where('depth', 1)->exists());
        Product::with('variants')->get()->each(fn ($p) => $this->assertSame(1, $p->variants->where('is_default', true)->count(), $p->slug));
        $this->assertTrue(SellerOffer::selectRaw('product_variant_id')->groupBy('product_variant_id')->havingRaw('count(distinct store_id) > 1')->exists());

        // One application waits for review, with its document on the private disk.
        $pending = Seller::where('status', SellerStatus::Pending)->with('documents')->sole();
        $this->assertFalse($pending->owner->hasRole(RoleName::Seller));
        Storage::disk('private')->assertExists($pending->documents->sole()->path);
        $this->assertStringStartsWith('%PDF-', Storage::disk('private')->get($pending->documents->sole()->path));

        // متجر الأمل has an owner, a manager and a staff member.
        $this->assertEqualsCanonicalizing(
            ['owner', 'manager', 'staff'],
            Store::where('slug', 'demo-amal')->sole()->members->pluck('pivot.role')->all(),
        );

        // Every product has pictures; one product waits for review; published
        // products are attributed to a seller.
        Product::with('images')->get()->each(fn ($p) => $this->assertCount(2, $p->images, $p->slug));
        Storage::disk('media')->assertExists(Product::first()->images->first()->path);
        $this->assertSame(1, Product::where('status', 'pending_review')->count());
        $this->assertSame(0, Product::where('status', 'active')->whereNull('created_by_seller_id')->count());

        // The demo admin can sign in with the documented password.
        $this->postJson('/api/v1/auth/login', ['phone' => '0999000001', 'password' => DemoMarketplaceSeeder::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.user.roles', ['super_admin']);
    }

    public function test_demo_data_refuses_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(\RuntimeException::class);
        $this->app->make(DemoMarketplaceSeeder::class)->run();
    }
}
