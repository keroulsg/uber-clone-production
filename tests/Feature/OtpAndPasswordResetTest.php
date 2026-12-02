<?php

namespace Tests\Feature;

use App\Models\OtpCode;
use App\Models\User;
use App\Services\Otp\OtpSender;
use App\Services\Otp\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FakeSender implements OtpSender
{
    public static array $sent = [];

    public function send(string $channel, string $to, string $message): void
    {
        self::$sent[] = compact('channel', 'to', 'message');
    }
}

class OtpAndPasswordResetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakeSender::$sent = [];
        $this->app->bind(OtpService::class, fn () => new OtpService(new FakeSender));
    }

    private function lastCode(): string
    {
        preg_match('/\b(\d{6})\b/', end(FakeSender::$sent)['message'], $m);

        return $m[1];
    }

    public function test_otp_verifies_phone_with_real_code_only(): void
    {
        $user = User::factory()->create(['phone' => '01012345678']);

        $this->postJson('/api/v1/auth/send-otp', ['phone' => '01012345678'])->assertOk();
        $this->assertCount(1, FakeSender::$sent);
        $this->assertEquals('+201012345678', FakeSender::$sent[0]['to']);

        $this->postJson('/api/v1/auth/verify-otp', ['phone' => '01012345678', 'otp' => '000000'])->assertStatus(422);
        $this->assertNull($user->fresh()->phone_verified_at);

        $this->postJson('/api/v1/auth/verify-otp', ['phone' => '01012345678', 'otp' => $this->lastCode()])->assertOk();
        $this->assertNotNull($user->fresh()->phone_verified_at);

        // code is single use
        $this->postJson('/api/v1/auth/verify-otp', ['phone' => '01012345678', 'otp' => $this->lastCode()])->assertStatus(422);
    }

    public function test_unknown_phone_gets_same_response_and_no_sms(): void
    {
        $this->postJson('/api/v1/auth/send-otp', ['phone' => '01099999999'])->assertOk();
        $this->assertCount(0, FakeSender::$sent);
    }

    public function test_attempt_limit_locks_the_code(): void
    {
        User::factory()->create(['phone' => '01012345678']);
        $this->postJson('/api/v1/auth/send-otp', ['phone' => '01012345678'])->assertOk();
        $good = $this->lastCode();

        $wrong = $good === '111111' ? '222222' : '111111';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/verify-otp', ['phone' => '01012345678', 'otp' => $wrong])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/verify-otp', ['phone' => '01012345678', 'otp' => $good])->assertStatus(422);
    }

    public function test_password_reset_changes_password_and_revokes_tokens(): void
    {
        $user = User::factory()->create(['phone' => '01012345678', 'password' => 'OldPassword1!']);
        $user->createToken('t');

        $this->postJson('/api/v1/auth/forgot-password', ['phone' => '01012345678'])->assertOk();
        $code = $this->lastCode();

        $this->postJson('/api/v1/auth/reset-password', [
            'phone' => '01012345678', 'token' => '000000',
            'password' => 'NewPassword1!', 'password_confirmation' => 'NewPassword1!',
        ])->assertStatus(422);

        $this->postJson('/api/v1/auth/reset-password', [
            'phone' => '01012345678', 'token' => $code,
            'password' => 'NewPassword1!', 'password_confirmation' => 'NewPassword1!',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewPassword1!', $user->fresh()->password));
        $this->assertEquals(0, $user->tokens()->count());
    }

    public function test_no_provider_configured_returns_503_and_verifies_nothing(): void
    {
        $this->app->bind(OtpService::class, fn () => new OtpService);
        config(['otp.driver' => null]);
        User::factory()->create(['phone' => '01012345678']);

        $this->postJson('/api/v1/auth/send-otp', ['phone' => '01012345678'])->assertStatus(503);
        $this->postJson('/api/v1/auth/verify-otp', ['phone' => '01012345678', 'otp' => '123456'])->assertStatus(422);
        $this->assertEquals(0, OtpCode::count());
    }
}
