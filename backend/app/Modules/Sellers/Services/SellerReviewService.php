<?php

namespace App\Modules\Sellers\Services;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Enums\DocumentStatus;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Models\Seller;
use App\Modules\Sellers\Models\SellerDocument;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Marketplace staff deciding on seller applications (permission sellers.review). */
class SellerReviewService
{
    public function __construct(private readonly Audit $audit) {}

    public function approve(User $admin, Seller $seller, ?int $commissionBp = null): Seller
    {
        return DB::transaction(function () use ($admin, $seller, $commissionBp) {
            $seller = $this->lock($seller);
            $from = $this->transition($seller, SellerStatus::Approved);

            if (! $seller->documents()->where('status', '!=', DocumentStatus::Rejected)->exists()) {
                throw new DomainException('documents_required', 'لا يمكن القبول بدون وثيقة تحقق واحدة على الأقل.', 422);
            }
            $owner = $seller->owner;
            if (! $owner->isActive()) {
                throw new DomainException('owner_suspended', 'حساب صاحب الطلب موقوف.', 422);
            }

            $seller->forceFill([
                'status' => SellerStatus::Approved,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'rejection_reason' => null,
                ...($commissionBp !== null ? ['commission_rate_bp' => $commissionBp] : []),
            ])->save();
            // Pending documents count as checked once the seller is accepted.
            $seller->documents()->where('status', DocumentStatus::Pending)->update([
                'status' => DocumentStatus::Accepted,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);
            $owner->assignRole(RoleName::Seller);

            $this->audit->record('seller.approved', $seller, [
                'from' => $from->value,
                'commission_rate_bp' => $seller->commissionRateBp(),
            ], $admin);

            return $seller;
        });
    }

    public function reject(User $admin, Seller $seller, string $reason): Seller
    {
        return DB::transaction(function () use ($admin, $seller, $reason) {
            $seller = $this->lock($seller);
            $this->transition($seller, SellerStatus::Rejected);

            $seller->forceFill([
                'status' => SellerStatus::Rejected,
                'rejection_reason' => $reason,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ])->save();
            $this->audit->record('seller.rejected', $seller, ['reason' => $reason], $admin);

            return $seller;
        });
    }

    /** Hides all the seller's stores from customers; their own statuses are kept. */
    public function suspend(User $admin, Seller $seller, string $reason): Seller
    {
        return DB::transaction(function () use ($admin, $seller, $reason) {
            $seller = $this->lock($seller);
            $this->transition($seller, SellerStatus::Suspended);

            $seller->forceFill(['status' => SellerStatus::Suspended, 'suspension_reason' => $reason])->save();
            $this->audit->record('seller.suspended', $seller, ['reason' => $reason], $admin);

            return $seller;
        });
    }

    public function reinstate(User $admin, Seller $seller): Seller
    {
        return DB::transaction(function () use ($admin, $seller) {
            $seller = $this->lock($seller);
            if ($seller->status !== SellerStatus::Suspended) {
                throw $this->invalid($seller->status, SellerStatus::Approved);
            }

            $seller->forceFill(['status' => SellerStatus::Approved, 'suspension_reason' => null])->save();
            $this->audit->record('seller.reinstated', $seller, [], $admin);

            return $seller;
        });
    }

    /** null = back to the marketplace default. */
    public function setCommission(User $admin, Seller $seller, ?int $bp): Seller
    {
        $from = $seller->commission_rate_bp;
        $seller->forceFill(['commission_rate_bp' => $bp])->save();
        $this->audit->record('seller.commission_changed', $seller, ['from_bp' => $from, 'to_bp' => $bp], $admin);

        return $seller;
    }

    public function reviewDocument(User $admin, Seller $seller, SellerDocument $document, DocumentStatus $status, ?string $note): SellerDocument
    {
        $this->assertBelongs($seller, $document);

        $document->forceFill([
            'status' => $status,
            'review_note' => $note,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
        ])->save();
        $this->audit->record('seller.document_reviewed', $document, ['seller_id' => $seller->id, 'status' => $status->value, 'note' => $note], $admin);

        return $document;
    }

    /**
     * Streams a private document to a reviewer. Never a public or long-lived
     * URL, never cached, and every view is in the audit log.
     */
    public function download(User $admin, Seller $seller, SellerDocument $document): StreamedResponse
    {
        $this->assertBelongs($seller, $document);
        $this->audit->record('seller.document_viewed', $document, ['seller_id' => $seller->id], $admin);

        return response()->streamDownload(function () use ($document) {
            $stream = Storage::disk($document->disk)->readStream($document->path);
            fpassthru($stream);
            fclose($stream);
        }, $document->original_name, [
            'Content-Type' => $document->mime_type,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function lock(Seller $seller): Seller
    {
        return Seller::whereKey($seller->id)->lockForUpdate()->firstOrFail();
    }

    private function transition(Seller $seller, SellerStatus $to): SellerStatus
    {
        if (! $seller->status->canBecome($to)) {
            throw $this->invalid($seller->status, $to);
        }

        return $seller->status;
    }

    private function invalid(SellerStatus $from, SellerStatus $to): DomainException
    {
        return new DomainException(
            'invalid_transition',
            "لا يمكن نقل الطلب من «{$from->label()}» إلى «{$to->label()}».",
            409,
            ['from' => $from->value, 'to' => $to->value],
        );
    }

    private function assertBelongs(Seller $seller, SellerDocument $document): void
    {
        if ($document->seller_id !== $seller->id) {
            throw (new ModelNotFoundException)->setModel(SellerDocument::class);
        }
    }
}
