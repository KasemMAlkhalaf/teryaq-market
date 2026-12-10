<?php

namespace App\Modules\Search;

use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\CatalogQuery;
use App\Modules\Sellers\Models\Store;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Product search: Meilisearch for matching, typos, Arabic variants and
 * facets; the database for the prices and stock shown. If Meilisearch is
 * unreachable, a simpler database search answers instead (meta.engine says
 * which), so the shop keeps working.
 */
class SearchService
{
    public const SORTS = ['relevance', 'price_asc', 'price_desc', 'newest', 'popular', 'discount'];

    public function __construct(private readonly MeiliClient $meili) {}

    /**
     * @param  array{q?: ?string, category?: ?string, brands?: list<string>, stores?: list<int>, min_price?: ?int, max_price?: ?int, in_stock?: bool, sort?: ?string, page?: int, per_page?: int}  $params
     * @return array{products: Collection<int, Product>, total: int, page: int, per_page: int, facets: array<string, mixed>, engine: string}
     */
    public function search(array $params): array
    {
        $q = ArabicNormalizer::normalize($params['q'] ?? '');
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = min(60, max(1, (int) ($params['per_page'] ?? 20)));
        $category = isset($params['category']) ? Category::where('slug', $params['category'])->where('is_active', true)->first() : null;

        try {
            $result = $this->meiliSearch($q, $params, $category, $page, $perPage);
        } catch (Throwable $e) {
            Log::warning('[search] Meilisearch unavailable, using the database', ['error' => $e->getMessage()]);
            $result = $this->databaseSearch($q, $params, $category, $page, $perPage);
        }

        if ($q !== '' && mb_strlen($q) >= 2 && $page === 1) {
            $this->remember($q, $result['total']);
        }

        return [...$result, 'page' => $page, 'per_page' => $perPage];
    }

    /** @return array{products: list<array{slug: string, name_ar: string}>, categories: list<array{slug: string, name_ar: string}>, brands: list<array{slug: string, name_ar: string}>} */
    public function autocomplete(string $query): array
    {
        $q = ArabicNormalizer::normalize($query);
        if (mb_strlen($q) < 2) {
            return ['products' => [], 'categories' => [], 'brands' => []];
        }

        try {
            $hits = $this->meili->search(ProductIndexer::INDEX, ['q' => $q, 'limit' => 6, 'attributesToRetrieve' => ['slug', 'name_ar']])['hits'];
            $products = array_map(fn ($h) => ['slug' => $h['slug'], 'name_ar' => $h['name_ar']], $hits);
        } catch (Throwable) {
            $products = Product::active()->where(fn ($w) => $this->likeName($w, $query))->limit(6)->get(['slug', 'name_ar'])->toArray();
        }

        $match = fn ($model) => $model::where('is_active', true)->get(['slug', 'name_ar', 'name_en'])
            ->filter(fn ($row) => str_contains(ArabicNormalizer::normalize($row->name_ar.' '.$row->name_en), $q))
            ->take(4)
            ->map(fn ($row) => ['slug' => $row->slug, 'name_ar' => $row->name_ar])
            ->values()
            ->all();

        return ['products' => array_values($products), 'categories' => $match(Category::class), 'brands' => $match(Brand::class)];
    }

    /** @return list<string> what people searched most in the last 30 days (with results) */
    public function popular(int $limit = 10): array
    {
        return DB::table('search_queries')
            ->where('last_searched_at', '>=', now()->subDays(30))
            ->where('last_results', '>', 0)
            ->orderByDesc('hits')
            ->limit($limit)
            ->pluck('query')
            ->all();
    }

