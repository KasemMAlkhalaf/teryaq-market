<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Enums\OfferStatus;
use App\Modules\Catalog\Enums\ProductStatus;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\SellerOffer;
use App\Modules\Identity\Models\User;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;

/** Staff moderating products and offers (permission products.moderate). */
class ProductReviewService
{
    public function __construct(private readonly Audit $audit) {}

    public function approve(User $admin, Product $product): Product
    {
        return DB::transaction(function () use ($admin, $product) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->assertCan($product, ProductStatus::Active);
            $product->forceFill([
                'status' => ProductStatus::Active,
                'rejection_reason' => null,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'published_at' => $product->published_at ?? now(),
            ])->save();
            $this->audit->record('product.approved', $product, [], $admin);

            return $product;
        });
    }

    public function reject(User $admin, Product $product, string $reason): Product
    {
        return DB::transaction(function () use ($admin, $product, $reason) {
            $product = Product::whereKey($product->id)->lockForUpdate()->firstOrFail();
            $this->assertCan($product, ProductStatus::Rejected);
            $product->forceFill([
                'status' => ProductStatus::Rejected,
                'rejection_reason' => $reason,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ])->save();
            $this->audit->record('product.rejected', $product, ['reason' => $reason], $admin);

            return $product;
        });
    }

    /** Takes a product off the marketplace (e.g. a complaint), whatever its state. */
    public function takeDown(User $admin, Product $product, string $reason): Product
    {
        if ($product->status === ProductStatus::Archived) {
            throw new DomainException('invalid_transition', 'المنتج مؤرشف مسبقاً.', 409);
        }
        $from = $product->status;
        $product->forceFill(['status' => ProductStatus::Archived, 'rejection_reason' => $reason])->save();
        $this->audit->record('product.taken_down', $product, ['from' => $from->value, 'reason' => $reason], $admin);

        return $product;
    }

    /** A blocked offer can't be reactivated by its seller. */
    public function blockOffer(User $admin, SellerOffer $offer, string $reason): SellerOffer
    {
        if ($offer->status === OfferStatus::Blocked) {
            throw new DomainException('already_blocked', 'العرض محظور مسبقاً.', 409);
        }
        $from = $offer->status;
        $offer->forceFill(['status' => OfferStatus::Blocked])->save();
        $this->audit->record('offer.blocked', $offer, ['from' => $from->value, 'reason' => $reason], $admin);

        return $offer;
    }

    /** Back to paused: the seller decides when to show it again. */
    public function unblockOffer(User $admin, SellerOffer $offer): SellerOffer
    {
        if ($offer->status !== OfferStatus::Blocked) {
            throw new DomainException('not_blocked', 'العرض غير محظور.', 409);
        }
        $offer->forceFill(['status' => OfferStatus::Paused])->save();
        $this->audit->record('offer.unblocked', $offer, [], $admin);

        return $offer;
    }

    private function assertCan(Product $product, ProductStatus $to): void
    {
        if ($product->status !== ProductStatus::PendingReview || ! $product->status->canBecome($to)) {
            throw new DomainException(
                'invalid_transition',
                "لا يمكن نقل المنتج من «{$product->status->label()}» إلى «{$to->label()}».",
                409,
                ['from' => $product->status->value, 'to' => $to->value],
            );
        }
    }
}
