<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Http\Requests\AccountRequest;
use App\Modules\Identity\Http\Requests\ResetPasswordRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Services\AccountService;
use App\Modules\Identity\Services\AuthService;
use App\Modules\Identity\Services\VerificationCodeService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Phone verification, password recovery and change, profile. */
class AccountController
{
    public function __construct(
        private readonly AccountService $account,
        private readonly AuthService $auth,
        private readonly VerificationCodeService $codes,
    ) {}

    public function sendPhoneCode(Request $request): JsonResponse
    {
        $code = $this->account->sendPhoneCode($request->user());

        return $this->codeSent('أرسلنا رمز التأكيد إلى رقمك.', $code);
    }

    public function verifyPhone(AccountRequest $request): JsonResponse
    {
        $this->account->verifyPhone($request->user(), $request->validated('code'));

        return ApiResponse::ok(new UserResource($request->user()->load('roles')));
    }

    /** Always 202 with the same message, whether or not the number has an account. */
    public function forgotPassword(ResetPasswordRequest $request): JsonResponse
    {
        $code = $this->account->forgotPassword($request->validated('phone'));

        return $this->codeSent('إذا كان الرقم مسجّلاً فسيصله رمز لاستعادة كلمة المرور.', $code, 202);
    }

    /** Sets the new password and signs in: returns a fresh session like login. */
    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $user = $this->account->resetPassword(
            $request->validated('phone'),
            $request->validated('code'),
            $request->validated('password'),
        );

        return ApiResponse::ok([
            'user' => (new UserResource($user->load('roles')))->resolve($request),
            'token' => $this->auth->issueToken($user, (string) $request->userAgent()),
            'token_type' => 'Bearer',
            'expires_in_minutes' => (int) config('sanctum.expiration') ?: null,
        ]);
    }

    public function changePassword(AccountRequest $request): JsonResponse
    {
        $this->account->changePassword(
            $request->user(),
            $request->validated('current_password'),
            $request->validated('password'),
            $request->user()->currentAccessToken()?->getKey(),
        );

        return ApiResponse::ok(['message' => 'تم تغيير كلمة المرور، وسُجّل خروجك من باقي الأجهزة.']);
    }

    public function updateProfile(AccountRequest $request): JsonResponse
    {
        $user = $this->account->updateProfile($request->user(), $request->validated());

        return ApiResponse::ok(new UserResource($user->load('roles')));
    }

    private function codeSent(string $message, ?string $code, int $status = 200): JsonResponse
    {
        $meta = [];
        if ($code !== null && $this->codes->exposesCodes()) {
            $meta['dev_code'] = $code; // local development only, see exposesCodes()
        }

        return ApiResponse::ok(['message' => $message], $meta, $status);
    }
}
