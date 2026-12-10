<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Shared\Exceptions\DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Registration and login; controllers stay thin. */
class AuthService
{
    /** @param array{name: string, phone: string, password: string, email?: ?string, locale?: ?string} $data */
    public function register(array $data): User
    {
        return DB::transaction(function () use ($data) {
            $user = User::create([
                'name' => $data['name'],
                'phone' => $data['phone'],
                'email' => $data['email'] ?? null,
                'password' => $data['password'],
                'locale' => $data['locale'] ?? 'ar',
            ]);
            $user->assignRole(RoleName::Customer);

            return $user;
        });
    }

    public function attempt(string $phone, string $password): User
    {
        $user = User::where('phone', $phone)->first();

        // Hash even when the number is unknown, so response time doesn't
        // reveal which numbers have accounts.
        static $dummy;
        $dummy ??= Hash::make('teryaq-market-timing-guard');
        $valid = Hash::check($password, $user?->password ?? $dummy);
        if (! $user || ! $valid) {
            throw new DomainException('invalid_credentials', 'رقم الهاتف أو كلمة المرور غير صحيحة.', 401);
        }
        if (! $user->isActive()) {
            throw new DomainException('account_suspended', 'حسابك موقوف. تواصل مع الدعم.', 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return $user;
    }

    /** A new API token; [device] names it so the user can see their sessions later. */
    public function issueToken(User $user, string $device): string
    {
        $minutes = (int) config('sanctum.expiration');

        return $user->createToken(
            mb_substr($device, 0, 100) ?: 'app',
            ['*'],
            $minutes > 0 ? now()->addMinutes($minutes) : null,
        )->plainTextToken;
    }
}
