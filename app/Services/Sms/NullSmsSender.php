<?php

namespace App\Services\Sms;

/** No provider configured. Keeps the failure explicit instead of silently dropping the message. */
class NullSmsSender implements SmsSender
{
    public function name(): string
    {
        return 'none';
    }

    public function send(string $to, string $message): void
    {
        throw new SmsUnavailable('No SMS provider is configured (set SMS_DRIVER and its keys)');
    }
}
