<?php

namespace App\Modules\Sellers\Models;

use App\Modules\Sellers\Enums\DocumentStatus;
use App\Modules\Sellers\Enums\DocumentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A verification file (ID, commercial register...). Stored on the private
 * disk; never given a public URL. Reviewers download it through the API
 * (permission sellers.review), and every download is audited.
 */
class SellerDocument extends Model
{
    protected $fillable = ['type', 'disk', 'path', 'original_name', 'mime_type', 'size_bytes'];

    protected $hidden = ['disk', 'path'];

    protected function casts(): array
    {
        return [
            'type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'reviewed_at' => 'datetime',
            'size_bytes' => 'integer',
        ];
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }
}
