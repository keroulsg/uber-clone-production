<?php

namespace App\Services\Sms;

interface SmsSender
{
    /** Deliver one SMS. Throw when it cannot be delivered: never fail silently. */
    public function send(string $to, string $message): void;

    /** Provider name for logs and the admin screen. */
    public function name(): string;
}