    private function meiliSearch(string $q, array $params, ?Category $category, int $page, int $perPage): array
    {
        $filters = [];
        if ($category) {
            $filters[] = 'category_ids = '.$category->id;
        }
        if (! empty($params['brands'])) {
            $filters[] = 'brand_slug IN ['.implode(', ', array_map(fn ($b) => json_encode((string) $b, JSON_UNESCAPED_UNICODE), $params['brands'])).']';
        }
        if (! empty($params['stores'])) {
            $filters[] = 'store_ids IN ['.implode(', ', array_map('intval', $params['stores'])).']';
        }
        if (isset($params['min_price'])) {
            $filters[] = 'min_price >= '.(int) $params['min_price'];
        }
        if (isset($params['max_price'])) {
            $filters[] = 'min_price <= '.(int) $params['max_price'];
        }
        if (! empty($params['in_stock'])) {
            $filters[] = 'in_stock = true';
        }

        $sort = match ($params['sort'] ?? 'relevance') {
            'price_asc' => ['min_price:asc'],
            'price_desc' => ['min_price:desc'],
            'newest' => ['published_at:desc'],
            'popular' => ['popularity:desc'],
            default => $q === '' ? ['popularity:desc', 'published_at:desc'] : [],
        };

        $response = $this->meili->search(ProductIndexer::INDEX, array_filter([
            'q' => $q,
            'filter' => $filters ?: null,
            'sort' => $sort ?: null,
            'page' => $page,
            'hitsPerPage' => $perPage,
            'facets' => ['brand_slug', 'store_ids', 'category_ids', 'in_stock'],
            'attributesToRetrieve' => ['id'],
        ], fn ($v) => $v !== null));

        $ids = array_column($response['hits'], 'id');

        return [
            'products' => $this->hydrate($ids),
            'total' => (int) ($response['totalHits'] ?? count($ids)),
            'facets' => $this->facets($response['facetDistribution'] ?? [], $category),
            'engine' => 'meilisearch',
        ];
    }

    /** Fallback: name contains the words; category, brand and stock filters; no typo tolerance or facets. */
    private function databaseSearch(string $q, array $params, ?Category $category, int $page, int $perPage): array
    {
        $query = CatalogQuery::listing($category)
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $this->likeName($x, $params['q'] ?? '')))
            ->when(! empty($params['brands']), fn ($w) => $w->whereHas('brand', fn ($b) => $b->whereIn('slug', $params['brands'])))
            ->when(! empty($params['in_stock']), fn ($w) => $w->whereIn('products.id', CatalogQuery::buyableOffers()->select('pv.product_id')));

        match ($params['sort'] ?? 'relevance') {
            'price_asc' => $query->orderByRaw('min_price_minor asc nulls last'),
            'price_desc' => $query->orderByRaw('min_price_minor desc nulls last'),
            default => $query->orderByDesc('published_at'),
        };

        $result = $query->paginate($perPage, ['*'], 'page', $page);

        return ['products' => collect($result->items()), 'total' => $result->total(), 'facets' => [], 'engine' => 'database'];
    }

    private function likeName($query, string $text): void
    {
        foreach (array_filter(preg_split('/\s+/u', trim($text)) ?: []) as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn ($w) => $w->where('products.name_ar', 'ilike', $like)->orWhere('products.name_en', 'ilike', $like));
        }
    }

    /**
     * Products in the given order, with live prices from the database.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Product>
     */
    private function hydrate(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }
        $products = CatalogQuery::listing()->whereIn('products.id', $ids)->get()->keyBy('id');

        return collect($ids)->map(fn ($id) => $products->get($id))->filter()->values();
    }

    /** @param array<string, array<string, int>> $distribution */
    private function facets(array $distribution, ?Category $category): array
    {
        $brands = $distribution['brand_slug'] ?? [];
        $stores = $distribution['store_ids'] ?? [];
        $categories = $distribution['category_ids'] ?? [];

        // Narrowing options: the selected category's children (or the roots).
        $children = Category::where('is_active', true)
            ->where('parent_id', $category?->id)
            ->orderBy('sort_order')
            ->get(['id', 'slug', 'name_ar']);

        return [
            'brands' => Brand::whereIn('slug', array_keys($brands))->orderBy('name_ar')->get(['slug', 'name_ar'])
                ->map(fn ($b) => ['slug' => $b->slug, 'name_ar' => $b->name_ar, 'count' => $brands[$b->slug]])->values(),
            'stores' => Store::visible()->whereIn('id', array_keys($stores))->orderBy('name')->get(['id', 'name'])
                ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'count' => $stores[(string) $s->id]])->values(),
            'categories' => $children
                ->filter(fn ($c) => isset($categories[(string) $c->id]))
                ->map(fn ($c) => ['slug' => $c->slug, 'name_ar' => $c->name_ar, 'count' => $categories[(string) $c->id]])->values(),
            'in_stock' => (int) ($distribution['in_stock']['true'] ?? 0),
        ];
    }

    private function remember(string $q, int $results): void
    {
        DB::table('search_queries')->upsert(
            [['query' => mb_substr($q, 0, 100), 'hits' => 1, 'last_results' => $results, 'last_searched_at' => now(), 'created_at' => now(), 'updated_at' => now()]],
            ['query'],
            ['hits' => DB::raw('search_queries.hits + 1'), 'last_results' => $results, 'last_searched_at' => now(), 'updated_at' => now()],
        );
    }
}
