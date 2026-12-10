<?php

namespace Tests\Feature\Identity;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\VerificationCode;
use App\Shared\Audit\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhoneVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_code_is_sent_through_the_sms_adapter_and_confirms_the_number(): void
    {
        $user = User::factory()->unverified()->create();
        $headers = $this->asUser($user);

        $sent = $this->postJson('/api/v1/auth/phone/send-code', [], $headers)->assertOk();

        $code = $this->sms()->lastCodeFor($user->phone);
        $this->assertNotNull($code);
        $this->assertStringContainsString('ترياق ماركت', $this->sms()->messages[0]['message']);
        // Testing environment without a real provider: the code comes back for the apps.
        $sent->assertJsonPath('meta.dev_code', $code);
        // Only an HMAC is stored, never the code itself.
        $this->assertNotSame($code, VerificationCode::first()->code_hash);
        $this->assertSame(64, strlen(VerificationCode::first()->code_hash));

        // Typed on an Arabic keyboard.
        $arabic = strtr($code, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩']);
        $this->postJson('/api/v1/auth/phone/verify', ['code' => $arabic], $headers)
            ->assertOk()
            ->assertJsonPath('data.phone_verified', true);

        $this->assertNotNull($user->fresh()->phone_verified_at);
        $this->assertTrue(AuditLog::where('action', 'auth.phone_verified')->where('subject_id', $user->id)->exists());

        // Single use, and nothing left to verify.
        $this->postJson('/api/v1/auth/phone/send-code', [], $headers)->assertStatus(409)->assertJsonPath('error.code', 'phone_already_verified');
    }

    public function test_wrong_guesses_are_counted_and_lock_the_code(): void
    {
        $user = User::factory()->unverified()->create();
        $headers = $this->asUser($user);
        $this->postJson('/api/v1/auth/phone/send-code', [], $headers)->assertOk();
        $code = $this->sms()->lastCodeFor($user->phone);
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/auth/phone/verify', ['code' => $wrong], $headers)
                ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');
        }
        $this->assertSame(4, VerificationCode::first()->attempts, 'failed requests still count');

        $this->postJson('/api/v1/auth/phone/verify', ['code' => $wrong], $headers)
            ->assertStatus(429)->assertJsonPath('error.code', 'code_locked');
        // Even the right code no longer works once locked.
        $this->postJson('/api/v1/auth/phone/verify', ['code' => $code], $headers)
            ->assertStatus(429)->assertJsonPath('error.code', 'code_locked');
        $this->assertNull($user->fresh()->phone_verified_at);
    }

    public function test_codes_expire_and_resending_has_a_cooldown(): void
    {
        $user = User::factory()->unverified()->create();
        $headers = $this->asUser($user);

        $this->postJson('/api/v1/auth/phone/send-code', [], $headers)->assertOk();
        $this->postJson('/api/v1/auth/phone/send-code', [], $headers)
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'code_cooldown')
            ->assertJsonStructure(['error' => ['details' => ['retry_after']]]);
        $old = $this->sms()->lastCodeFor($user->phone);

        $this->travel(11)->minutes();
        $this->postJson('/api/v1/auth/phone/verify', ['code' => $old], $headers)
            ->assertStatus(422)->assertJsonPath('error.code', 'code_invalid');

        // A new code cancels the previous one.
        $this->postJson('/api/v1/auth/phone/send-code', [], $headers)->assertOk();
        $first = $this->sms()->lastCodeFor($user->phone);
        $this->travel(61)->seconds();
        $this->postJson('/api/v1/auth/phone/send-code', [], $headers)->assertOk();
        $second = $this->sms()->lastCodeFor($user->phone);
        if ($first !== $second) {
            $this->postJson('/api/v1/auth/phone/verify', ['code' => $first], $headers)->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/phone/verify', ['code' => $second], $headers)->assertOk();
    }

    public function test_codes_are_never_returned_outside_local_development(): void
    {
        $user = User::factory()->unverified()->create();
        $headers = $this->asUser($user);
        $this->app['env'] = 'production';

        $this->postJson('/api/v1/auth/phone/send-code', [], $headers)
            ->assertOk()
            ->assertJsonMissingPath('meta.dev_code');
    }

    public function test_sending_a_code_needs_a_signed_in_user(): void
    {
        $this->postJson('/api/v1/auth/phone/send-code')->assertUnauthorized();
        $this->assertSame([], $this->sms()->messages);
    }
}
