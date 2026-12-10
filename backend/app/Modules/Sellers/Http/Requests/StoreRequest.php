<?php

namespace App\Modules\Sellers\Http\Requests;

use App\Shared\Support\SyrianPhone;
use Illuminate\Foundation\Http\FormRequest;

/** Create (POST, all required fields) or edit (PATCH, only what's sent) a store. */
class StoreRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['name', 'description', 'city', 'address', 'return_policy'] as $key) {
            if ($this->has($key)) {
                $value = $this->input($key);
                $this->merge([$key => is_string($value) && trim($value) !== '' ? trim(strip_tags($value)) : null]);
            }
        }
        if ($this->filled('phone')) {
            $this->merge(['phone' => SyrianPhone::normalize($this->input('phone')) ?? $this->input('phone')]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:2', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:'.SyrianPhone::PATTERN],
            'city' => [$required, 'string', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string', 'max:300'],
            // Roughly Syria's bounding box: catches swapped or mistyped coordinates.
            'lat' => ['sometimes', 'nullable', 'numeric', 'between:32.0,37.5', 'required_with:lng'],
            'lng' => ['sometimes', 'nullable', 'numeric', 'between:35.5,42.5', 'required_with:lat'],
            'return_policy' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.regex' => 'رقم الموبايل السوري غير صحيح (مثال: 0912345678).',
            'lat.between' => 'الموقع يجب أن يكون داخل سوريا.',
            'lng.between' => 'الموقع يجب أن يكون داخل سوريا.',
        ];
    }
}
