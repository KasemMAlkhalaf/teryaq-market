<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Enums\CodePurpose;
use App\Modules\Identity\Models\User;
use App\Shared\Audit\Audit;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** The signed-in user's own account: phone verification, passwords, profile. */
class AccountService
{
    public function __construct(
        private readonly VerificationCodeService $codes,
        private readonly Audit $audit,
    ) {}

    public function sendPhoneCode(User $user): string
    {
        if ($user->phone_verified_at !== null) {
            throw new DomainException('phone_already_verified', 'رقمك مؤكَّد مسبقاً.', 409);
        }

        return $this->codes->send($user->phone, CodePurpose::PhoneVerification);
    }

    public function verifyPhone(User $user, string $code): void
    {
        if ($user->phone_verified_at !== null) {
            throw new DomainException('phone_already_verified', 'رقمك مؤكَّد مسبقاً.', 409);
        }

        $this->codes->verify($user->phone, CodePurpose::PhoneVerification, $code);
        $user->forceFill(['phone_verified_at' => now()])->save();
        $this->audit->record('auth.phone_verified', $user, actor: $user);
    }

    /**
     * Starts password recovery. Says nothing about whether the number has an
     * account: unknown numbers, suspended accounts and cooldowns all look the
     * same to the caller. Returns the code only when one was really sent.
     */
    public function forgotPassword(string $phone): ?string
    {
        $user = User::where('phone', $phone)->first();
        if (! $user || ! $user->isActive()) {
            return null;
        }

        try {
            return $this->codes->send($phone, CodePurpose::PasswordReset);
        } catch (DomainException $e) {
            if (in_array($e->errorCode, ['code_cooldown', 'code_limit'], true)) {
                return null;
            }
            throw $e;
        }
    }

    /** Sets a new password with an SMS code and signs out every device. */
    public function resetPassword(string $phone, string $code, string $password): User
    {
        $user = User::where('phone', $phone)->first();
        if (! $user || ! $user->isActive()) {
            // Same answer as a wrong code: no hint whether the number exists.
            throw new DomainException('code_invalid', 'الرمز غير صحيح أو انتهت صلاحيته.', 422);
        }

        $this->codes->verify($phone, CodePurpose::PasswordReset, $code);

        DB::transaction(function () use ($user, $password) {
            $user->forceFill([
                'password' => $password,
                // Receiving the SMS proves the number belongs to them.
                'phone_verified_at' => $user->phone_verified_at ?? now(),
            ])->save();
            $user->tokens()->delete();
            $this->audit->record('auth.password_reset', $user, actor: $user);
        });

        return $user;
    }

    /** Changes the password and signs out every other device. */
    public function changePassword(User $user, string $current, string $new, ?int $keepTokenId): void
    {
        if (! Hash::check($current, $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'كلمة المرور الحالية غير صحيحة.']);
        }

        DB::transaction(function () use ($user, $new, $keepTokenId) {
            $user->forceFill(['password' => $new])->save();
            $user->tokens()->when($keepTokenId, fn ($q) => $q->whereKeyNot($keepTokenId))->delete();
            $this->audit->record('auth.password_changed', $user, actor: $user);
        });
    }

    /** @param array{name?: string, email?: ?string, locale?: string} $data */
    public function updateProfile(User $user, array $data): User
    {
        $user->fill($data);
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }
        $user->save();

        return $user;
    }
}
