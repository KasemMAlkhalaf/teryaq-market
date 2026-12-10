<?php

namespace App\Modules\Sellers\Http\Requests;

use App\Modules\Sellers\Enums\StoreAbility;
use App\Shared\Support\SyrianPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Add (POST: phone, role, permissions) or change (PATCH: role, permissions) a store employee. */
class StoreMemberRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => SyrianPhone::normalize($this->input('phone')) ?? $this->input('phone')]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'phone' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'string', 'regex:'.SyrianPhone::PATTERN],
            'role' => ['required', 'in:manager,staff'],
            'permissions' => ['sometimes', 'array', 'max:10'],
            'permissions.*' => ['string', Rule::in(array_map(fn (StoreAbility $a) => $a->value, StoreAbility::grantable()))],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'phone.regex' => 'رقم الموبايل السوري غير صحيح (مثال: 0912345678).',
            'role.in' => 'الدور يجب أن يكون مدير أو موظف.',
            'permissions.*.in' => 'صلاحية غير معروفة.',
        ];
    }
}
