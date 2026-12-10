<?php

namespace Tests\Feature\Customer;

use App\Modules\Catalog\Models\Product;
use App\Modules\Identity\Enums\RoleName;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontTest extends TestCase
{
    use CustomerTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
    }

    public function test_comparison_highlights_the_best_value_and_differences(): void
    {
        $this->publish('x5', 'نوفا X5', null, $this->phones, 'nova', ['a' => [195000000, null, 5], 'b' => [189000000, null, 1]], ['ram' => 8, 'battery' => 5000, 'processor' => 'N8']);
        $this->publish('x3', 'نوفا X3', null, $this->phones, 'nova', ['b' => [99000000, null, 5]], ['ram' => 4, 'battery' => 5000, 'processor' => 'N5']);

        $result = $this->getJson('/api/v1/catalog/compare?products=x5,x3')->assertOk()->json('data');
        $rows = collect($result['rows'])->keyBy('key');

        $this->assertSame(['x5', 'x3'], array_column($result['products'], 'slug'));
        $this->assertSame([1], $rows['price']['best'], 'cheaper wins');
        $this->assertSame([0], $rows['spec.ram']['best'], 'more RAM wins');
        $this->assertTrue($rows['spec.ram']['differs']);
        $this->assertFalse($rows['spec.battery']['differs']);
        $this->assertSame([], $rows['spec.battery']['best'], 'a tie has no winner');
        $this->assertFalse($rows['brand']['differs']);
        $this->assertSame([0], $rows['stores']['best']);
        $this->assertSame('specs', $rows['spec.processor']['group']);

        $this->getJson('/api/v1/catalog/compare?products=x5')->assertStatus(422);
        $this->getJson('/api/v1/catalog/compare?products=a,b,c,d,e')->assertStatus(422);
    }

    public function test_favorites_are_personal_and_shown_on_the_product_page(): void
    {
        $phone = $this->publish('x5', 'نوفا X5', null, $this->phones, 'nova', ['a' => [195000000, null, 5]]);
        $user = $this->userWithRole(RoleName::Customer);
        $headers = $this->asUser($user);

        $this->putJson("/api/v1/me/favorites/{$phone->id}", [], $headers)->assertOk()->assertJsonPath('data.is_favorite', true);
        $this->putJson("/api/v1/me/favorites/{$phone->id}", [], $headers)->assertOk(); // idempotent
        $this->getJson('/api/v1/me/favorites/ids', $headers)->assertJsonPath('data', [$phone->id]);
        $this->getJson('/api/v1/me/favorites', $headers)->assertJsonPath('data.0.slug', 'x5')->assertJsonPath('data.0.min_price_minor', 195000000);

        $this->getJson('/api/v1/catalog/products/x5', $headers)->assertJsonPath('data.is_favorite', true);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/catalog/products/x5')->assertJsonPath('data.is_favorite', false);

        $this->getJson('/api/v1/me/favorites/ids', $this->asUser($this->userWithRole(RoleName::Customer)))->assertJsonPath('data', []);

        $this->deleteJson("/api/v1/me/favorites/{$phone->id}", [], $this->asUser($user))->assertOk()->assertJsonPath('data.is_favorite', false);
        $this->getJson('/api/v1/me/favorites', $this->asUser($user))->assertJsonPath('data', []);

        // Unpublished products can't be saved.
        $draft = $this->publish('draft', 'مسودة', null, $this->phones, null, []);
        $draft->forceFill(['status' => 'draft'])->save();
        $this->putJson("/api/v1/me/favorites/{$draft->id}", [], $this->asUser($user))->assertNotFound();
    }

    public function test_home_page_sections(): void
    {
        $this->publish('x5', 'نوفا X5', null, $this->phones, 'nova', ['a' => [195000000, 215000000, 5]]);
        $this->publish('pan', 'طناجر', null, $this->kitchen, null, ['b' => [49900000, 99800000, 3]]);
        $this->publish('gone', 'نفد', null, $this->kitchen, null, ['b' => [100, 200, 0]]);

        $home = $this->getJson('/api/v1/catalog/home')->assertOk()->json('data');

        $this->assertNotEmpty($home['banners']);
        $this->assertSame(['electronics', 'kitchen'], array_column($home['categories'], 'slug'));
        // Biggest discount first; nothing that can't be bought.
        $this->assertSame(['pan', 'x5'], array_column($home['daily_offers'], 'slug'));
        $this->assertNotContains('gone', array_column($home['featured'], 'slug'));
        $this->assertCount(2, $home['popular_stores']);
        $this->assertCount(2, $home['recommended']);
    }

    public function test_product_page_extras_similar_products_and_return_policy(): void
    {
        $this->storeA->forceFill(['return_policy' => 'إرجاع خلال 7 أيام'])->save();
        $this->publish('x5', 'نوفا X5', null, $this->phones, 'nova', ['a' => [195000000, null, 5]]);
        $this->publish('x3', 'نوفا X3', null, $this->phones, 'nova', ['a' => [99000000, null, 5]]);
        $this->publish('pan', 'طناجر', null, $this->kitchen, null, ['a' => [49900000, null, 3]]);

        $this->getJson('/api/v1/catalog/products/x5')->assertJsonPath('data.variants.0.offers.0.store.return_policy', 'إرجاع خلال 7 أيام');
        $this->getJson('/api/v1/catalog/products/x5/similar')->assertOk()->assertJsonPath('data.0.slug', 'x3')->assertJsonCount(1, 'data');
        $this->assertSame(3, Product::count());
    }
}
