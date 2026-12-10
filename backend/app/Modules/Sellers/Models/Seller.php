<?php

namespace App\Modules\Sellers\Models;

use App\Modules\Identity\Models\User;
use App\Modules\Sellers\Enums\SellerStatus;
use App\Modules\Sellers\Enums\SellerType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** The business behind one or more stores: verified, paid, commissioned. */
class Seller extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'owner_id', 'type', 'legal_name', 'commercial_register_no', 'tax_number',
        'contact_phone', 'contact_email', 'city', 'address',
    ];

    protected function casts(): array
    {
        return [
            'status' => SellerStatus::class,
            'type' => SellerType::class,
            'reviewed_at' => 'datetime',
            'commission_rate_bp' => 'integer',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function stores(): HasMany
    {
        return $this->hasMany(Store::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SellerDocument::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** The applicant may still edit details and documents. */
    public function isEditable(): bool
    {
        return in_array($this->status, [SellerStatus::Pending, SellerStatus::Rejected], true);
    }

    public function isApproved(): bool
    {
        return $this->status === SellerStatus::Approved;
    }

    /** This seller's commission in basis points (800 = 8%). */
    public function commissionRateBp(): int
    {
        return $this->commission_rate_bp ?? (int) config('market.default_commission_bp');
    }
}
