<?php

namespace App\Services\Otp;

use Illuminate\Support\Facades\Log;

/** Development sender. Never allowed in production. */
class LogOtpSender implements OtpSender
{
    public function send(string $channel, string $to, string $message): void
    {
        if (app()->environment('production')) {
            throw new OtpProviderUnavailable('Log OTP sender is disabled in production');
        }

        Log::info('OTP message', ['channel' => $channel, 'to' => $to, 'message' => $message]);
    }
}
