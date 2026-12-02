<?php

namespace App\Services\Otp;

use App\Models\OtpCode;
use Illuminate\Support\Facades\Hash;

class OtpService
{
    public function __construct(private ?OtpSender $sender = null)
    {
    }

    public function sender(string $channel = 'phone'): OtpSender
    {
        if ($this->sender) {
            return $this->sender;
        }

        if ($channel === 'email') {
            if (in_array(config('mail.default'), ['log', 'array'], true) && app()->environment('production')) {
                throw new OtpProviderUnavailable('No mail transport is configured');
            }
            return new MailOtpSender();
        }

        return match (config('otp.driver')) {
            'twilio' => new TwilioOtpSender(),
            'log' => new LogOtpSender(),
            default => throw new OtpProviderUnavailable('No OTP provider is configured'),
        };
    }

    /** Egyptian-friendly normalisation: 01xxxxxxxxx and +201xxxxxxxxx become +201xxxxxxxxx. */
    public static function normalizePhone(string $phone): string
    {
        $p = preg_replace('/[^\d+]/', '', $phone);
        if (str_starts_with($p, '00')) {
            $p = '+' . substr($p, 2);
        }
        if (preg_match('/^01\d{9}$/', $p)) {
            $p = '+2' . $p;
        }
        if (!str_starts_with($p, '+') && preg_match('/^20\d{10}$/', $p)) {
            $p = '+' . $p;
        }

        return $p;
    }

    public static function normalizeIdentifier(?string $phone, ?string $email): array
    {
        if ($phone) {
            return ['phone', self::normalizePhone($phone)];
        }

        return ['email', strtolower(trim((string) $email))];
    }

    /**
     * @return bool true when a code was sent, false when throttled (caller returns the same
     *              generic response either way).
     */
    public function send(string $channel, string $identifier, string $purpose): bool
    {
        $sender = $this->sender($channel); // fails fast (503) when no provider exists

        $recent = OtpCode::where('identifier', $identifier)->where('purpose', $purpose)
            ->where('created_at', '>', now()->subSeconds(config('otp.resend_after_seconds', 60)))
            ->exists();
        if ($recent) {
            return false;
        }

        $length = (int) config('otp.length', 6);
        $code = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);

        OtpCode::where('identifier', $identifier)->where('purpose', $purpose)->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        OtpCode::create([
            'channel' => $channel,
            'identifier' => $identifier,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(config('otp.ttl_minutes', 10)),
        ]);

        $sender->send($channel, $identifier, "Your verification code is {$code}. It expires in " . config('otp.ttl_minutes', 10) . ' minutes.');

        return true;
    }

    /** Verify and consume. Wrong guesses count toward the attempt limit. */
    public function verify(string $identifier, string $purpose, string $code): bool
    {
        $otp = OtpCode::where('identifier', $identifier)->where('purpose', $purpose)
            ->whereNull('consumed_at')->latest('id')->first();

        if (!$otp || $otp->expires_at->isPast() || $otp->attempts >= config('otp.max_attempts', 5)) {
            return false;
        }

        if (!Hash::check($code, $otp->code_hash)) {
            $otp->increment('attempts');
            return false;
        }

        $otp->update(['consumed_at' => now()]);

        return true;
    }
}
