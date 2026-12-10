<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Http\Requests\ProductRequest;
use App\Modules\Catalog\Http\Requests\VariantRequest;
use App\Modules\Catalog\Http\Resources\ProductResource;
use App\Modules\Catalog\Http\Resources\ProductSummaryResource;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\Catalog\Models\ProductVariant;
use App\Modules\Catalog\Services\ProductService;
use App\Modules\Sellers\Enums\StoreAbility;
use App\Modules\Sellers\Models\Store;
use App\Modules\Sellers\Services\StoreAccess;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/** /seller/stores/{store}/products: the seller's own catalog entries. */
class SellerProductsController
{
    public function __construct(
        private readonly ProductService $products,
        private readonly StoreAccess $access,
    ) {}

    /** Products the store's seller created, any status. */
    public function index(Request $request, Store $store): JsonResponse
    {
        $this->access->authorize($request->user(), $store, StoreAbility::ViewStore);
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(ProductStatus::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Product::query()
            ->where('created_by_seller_id', $store->seller_id)
            ->with(['brand', 'images'])
            ->withCount('variants')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where('name_ar', 'ilike', '%'.addcslashes($s, '%_\\').'%'))
            ->orderByDesc('updated_at')
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::paginated($page, ProductSummaryResource::class);
    }

    /**
     * Active products from the whole catalog to put an offer on (by name,
     * SKU or barcode), so sellers don't duplicate products that exist.
     */
    public function catalogSearch(Request $request, Store $store): JsonResponse
    {
        $this->access->authorize($request->user(), $store, StoreAbility::ManageProducts);
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $like = '%'.addcslashes($data['q'], '%_\\').'%';

        $products = Product::active()
            ->where(fn ($q) => $q->where('name_ar', 'ilike', $like)->orWhere('name_en', 'ilike', $like)
                ->orWhereHas('variants', fn ($v) => $v->where('sku', strtoupper($data['q']))->orWhere('barcode', $data['q'])))
            ->with(['category', 'brand', 'images', 'variants' => fn ($q) => $q->where('is_active', true)])
            ->limit(20)
            ->get();

        return ApiResponse::ok(ProductResource::collection($products));
    }

    public function store(ProductRequest $request, Store $store): JsonResponse
    {
        $product = $this->products->create($request->user(), $store, $request->validated());

        return ApiResponse::created($this->full($product));
    }

    public function show(Request $request, Store $store, Product $product): JsonResponse
    {
        $this->access->authorize($request->user(), $store, StoreAbility::ViewStore);

        return ApiResponse::ok($this->full($this->products->owned($store, $product)));
    }

    public function update(ProductRequest $request, Store $store, Product $product): JsonResponse
    {
        return ApiResponse::ok($this->full($this->products->update($request->user(), $store, $product, $request->validated())));
    }

    public function addVariant(VariantRequest $request, Store $store, Product $product): JsonResponse
    {
        $this->products->addVariant($request->user(), $store, $product, $request->validated());

        return ApiResponse::created($this->full($product));
    }

    public function updateVariant(VariantRequest $request, Store $store, Product $product, ProductVariant $variant): JsonResponse
    {
        $this->products->updateVariant($request->user(), $store, $product, $variant, $request->validated());

        return ApiResponse::ok($this->full($product));
    }

    public function deleteVariant(Request $request, Store $store, Product $product, ProductVariant $variant): JsonResponse
    {
        $this->products->deleteVariant($request->user(), $store, $product, $variant);

        return ApiResponse::ok($this->full($product));
    }

    /** multipart: image (JPG/PNG/WEBP, min 300px side), optional product_variant_id, alt. */
    public function addImage(Request $request, Store $store, Product $product): JsonResponse
    {
        $data = $request->validate([
            'image' => ['required', File::image()->types(config('market.uploads.image_mimes'))->max(config('market.uploads.image_max_kb'))],
            'product_variant_id' => ['nullable', 'integer'],
            'alt' => ['nullable', 'string', 'max:255'],
        ], [
            'image.max' => 'حجم الصورة أكبر من المسموح (5 ميغابايت).',
        ]);
        $this->products->addImage($request->user(), $store, $product, $request->file('image'), $data['product_variant_id'] ?? null, $data['alt'] ?? null);

        return ApiResponse::created($this->full($product));
    }

    public function deleteImage(Request $request, Store $store, Product $product, ProductImage $image): JsonResponse
    {
        $this->products->deleteImage($request->user(), $store, $product, $image);

        return ApiResponse::ok($this->full($product));
    }

    public function reorderImages(Request $request, Store $store, Product $product): JsonResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:20'], 'ids.*' => ['integer']]);
        $this->products->reorderImages($request->user(), $store, $product, $data['ids']);

        return ApiResponse::ok($this->full($product));
    }

    public function submit(Request $request, Store $store, Product $product): JsonResponse
    {
        return ApiResponse::ok($this->full($this->products->submit($request->user(), $store, $product)));
    }

    public function withdraw(Request $request, Store $store, Product $product): JsonResponse
    {
        return ApiResponse::ok($this->full($this->products->withdraw($request->user(), $store, $product)));
    }

    public function archive(Request $request, Store $store, Product $product): JsonResponse
    {
        return ApiResponse::ok($this->full($this->products->archive($request->user(), $store, $product)));
    }

    private function full(Product $product): ProductResource
    {
        $product->refresh()->load(['category', 'brand', 'images', 'variants', 'attributeValues.attribute']);

        return (new ProductResource($product))->withReview();
    }
}
