<?php

namespace App\Modules\Catalog\Enums;

/**
 *   draft ──submit──► pending_review ──approve──► active ──archive──► archived
 *     ▲                   │                         │                   │
 *     │                reject                     edit/resubmit ◄───────┘
 *     │                   ▼
 *     └──── rejected (edit, then submit again)
 *
 * Only active products are visible to customers.
 */
enum ProductStatus: string
{
    case Draft = 'draft';
    case PendingReview = 'pending_review';
    case Active = 'active';
    case Rejected = 'rejected';
    case Archived = 'archived';

    public function canBecome(self $next): bool
    {
        return in_array($next, match ($this) {
            self::Draft => [self::PendingReview, self::Archived],
            // Withdrawn by the seller, approved or rejected by staff.
            self::PendingReview => [self::Active, self::Rejected, self::Draft],
            self::Rejected => [self::PendingReview, self::Archived],
            // Edited by the seller: back to draft until reviewed again.
            self::Active => [self::Archived, self::Draft],
            self::Archived => [self::PendingReview, self::Draft],
        }, true);
    }

    /** The seller may change details, variants, specs and images. */
    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::Rejected], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'مسودة',
            self::PendingReview => 'قيد المراجعة',
            self::Active => 'منشور',
            self::Rejected => 'مرفوض',
            self::Archived => 'مؤرشف',
        };
    }
}
