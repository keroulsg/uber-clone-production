<?php

namespace App\Services\Otp;

interface OtpSender
{
    /** Deliver a message to a phone number or email. Throw on failure. */
    public function send(string $channel, string $to, string $message): void;
}
