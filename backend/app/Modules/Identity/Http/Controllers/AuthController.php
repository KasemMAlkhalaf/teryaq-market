<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Http\Requests\LoginRequest;
use App\Modules\Identity\Http\Requests\RegisterRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Services\AuthService;
use App\Shared\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Token auth for the mobile app and the web apps (Sanctum personal access
 * tokens, sent as `Authorization: Bearer <token>`, expiring per config).
 */
class AuthController
{
    public function __construct(private readonly AuthService $auth) {}

    public function register(RegisterRequest $request): JsonResponse
    {
        $user = $this->auth->register($request->validated());

        return ApiResponse::created($this->session($user, $request));
    }

    public function login(LoginRequest $request): JsonResponse
    {
        $user = $this->auth->attempt($request->input('phone'), $request->input('password'));

        return ApiResponse::ok($this->session($user, $request));
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::ok(new UserResource($request->user()->load('roles')));
    }

    /** Revokes the token used for this request (this device only). */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return ApiResponse::noContent();
    }

    /** Revokes every token: "sign out of all devices". */
    public function logoutAll(Request $request): JsonResponse
    {
        $request->user()->tokens()->delete();

        return ApiResponse::noContent();
    }

    /** @return array<string, mixed> */
    private function session(User $user, Request $request): array
    {
        return [
            'user' => (new UserResource($user->load('roles')))->resolve($request),
            'token' => $this->auth->issueToken($user, (string) $request->userAgent()),
            'token_type' => 'Bearer',
            'expires_in_minutes' => (int) config('sanctum.expiration') ?: null,
        ];
    }
}
