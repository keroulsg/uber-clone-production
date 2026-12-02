<?php

namespace App\Services\Otp;

use Twilio\Rest\Client;

class TwilioOtpSender implements OtpSender
{
    public function send(string $channel, string $to, string $message): void
    {
        if ($channel !== 'phone') {
            throw new OtpProviderUnavailable('Twilio sender only supports phone numbers');
        }

        $cfg = config('otp.twilio');
        if (empty($cfg['sid']) || empty($cfg['token']) || (empty($cfg['from']) && empty($cfg['messaging_service_sid']))) {
            throw new OtpProviderUnavailable('Twilio is not configured');
        }

        $client = new Client($cfg['sid'], $cfg['token']);
        $params = ['body' => $message];
        if (! empty($cfg['messaging_service_sid'])) {
            $params['messagingServiceSid'] = $cfg['messaging_service_sid'];
        } else {
            $params['from'] = $cfg['from'];
        }

        $client->messages->create($to, $params);
    }
}
