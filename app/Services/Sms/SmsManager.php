<?php

namespace App\Services\Sms;

/**
 * Picks the SMS provider from config('sms.driver').
 *
 * Swapping provider = one env value, no code change:
 *   SMS_DRIVER=log     development, nothing leaves the machine
 *   SMS_DRIVER=twilio  real messages, needs the TWILIO_* keys
 *   SMS_DRIVER=none    no provider: sending answers 503
 *
 * To add another provider (Vodafone, Infobip, a local aggregator), write a class implementing
 * SmsSender and add one line to driver().
 */
class SmsManager
{
    public function driver(): SmsSender
    {
        return match (strtolower((string) config('sms.driver', 'none'))) {
            'twilio' => new TwilioSmsSender,
            'log' => new LogSmsSender,
            default => new NullSmsSender,
        };
    }

    public function send(string $to, string $message): void
    {
        $this->driver()->send($to, $message);
    }

    public function providerName(): string
    {
        return $this->driver()->name();
    }
}
