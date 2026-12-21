<?php

namespace App\Services\Otp;

use App\Services\Sms\SmsUnavailable;
use App\Services\Sms\TwilioSmsSender;

class TwilioOtpSender implements OtpSender
{
    public function send(string $channel, string $to, string $message): void
    {
        if ($channel !== 'phone') {
            throw new OtpProviderUnavailable('Twilio sender only supports phone numbers');
        }

        try {
            (new TwilioSmsSender)->send($to, $message);
        } catch (SmsUnavailable $e) {
            throw new OtpProviderUnavailable($e->getMessage(), 0, $e);
        }
    }
}
