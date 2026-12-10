<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A delivery address in the customer's address book. Orders keep a copy. */
class UserAddress extends Model
{
    protected $fillable = ['label', 'recipient_name', 'phone', 'city', 'area', 'street', 'building', 'details', 'lat', 'lng'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'lat' => 'float', 'lng' => 'float'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** What an order stores: the address as it was when ordering. */
    public function snapshot(): array
    {
        return $this->only(['label', 'recipient_name', 'phone', 'city', 'area', 'street', 'building', 'details', 'lat', 'lng']);
    }

    public function oneLine(): string
    {
        return collect([$this->city, $this->area, $this->street, $this->building])->filter()->implode('، ');
    }
}
