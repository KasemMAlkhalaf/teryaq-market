<?php

namespace App\Modules\Sellers\Http\Resources;

use App\Modules\Sellers\Models\Seller;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A seller application / business. The same shape for the applicant and for
 * reviewers; reviewers additionally get the owner (when loaded).
 *
 * @mixin Seller
 */
class SellerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'legal_name' => $this->legal_name,
            'commercial_register_no' => $this->commercial_register_no,
            'tax_number' => $this->tax_number,
            'contact_phone' => $this->contact_phone,
            'contact_email' => $this->contact_email,
            'city' => $this->city,
            'address' => $this->address,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'rejection_reason' => $this->rejection_reason,
            'suspension_reason' => $this->suspension_reason,
            'commission_rate_bp' => $this->commissionRateBp(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'owner' => $this->whenLoaded('owner', fn () => [
                'id' => $this->owner->id,
                'name' => $this->owner->name,
                'phone' => $this->owner->phone,
                'status' => $this->owner->status,
            ]),
            'documents' => SellerDocumentResource::collection($this->whenLoaded('documents')),
            'stores' => StoreResource::collection($this->whenLoaded('stores')),
        ];
    }
}
