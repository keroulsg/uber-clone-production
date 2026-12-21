<?php

namespace App\Console\Commands;

use App\Services\Otp\OtpService;
use App\Services\Sms\SmsManager;
use App\Services\Sms\SmsUnavailable;
use Illuminate\Console\Command;

/**
 * Send one SMS through the configured provider, so a wrong key or a wrong number shows up here
 * and not on a rider who is trying to log in.
 */
class SmsTest extends Command
{
    protected $signature = 'sms:test {phone : Number in international or Egyptian local form} {--message=Go test message}';

    protected $description = 'Send a test SMS through the configured provider';

    public function handle(SmsManager $sms): int
    {
        $to = OtpService::normalizePhone((string) $this->argument('phone'));
        $this->line('Provider: '.$sms->providerName().'   to: '.$to);

        try {
            $sms->send($to, (string) $this->option('message'));
        } catch (SmsUnavailable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('The provider accepted the message.');

        return self::SUCCESS;
    }
}
