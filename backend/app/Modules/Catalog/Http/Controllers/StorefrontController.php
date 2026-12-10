<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Http\Resources\ProductSummaryResource;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\StorefrontService;
use App\Modules\Search\SearchService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /catalog home, search, autocomplete, popular searches, similar, compare. Public. */
class StorefrontController
{
    public function __construct(
        private readonly StorefrontService $storefront,
        private readonly SearchService $search,
    ) {}

    public function home(Request $request): JsonResponse
    {
        $home = $this->storefront->home($request->user('sanctum'));
        $cards = fn ($products) => ProductSummaryResource::collection($products)->resolve($request);

        return ApiResponse::ok([
            ...$home,
            'daily_offers' => $cards($home['daily_offers']),
            'featured' => $cards($home['featured']),
            'recommended' => $cards($home['recommended']),
            'popular_searches' => $this->search->popular(8),
        ]);
    }

    /**
     * ?q= &category= &brands[]= &stores[]= &min_price= &max_price= (minor units)
     * &in_stock=1 &sort=relevance|price_asc|price_desc|newest|popular &page=
     */
    public function search(Request $request): JsonResponse
    {
        $params = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:140'],
            'brands' => ['nullable', 'array', 'max:20'],
            'brands.*' => ['string', 'max:140'],
            'stores' => ['nullable', 'array', 'max:20'],
            'stores.*' => ['integer'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'in_stock' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(SearchService::SORTS)],
            'page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);
        $result = $this->search->search([...$params, 'in_stock' => (bool) ($params['in_stock'] ?? false)]);

        return ApiResponse::ok(ProductSummaryResource::collection($result['products'])->resolve($request), [
            'page' => $result['page'],
            'per_page' => $result['per_page'],
            'total' => $result['total'],
            'last_page' => max(1, (int) ceil($result['total'] / $result['per_page'])),
            'facets' => $result['facets'],
            'engine' => $result['engine'],
        ]);
    }

    public function autocomplete(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'max:100']]);

        return ApiResponse::ok($this->search->autocomplete($data['q']));
    }

    public function popularSearches(): JsonResponse
    {
        return ApiResponse::ok($this->search->popular());
    }

    public function similar(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->status->value === 'active', 404);

        return ApiResponse::ok(ProductSummaryResource::collection($this->storefront->similar($product->load('category.parent'))));
    }

    /** ?products=slug-a,slug-b (2 to 4) */
    public function compare(Request $request): JsonResponse
    {
        $data = $request->validate(['products' => ['required', 'string', 'max:600']]);
        $slugs = array_values(array_filter(array_map('trim', explode(',', $data['products']))));
        abort_if(count($slugs) > StorefrontService::COMPARE_MAX, 422, 'قارن حتى 4 منتجات.');

        $result = $this->storefront->compare($slugs);

        return ApiResponse::ok([
            'products' => ProductSummaryResource::collection($result['products'])->resolve($request),
            'rows' => $result['rows'],
        ]);
    }
}
