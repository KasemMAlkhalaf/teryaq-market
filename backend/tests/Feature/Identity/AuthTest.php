<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_register_normalizes_the_phone_gives_customer_role_and_a_token(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'سارة',
            'phone' => '٠٩٣٣ ١٢٣ ٤٥٦', // Arabic digits, spaces
            'password' => 'secret123',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.user.phone', '+963933123456')
            ->assertJsonPath('data.user.roles', ['customer'])
            ->assertJsonPath('data.token_type', 'Bearer')
            ->assertJsonMissingPath('data.user.password');

        $this->getJson('/api/v1/auth/me', ['Authorization' => 'Bearer '.$response->json('data.token')])
            ->assertOk()
            ->assertJsonPath('data.name', 'سارة');
    }

    public function test_register_errors_use_the_standard_shape(): void
    {
        User::factory()->create(['phone' => '+963933123456']);

        $this->postJson('/api/v1/auth/register', [
            'name' => 'x',
            'phone' => '0933123456',
            'password' => 'short',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonStructure(['error' => ['message', 'details' => ['name', 'phone', 'password']]])
            ->assertJsonPath('error.details.phone.0', 'هذا الرقم مسجّل مسبقاً.');
    }

    public function test_login_gives_one_answer_for_unknown_number_and_wrong_password(): void
    {
        User::factory()->create(['phone' => '+963933123456', 'password' => 'secret123']);

        $wrong = $this->postJson('/api/v1/auth/login', ['phone' => '0933123456', 'password' => 'nope12345']);
        $unknown = $this->postJson('/api/v1/auth/login', ['phone' => '0944000000', 'password' => 'nope12345']);

        $wrong->assertStatus(401)->assertJsonPath('error.code', 'invalid_credentials');
        $this->assertSame($wrong->json(), $unknown->json());

        $this->postJson('/api/v1/auth/login', ['phone' => '+963 933 123 456', 'password' => 'secret123'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'user' => ['id', 'roles'], 'expires_in_minutes']]);
    }

    public function test_logout_revokes_only_this_token_and_logout_all_revokes_every_token(): void
    {
        $user = User::factory()->create();
        $phone = $user->createToken('phone')->plainTextToken;
        $laptop = $user->createToken('laptop')->plainTextToken;

        $this->postJson('/api/v1/auth/logout', [], ['Authorization' => "Bearer $phone"])->assertNoContent();
        $this->assertSame(1, $user->tokens()->count());
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/logout-all', [], ['Authorization' => "Bearer $laptop"])->assertNoContent();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_tokens_expire(): void
    {
        $login = $this->postJson('/api/v1/auth/login', [
            'phone' => User::factory()->create(['password' => 'secret123'])->phone,
            'password' => 'secret123',
        ]);
        $token = $login->json('data.token');

        $this->travel((int) config('sanctum.expiration') + 1)->minutes();

        $this->getJson('/api/v1/auth/me', ['Authorization' => "Bearer $token"])
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_a_suspended_account_is_locked_out_at_once(): void
    {
        $user = $this->userWithRole(RoleName::Customer, ['password' => 'secret123']);
        $headers = $this->asUser($user);
        $user->forceFill(['status' => User::STATUS_SUSPENDED])->save();

        $this->getJson('/api/v1/auth/me', $headers)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'account_suspended');
        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'secret123'])
            ->assertForbidden();

        // suspend() also signs out every device.
        $user->unsuspend();
        $user->createToken('x');
        $user->suspend('اختبار');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_login_is_rate_limited_per_phone(): void
    {
        $user = User::factory()->create(['password' => 'secret123']);
        foreach (range(1, 5) as $_) {
            $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'wrong1234']);
        }

        $this->postJson('/api/v1/auth/login', ['phone' => $user->phone, 'password' => 'secret123'])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'too_many_requests');
    }
}
