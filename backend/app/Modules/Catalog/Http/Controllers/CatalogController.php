<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Http\Resources\AttributeResource;
use App\Modules\Catalog\Http\Resources\BrandResource;
use App\Modules\Catalog\Http\Resources\CategoryResource;
use App\Modules\Catalog\Http\Resources\ProductResource;
use App\Modules\Catalog\Http\Resources\ProductSummaryResource;
use App\Modules\Catalog\Models\Brand;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductAttribute;
use App\Modules\Catalog\Services\CatalogQuery;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * /catalog: what customers can browse, no sign-in needed. Only active
 * categories, brands and products; only offers from visible stores.
 * Search and filters come with Meilisearch in Phase 4.
 */
class CatalogController
{
    /** The whole active category tree, roots first. */
    public function categories(): JsonResponse
    {
        $all = Category::where('is_active', true)->orderBy('depth')->orderBy('sort_order')->orderBy('id')->get();
        $byParent = $all->groupBy(fn (Category $c) => $c->parent_id ?? 0);
        $active = $all->keyBy('id');

        $attach = function (Category $category) use (&$attach, $byParent) {
            $children = ($byParent[$category->id] ?? collect())->each($attach)->values();
            $category->setRelation('children', $children);
        };
        // A child of an inactive parent is hidden with it.
        $roots = ($byParent[0] ?? collect())->each($attach)->values();
        unset($active);

        return ApiResponse::ok(CategoryResource::collection($roots));
    }

    /** One category: breadcrumb, sub-categories and the specs products in it have. */
    public function category(Category $category): JsonResponse
    {
        abort_unless($category->is_active && $category->lineage()->every(fn ($c) => $c->is_active), 404);

        return ApiResponse::ok([
            ...(new CategoryResource($category->load(['children' => fn ($q) => $q->where('is_active', true)])))->resolve(request()),
            'breadcrumb' => $category->lineage()->map(fn ($c) => ['slug' => $c->slug, 'name_ar' => $c->name_ar, 'name_en' => $c->name_en])->values(),
            'attributes' => AttributeResource::collection(ProductAttribute::forCategory($category)->get())->resolve(request()),
        ]);
    }

    public function brands(): JsonResponse
    {
        return ApiResponse::ok(BrandResource::collection(
            Brand::where('is_active', true)->orderBy('sort_order')->orderBy('name_ar')->get(),
        ));
    }

    /** Active products, newest first, optionally in a category (with its sub-categories) or a brand. */
    public function products(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'category' => ['nullable', 'string', 'max:140'],
            'brand' => ['nullable', 'string', 'max:140'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);

        $category = isset($filters['category'])
            ? Category::where('slug', $filters['category'])->where('is_active', true)->firstOrFail()
            : null;

        $page = CatalogQuery::listing($category)
            ->when($filters['brand'] ?? null, fn ($q, $slug) => $q->whereHas('brand', fn ($b) => $b->where('slug', $slug)))
            ->orderByDesc('published_at')
            ->orderByDesc('products.id')
            ->paginate($filters['per_page'] ?? 20);

        return ApiResponse::paginated($page, ProductSummaryResource::class);
    }

    /** A product page: images, variants with each store's offer, specs. */
    public function product(Product $product): JsonResponse
    {
        abort_unless($product->status->value === 'active', 404);

        $offers = fn ($q) => $q->whereIn('seller_offers.id', CatalogQuery::visibleOffers()->select('seller_offers.id'))
            ->withAvailable()
            ->with('store')
            ->orderBy('price_minor');

        $product->load([
            'category',
            'brand',
            'images',
            'variants' => fn ($q) => $q->where('is_active', true),
            'variants.offers' => $offers,
            'attributeValues.attribute',
        ]);

        $user = request()->user('sanctum');

        return ApiResponse::ok([
            ...(new ProductResource($product))->resolve(request()),
            // Signed-in customers: whether it's in their favorites.
            'is_favorite' => $user ? $product->favorites()->where('user_id', $user->id)->exists() : false,
        ]);
    }
}
