<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Http\Resources\ProductSummaryResource;
use App\Modules\Catalog\Models\Favorite;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\CatalogQuery;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /me/favorites: products the customer saved. Only published ones are shown. */
class FavoritesController
{
    public const MAX = 500;

    public function index(Request $request): JsonResponse
    {
        $page = CatalogQuery::listing()
            ->join('favorites', 'favorites.product_id', '=', 'products.id')
            ->where('favorites.user_id', $request->user()->id)
            ->orderByDesc('favorites.created_at')
            ->paginate(min(60, (int) $request->integer('per_page', 30)));

        return ApiResponse::paginated($page, ProductSummaryResource::class);
    }

    /** Just the ids, so lists can show the heart without loading every product. */
    public function ids(Request $request): JsonResponse
    {
        return ApiResponse::ok(Favorite::where('user_id', $request->user()->id)->pluck('product_id'));
    }

    public function add(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->status->value === 'active', 404);
        if (Favorite::where('user_id', $request->user()->id)->count() >= self::MAX) {
            abort(422, 'وصلت للحد الأقصى من المفضلة.');
        }
        Favorite::firstOrCreate(['user_id' => $request->user()->id, 'product_id' => $product->id]);

        return ApiResponse::ok(['product_id' => $product->id, 'is_favorite' => true]);
    }

    public function remove(Request $request, Product $product): JsonResponse
    {
        Favorite::where('user_id', $request->user()->id)->where('product_id', $product->id)->get()->each->delete();

        return ApiResponse::ok(['product_id' => $product->id, 'is_favorite' => false]);
    }
}
