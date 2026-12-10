<?php

namespace App\Modules\Sellers\Http\Requests;

use App\Modules\Sellers\Enums\SellerType;
use App\Shared\Support\SyrianPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** PUT /seller/application: the full set of business details. */
class SellerApplicationRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $text = fn (string $key) => $this->filled($key) ? trim(strip_tags((string) $this->input($key))) : null;

        $this->merge([
            'legal_name' => $text('legal_name'),
            'commercial_register_no' => $text('commercial_register_no'),
            'tax_number' => $text('tax_number'),
            'city' => $text('city'),
            'address' => $text('address'),
            'contact_phone' => SyrianPhone::normalize($this->input('contact_phone')) ?? $this->input('contact_phone'),
            'contact_email' => $this->filled('contact_email') ? mb_strtolower(trim((string) $this->input('contact_email'))) : null,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(SellerType::class)],
            'legal_name' => ['required', 'string', 'min:2', 'max:200'],
            // Companies must give their commercial register number.
            'commercial_register_no' => ['nullable', 'required_if:type,company', 'string', 'max:50'],
            'tax_number' => ['nullable', 'string', 'max:50'],
            'contact_phone' => ['required', 'string', 'regex:'.SyrianPhone::PATTERN],
            'contact_email' => ['nullable', 'email:rfc', 'max:255'],
            'city' => ['required', 'string', 'max:100'],
            'address' => ['required', 'string', 'max:300'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'commercial_register_no.required_if' => 'رقم السجل التجاري مطلوب للشركات.',
            'contact_phone.regex' => 'رقم الموبايل السوري غير صحيح (مثال: 0912345678).',
        ];
    }
}
