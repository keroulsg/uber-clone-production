<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Log;

/** Development sender: writes the message to the log and sends nothing. Refused in production. */
class LogSmsSender implements SmsSender
{
    public function name(): string
    {
        return 'log';
    }

    public function send(string $to, string $message): void
    {
        if (app()->environment('production')) {
            throw new SmsUnavailable('The log SMS sender is disabled in production');
        }

        Log::info('SMS (log sender)', ['to' => $to, 'message' => $message]);
    }
}
