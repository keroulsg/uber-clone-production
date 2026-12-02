<?php

namespace App\Services\Otp;

use Illuminate\Support\Facades\Mail;

class MailOtpSender implements OtpSender
{
    public function send(string $channel, string $to, string $message): void
    {
        Mail::raw($message, fn ($m) => $m->to($to)->subject('Your verification code'));
    }
}
