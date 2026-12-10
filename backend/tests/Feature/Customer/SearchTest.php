<?php

namespace Tests\Feature\Customer;

use App\Modules\Catalog\Models\Product;
use App\Modules\Search\PendingSearchSync;
use App\Modules\Search\ProductIndexer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Runs against the real Meilisearch in the Docker stack, on its own
 * test_market_ indexes (MEILISEARCH_PREFIX in phpunit.xml).
 */
class SearchTest extends TestCase
{
    use CustomerTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meilisearch.sync' => true]);
        $this->makeShop();
        $this->publish('nova-x5', 'هاتف نوفا X5', 'Nova X5 phone', $this->phones, 'nova', ['a' => [195000000, 215000000, 5], 'b' => [189000000, null, 2]], ['ram' => 8]);
        $this->publish('nova-x3', 'هاتف نوفا X3', 'Nova X3 phone', $this->phones, 'nova', ['b' => [99000000, null, 10]], ['ram' => 4]);
        $this->publish('qasioun-pan', 'طقم طناجر قاسيون', 'Qasioun pan set', $this->kitchen, 'qasioun', ['a' => [49900000, 56000000, 3]]);
        $this->publish('ghost-phone', 'هاتف بدون مخزون', 'Out of stock phone', $this->phones, null, ['a' => [50000000, null, 0]]);
        $this->app->make(ProductIndexer::class)->rebuild();
    }

    private function search(array $query): array
    {
        return $this->getJson('/api/v1/catalog/search?'.http_build_query($query))->assertOk()->json();
    }

    public function test_arabic_spelling_variants_synonyms_and_english_all_match(): void
    {
        $slugs = fn (array $q) => array_column($this->search($q)['data'], 'slug');

        $this->assertSame('meilisearch', $this->search(['q' => 'نوفا'])['meta']['engine']);
        $this->assertEqualsCanonicalizing(['nova-x5', 'nova-x3'], $slugs(['q' => 'نوفا']));
        $this->assertEqualsCanonicalizing(['nova-x5', 'nova-x3'], $slugs(['q' => 'nova']));
        // Ta marbuta for alef, Arabic-Indic digits, a synonym, a category name without hamza.
        $this->assertContains('nova-x5', $slugs(['q' => 'نوفة']));
        // The exact model first (Meilisearch then relaxes the last word).
        $this->assertSame('nova-x5', $slugs(['q' => 'نوفا X٥'])[0]);
        $this->assertContains('nova-x3', $slugs(['q' => 'موبايل']));
        $this->assertContains('nova-x3', $slugs(['q' => 'الكترونيات']));
        $this->assertSame(['qasioun-pan'], $slugs(['q' => 'طنجرة']));
        $this->assertSame([], $slugs(['q' => 'ثلاجة']));
    }

    public function test_filters_sorting_and_facets(): void
    {
        $result = $this->search(['category' => 'electronics', 'in_stock' => 1, 'sort' => 'price_asc']);
        $this->assertSame(['nova-x3', 'nova-x5'], array_column($result['data'], 'slug'));
        $this->assertSame(189000000, $result['data'][1]['min_price_minor'], 'live lowest price from the database');
        $this->assertSame([['slug' => 'phones', 'name_ar' => 'هواتف', 'count' => 2]], $result['meta']['facets']['categories']);

        $this->assertSame(['nova-x5'], array_column($this->search(['min_price' => 100000000])['data'], 'slug'));
        $this->assertSame(['qasioun-pan'], array_column($this->search(['brands' => ['qasioun']])['data'], 'slug'));
        $this->assertEqualsCanonicalizing(['nova-x5', 'nova-x3'], array_column($this->search(['stores' => [$this->storeB->id]])['data'], 'slug'));

        $facets = $this->search(['q' => 'هاتف'])['meta']['facets'];
        $this->assertSame(2, collect($facets['brands'])->firstWhere('slug', 'nova')['count']);
        $this->assertSame(['متجر الأمل', 'متجر النور'], collect($facets['stores'])->pluck('name')->sort()->values()->all());
    }

    public function test_the_index_follows_price_stock_and_store_changes(): void
    {
        $sync = $this->app->make(PendingSearchSync::class);
        $cheapest = fn () => $this->search(['q' => 'nova x5'])['data'][0]['min_price_minor'] ?? null;

        // Store B (cheapest) is suspended: only store A's offer counts.
        $this->storeB->forceFill(['status' => 'suspended'])->save();
        $sync->flush();
        $this->assertSame(195000000, $cheapest());
        $this->assertSame([], array_column($this->search(['stores' => [$this->storeB->id]])['data'], 'slug'));

        // Store A runs out too: out of stock, filtered by in_stock.
        DB::table('inventory')->update(['quantity' => 0]);
        $this->offerOf(Product::where('slug', 'nova-x5')->first(), $this->storeA)->touch();
        $sync->flush();
        $this->assertSame([], array_column($this->search(['q' => 'nova', 'in_stock' => 1])['data'], 'slug'));
    }

    public function test_search_keeps_working_when_meilisearch_is_down(): void
    {
        config(['services.meilisearch.host' => 'http://127.0.0.1:1']);

        $result = $this->search(['q' => 'نوفا', 'sort' => 'price_asc']);

        $this->assertSame('database', $result['meta']['engine']);
        $this->assertSame(['nova-x3', 'nova-x5'], array_column($result['data'], 'slug'));
    }

    public function test_autocomplete_and_popular_searches(): void
    {
        $this->getJson('/api/v1/catalog/autocomplete?q='.urlencode('هوات'))
            ->assertOk()
            ->assertJsonPath('data.categories.0.slug', 'phones')
            ->assertJsonFragment(['slug' => 'nova-x5']);

        foreach (['نوفا', 'نوفا', 'طناجر', 'ثلاجة'] as $q) {
            $this->search(['q' => $q]);
        }
        // Counted in normalized form; searches that found nothing are left out.
        $this->getJson('/api/v1/catalog/popular-searches')->assertOk()->assertJsonPath('data', ['نوفا', 'طناجر']);
        $this->assertDatabaseHas('search_queries', ['query' => 'ثلاجه', 'last_results' => 0]);
    }
}
