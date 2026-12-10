<?php

namespace App\Modules\Identity\Http\Requests;

use App\Shared\Support\SyrianPhone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The signed-in user's own account: profile, password change, phone code. */
class AccountRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('code')) {
            $this->merge(['code' => SyrianPhone::westernDigits(trim((string) $this->input('code')))]);
        }
        if ($this->has('name')) {
            $this->merge(['name' => trim((string) $this->input('name'))]);
        }
        if ($this->has('email')) {
            $this->merge(['email' => $this->filled('email') ? mb_strtolower(trim((string) $this->input('email'))) : null]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return match (true) {
            $this->routeIs('*.phone.verify') => ['code' => ['required', 'string', 'digits:6']],
            $this->routeIs('*.password.change') => [
                'current_password' => ['required', 'string', 'max:72'],
                'password' => [...RegisterRequest::passwordRules(), 'different:current_password'],
            ],
            default => [ // profile
                'name' => ['sometimes', 'string', 'min:2', 'max:100'],
                'email' => ['sometimes', 'nullable', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($this->user()->id)],
                'locale' => ['sometimes', 'in:ar,en'],
            ],
        };
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'code.digits' => 'الرمز من 6 أرقام.',
            'email.unique' => 'هذا البريد مسجّل مسبقاً.',
            'password.different' => 'اختر كلمة مرور مختلفة عن الحالية.',
            ...RegisterRequest::passwordMessages(),
        ];
    }
}
