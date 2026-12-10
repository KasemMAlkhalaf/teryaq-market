<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Modules\Catalog\Enums\OfferCondition;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST (create) or PATCH an offer. Money is in minor units (SYP has 2:
 * 1,950,000 SYP = 195000000).
 */
class OfferRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $required = $create ? 'required' : 'sometimes';

        return [
            'product_variant_id' => [$create ? 'required' : 'prohibited', 'integer'],
            'price_minor' => [$required, 'integer', 'min:1', 'max:1000000000000'],
            'compare_at_price_minor' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000000'],
            'condition' => [$create ? 'sometimes' : 'sometimes', Rule::enum(OfferCondition::class)],
            'warranty_months' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:120'],
            'warranty_note' => ['sometimes', 'nullable', 'string', 'max:300'],
            'handling_days' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'seller_sku' => ['sometimes', 'nullable', 'string', 'max:64'],
            // Create only: starting stock in the main warehouse.
            'quantity' => [$create ? 'sometimes' : 'prohibited', 'integer', 'min:0', 'max:1000000'],
            'low_stock_threshold' => [$create ? 'sometimes' : 'prohibited', 'integer', 'min:0', 'max:100000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'price_minor.min' => 'السعر يجب أن يكون أكبر من صفر.',
        ];
    }
}
