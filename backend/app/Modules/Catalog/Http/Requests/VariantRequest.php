<?php

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A variant: what the customer picks ("128GB · أسود"). Options are {"name": "value"} strings. */
class VariantRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public static function variantRules(string $prefix = '', bool $patch = false): array
    {
        $sometimes = $patch ? ['sometimes'] : [];

        return [
            $prefix.'sku' => [...$sometimes, 'nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            $prefix.'title_ar' => [...$sometimes, 'nullable', 'string', 'max:150'],
            $prefix.'title_en' => [...$sometimes, 'nullable', 'string', 'max:150'],
            $prefix.'options' => [...$sometimes, 'nullable', 'array', 'max:5'],
            $prefix.'options.*' => ['string', 'max:60'],
            $prefix.'barcode' => [...$sometimes, 'nullable', 'string', 'max:64', 'regex:/^[0-9A-Za-z-]+$/'],
            $prefix.'weight_grams' => [...$sometimes, 'nullable', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $patch = $this->isMethod('PATCH');

        return [
            ...self::variantRules('', $patch),
            ...($patch ? [
                'is_default' => ['sometimes', 'boolean'],
                'is_active' => ['sometimes', 'boolean'],
            ] : []),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'sku.regex' => 'رمز SKU يقبل أحرفاً إنجليزية وأرقاماً و . _ - فقط.',
        ];
    }
}
