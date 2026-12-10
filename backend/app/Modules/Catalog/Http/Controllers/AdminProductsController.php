<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Http\Resources\ProductResource;
use App\Modules\Catalog\Http\Resources\ProductSummaryResource;
use App\Modules\Catalog\Http\Resources\SellerOfferResource;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Catalog\Services\ProductReviewService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** /admin/products and /admin/offers: moderation (permission products.moderate). */
class AdminProductsController
{
    public function __construct(private readonly ProductReviewService $review) {}

    /** With status=pending_review: the review queue, oldest submission first. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(ProductStatus::class)],
            'seller_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $queue = ($filters['status'] ?? null) === ProductStatus::PendingReview->value;

        $page = Product::query()
            ->with(['brand', 'images'])
            ->withCount('variants')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['seller_id'] ?? null, fn ($q, $id) => $q->where('created_by_seller_id', $id))
            ->when($filters['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->when($filters['search'] ?? null, function ($q, string $s) {
                $like = '%'.addcslashes($s, '%_\\').'%';
                $q->where(fn ($q) => $q->where('name_ar', 'ilike', $like)->orWhere('name_en', 'ilike', $like)
                    ->orWhereHas('variants', fn ($v) => $v->where('sku', strtoupper($s))->orWhere('barcode', $s)));
            })
            ->when($queue, fn ($q) => $q->orderBy('submitted_at'), fn ($q) => $q->orderByDesc('id'))
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::paginated($page, ProductSummaryResource::class);
    }

    public function show(Product $product): JsonResponse
    {
        $product->load(['category', 'brand', 'images', 'variants', 'attributeValues.attribute', 'createdBySeller']);

        return ApiResponse::ok((new ProductResource($product))->withReview());
    }

    public function approve(Request $request, Product $product): JsonResponse
    {
        return $this->fresh($this->review->approve($request->user(), $product));
    }

    public function reject(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']], [
            'reason.required' => 'اكتب سبب الرفض ليعرف البائع ماذا يصحّح.',
        ]);

        return $this->fresh($this->review->reject($request->user(), $product, $data['reason']));
    }

    public function takeDown(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->fresh($this->review->takeDown($request->user(), $product, $data['reason']));
    }

    public function blockOffer(Request $request, SellerOffer $offer): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return ApiResponse::ok(new SellerOfferResource($this->review->blockOffer($request->user(), $offer, $data['reason'])));
    }

    public function unblockOffer(Request $request, SellerOffer $offer): JsonResponse
    {
        return ApiResponse::ok(new SellerOfferResource($this->review->unblockOffer($request->user(), $offer)));
    }

    private function fresh(Product $product): JsonResponse
    {
        $product->load(['category', 'brand', 'images', 'variants', 'attributeValues.attribute', 'createdBySeller']);

        return ApiResponse::ok((new ProductResource($product))->withReview());
    }
}
