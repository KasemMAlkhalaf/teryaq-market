<?php

namespace App\Modules\Sellers\Http\Controllers;

use App\Modules\Sellers\Enums\DocumentType;
use App\Modules\Sellers\Http\Requests\SellerApplicationRequest;
use App\Modules\Sellers\Http\Resources\SellerDocumentResource;
use App\Modules\Sellers\Http\Resources\SellerResource;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\SellerDocument;
use App\Modules\Sellers\Services\SellerOnboardingService;
use App\Shared\Exceptions\DomainException;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/** /seller/application: the signed-in user's own application to sell. */
class SellerApplicationController
{
    public function __construct(private readonly SellerOnboardingService $onboarding) {}

    /** The application with its documents, or data: null if the user hasn't applied. */
    public function show(Request $request): JsonResponse
    {
        $seller = $request->user()->seller()->with(['documents' => fn ($q) => $q->orderBy('id'), 'stores'])->first();

        return ApiResponse::ok($seller ? new SellerResource($seller) : null);
    }

    public function submit(SellerApplicationRequest $request): JsonResponse
    {
        $isNew = ! $request->user()->seller()->exists();
        $seller = $this->onboarding->submit($request->user(), $request->validated());
        $resource = new SellerResource($seller->load('documents'));

        return $isNew ? ApiResponse::created($resource) : ApiResponse::ok($resource);
    }

    public function uploadDocument(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::enum(DocumentType::class)],
            // `types` checks the file's real content, not the name it was sent with.
            'file' => ['required', File::types(config('market.uploads.document_mimes'))->max(config('market.uploads.document_max_kb'))],
        ], [
            'file.mimes' => 'الملف يجب أن يكون PDF أو صورة (JPG أو PNG).',
            'file.max' => 'حجم الملف أكبر من المسموح (10 ميغابايت).',
        ]);

        $document = $this->onboarding->addDocument(
            $request->user(),
            $this->ownSeller($request),
            $request->file('file'),
            DocumentType::from($data['type']),
        );

        return ApiResponse::created(new SellerDocumentResource($document));
    }

    public function deleteDocument(Request $request, SellerDocument $document): JsonResponse
    {
        $this->onboarding->removeDocument($request->user(), $this->ownSeller($request), $document);

        return ApiResponse::noContent();
    }

    private function ownSeller(Request $request): Seller
    {
        return $request->user()->seller
            ?? throw new DomainException('no_application', 'قدّم طلب البيع أولاً.', 404);
    }
}
