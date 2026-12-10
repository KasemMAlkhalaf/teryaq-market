<?php

namespace App\Modules\Inventory\Models;

use App\Modules\Sellers\Models\Store;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Where stock physically sits. store_id null = run by Teryaq. */
class Warehouse extends Model
{
    protected $fillable = ['store_id', 'code', 'name', 'city', 'address', 'lat', 'lng', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'lat' => 'float', 'lng' => 'float'];
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }
}
