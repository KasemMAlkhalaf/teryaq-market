<?php

namespace App\Modules\Sellers\Http\Controllers;

use App\Modules\Sellers\Enums\DocumentStatus;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Http\Resources\SellerDocumentResource;
use App\Modules\Sellers\Http\Resources\SellerResource;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\SellerDocument;
use App\Modules\Sellers\Services\SellerReviewService;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** /admin/sellers: reviewing applications and managing sellers (permission sellers.review). */
class AdminSellersController
{
    public function __construct(private readonly SellerReviewService $review) {}

    /** Oldest pending first when filtering by pending (a review queue), newest first otherwise. */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::enum(SellerStatus::class)],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $page = Seller::query()
            ->with('owner')
            ->withCount('documents')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['search'] ?? null, function ($q, string $search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $phone = SyrianPhone::normalize($search);
                $q->where(fn ($q) => $q->where('legal_name', 'ilike', $like)
                    ->orWhere('commercial_register_no', 'ilike', $like)
                    ->when($phone, fn ($q) => $q->orWhere('contact_phone', $phone)));
            })
            ->orderBy('id', ($filters['status'] ?? null) === SellerStatus::Pending->value ? 'asc' : 'desc')
            ->paginate($filters['per_page'] ?? 25);

        return ApiResponse::paginated($page, SellerResource::class);
    }

    public function show(Seller $seller): JsonResponse
    {
        return ApiResponse::ok(new SellerResource($seller->load(['owner', 'documents' => fn ($q) => $q->orderBy('id'), 'stores'])));
    }

    public function document(Request $request, Seller $seller, SellerDocument $document): StreamedResponse
    {
        return $this->review->download($request->user(), $seller, $document);
    }

    public function reviewDocument(Request $request, Seller $seller, SellerDocument $document): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:accepted,rejected'],
            'note' => ['nullable', 'required_if:status,rejected', 'string', 'max:500'],
        ], ['note.required_if' => 'اكتب سبب رفض الوثيقة ليعرف البائع ماذا يصحّح.']);

        $document = $this->review->reviewDocument($request->user(), $seller, $document, DocumentStatus::from($data['status']), $data['note'] ?? null);

        return ApiResponse::ok(new SellerDocumentResource($document));
    }

    public function approve(Request $request, Seller $seller): JsonResponse
    {
        $data = $request->validate(['commission_rate_bp' => ['nullable', 'integer', 'min:0', 'max:10000']]);

        return $this->fresh($this->review->approve($request->user(), $seller, $data['commission_rate_bp'] ?? null));
    }

    public function reject(Request $request, Seller $seller): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']], [
            'reason.required' => 'اكتب سبب الرفض ليعرف المتقدّم ماذا يصحّح.',
        ]);

        return $this->fresh($this->review->reject($request->user(), $seller, $data['reason']));
    }

    public function suspend(Request $request, Seller $seller): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->fresh($this->review->suspend($request->user(), $seller, $data['reason']));
    }

    public function reinstate(Request $request, Seller $seller): JsonResponse
    {
        return $this->fresh($this->review->reinstate($request->user(), $seller));
    }

    /** {"commission_rate_bp": 650} for 6.5%, or null for the marketplace default. */
    public function commission(Request $request, Seller $seller): JsonResponse
    {
        $data = $request->validate(['commission_rate_bp' => ['present', 'nullable', 'integer', 'min:0', 'max:10000']]);

        return $this->fresh($this->review->setCommission($request->user(), $seller, $data['commission_rate_bp']));
    }

    private function fresh(Seller $seller): JsonResponse
    {
        return ApiResponse::ok(new SellerResource($seller->fresh(['owner', 'documents', 'stores'])));
    }
}
