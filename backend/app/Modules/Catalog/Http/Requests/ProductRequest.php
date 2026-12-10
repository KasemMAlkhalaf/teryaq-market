<?php

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST (create, with variants) or PATCH (details and/or specs) a product.
 * Specs are {"code": value}; their types are checked by SpecService.
 */
class ProductRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['name_ar', 'name_en', 'description_ar', 'description_en'] as $key) {
            if ($this->has($key)) {
                $value = $this->input($key);
                $this->merge([$key => is_string($value) && trim($value) !== '' ? trim(strip_tags($value)) : null]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $required = $create ? 'required' : 'sometimes';

        return [
            'category_id' => [$required, 'integer'],
            'brand_id' => ['sometimes', 'nullable', 'integer'],
            'name_ar' => [$required, 'string', 'min:2', 'max:255'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'attributes' => ['sometimes', 'array', 'max:100'],
            ...($create ? [
                'variants' => ['required', 'array', 'min:1', 'max:50'],
                ...VariantRequest::variantRules('variants.*.'),
            ] : []),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'variants.required' => 'أضف نوعاً واحداً على الأقل (مثلاً: اللون أو السعة).',
        ];
    }
}
